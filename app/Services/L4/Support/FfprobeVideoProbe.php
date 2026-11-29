<?php

namespace App\Services\L4\Support;

use Symfony\Component\Process\Process;

/**
 * Validation FFprobe EN LECTURE SEULE d'un MP4 reçu de L3.
 *
 * - commande construite sous forme de tableau (jamais de shell, jamais
 *   d'interpolation d'une entrée non fiable) ;
 * - timeout strict + timeout d'inactivité + bornes de probing ;
 * - aucun codec ni durée arbitraire imposé : on vérifie seulement que le
 *   conteneur est décodable et cohérent avec le contrat L3 -> L4.
 */
final class FfprobeVideoProbe
{
    public function __construct(
        private ?string $binary,
        private float $timeout = 15.0,
        private string $probesize = '100M',
        private string $analyzeduration = '100000000',
        private int $maxOutput = 262144,
        private bool $requireAudio = false,
        private float $durationDrift = 2.0,
    ) {}

    public static function fromConfig(): self
    {
        /** @var array<string, mixed> $cfg */
        $cfg = (array) config('youtube.artifacts', []);

        return new self(
            binary: ($cfg['ffprobe_binary'] ?? null) ?: null,
            timeout: max(1.0, (float) ($cfg['ffprobe_timeout'] ?? 15)),
            probesize: (string) ($cfg['ffprobe_probesize'] ?? '100M'),
            analyzeduration: (string) ($cfg['ffprobe_analyzeduration'] ?? '100000000'),
            maxOutput: max(4096, (int) ($cfg['ffprobe_max_output_bytes'] ?? 262144)),
            requireAudio: (bool) ($cfg['require_audio'] ?? false),
            durationDrift: max(0.0, (float) ($cfg['duration_drift_seconds'] ?? 2.0)),
        );
    }

    /** Binaire effectivement utilisable, ou null. */
    public function resolveBinary(): ?string
    {
        $candidate = $this->binary;

        if ($candidate !== null && $candidate !== '') {
            return is_executable($candidate) ? $candidate : null;
        }

        // La résolution via PATH est faite par Symfony Process sans shell.
        $version = new Process(['ffprobe', '-version'], null, null, null, 5.0);
        $version->setIdleTimeout(3.0);

        try {
            $version->run();

            return $version->isSuccessful() ? 'ffprobe' : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function available(): bool
    {
        return $this->resolveBinary() !== null;
    }

    /**
     * @return array{ok: bool, error: ?string, info: array<string, mixed>}
     */
    public function probe(string $absolutePath): array
    {
        $binary = $this->resolveBinary();

        if ($binary === null) {
            return $this->fail('FFprobe exigé mais indisponible sur cet hôte.');
        }

        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            return $this->fail('MP4 absent ou non lisible au moment de l’analyse FFprobe.');
        }

        $command = [
            $binary,
            '-v', 'error',
            '-of', 'json',
            '-show_entries', 'stream=index,codec_type,codec_name,width,height,duration:format=format_name,duration,size',
            '-probesize', $this->probesize,
            '-analyzeduration', $this->analyzeduration,
            $absolutePath,
        ];

        $process = new Process($command, null, null, null, $this->timeout);
        $process->setIdleTimeout(min(5.0, $this->timeout));

        try {
            $process->run();
        } catch (\Throwable $e) {
            return $this->fail('FFprobe n’a pas pu être exécuté : '.$e->getMessage());
        }

        if (! $process->isSuccessful()) {
            $detail = trim($process->getErrorOutput());

            return $this->fail('FFprobe a refusé le fichier (code '.$process->getExitCode().')'
                .($detail !== '' ? ' : '.mb_substr($detail, 0, 300) : '.'));
        }

        $output = $process->getOutput();

        if (strlen($output) > $this->maxOutput) {
            return $this->fail('Sortie FFprobe anormalement volumineuse — analyse refusée.');
        }

        $stderr = trim($process->getErrorOutput());

        if ($stderr !== '') {
            return $this->fail('Erreur de parsing FFprobe : '.mb_substr($stderr, 0, 300));
        }

        try {
            $data = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $this->fail('Réponse FFprobe illisible (JSON invalide).');
        }

        if (! is_array($data)) {
            return $this->fail('Réponse FFprobe inattendue.');
        }

        $format = $data['format'] ?? null;
        $streams = $data['streams'] ?? null;

        if (! is_array($format) || ! is_array($streams)) {
            return $this->fail('Métadonnées FFprobe incomplètes.');
        }

        $container = strtolower((string) ($format['format_name'] ?? ''));

        if (! str_contains($container, 'mp4')) {
            return $this->fail('Conteneur MP4 non détecté par FFprobe ('.$container.').');
        }

        $reportedSize = (int) ($format['size'] ?? 0);
        $actualSize = (int) @filesize($absolutePath);

        if ($reportedSize > 0 && $actualSize > 0 && $reportedSize !== $actualSize) {
            return $this->fail('Taille déclarée par FFprobe incohérente avec le fichier.');
        }

        $duration = (float) ($format['duration'] ?? 0);

        if ($duration <= 0) {
            return $this->fail('Durée du conteneur absente ou non positive.');
        }

        $video = null;
        $audio = null;

        foreach ($streams as $stream) {
            if (! is_array($stream)) {
                continue;
            }

            $type = (string) ($stream['codec_type'] ?? '');

            if ($type === 'video' && $video === null) {
                $video = $stream;
            } elseif ($type === 'audio' && $audio === null) {
                $audio = $stream;
            }
        }

        if ($video === null) {
            return $this->fail('Aucune piste vidéo exploitable détectée.');
        }

        $videoCodec = strtolower((string) ($video['codec_name'] ?? ''));

        if ($videoCodec === '' || in_array($videoCodec, ['unknown', 'none'], true)) {
            return $this->fail('Codec vidéo non exploitable (' .$videoCodec.').');
        }

        $width = (int) ($video['width'] ?? 0);
        $height = (int) ($video['height'] ?? 0);

        if ($width <= 0 || $height <= 0) {
            return $this->fail('Dimensions vidéo invalides ('.$width.'x'.$height.').');
        }

        $videoDuration = (float) ($video['duration'] ?? 0);

        if ($videoDuration > 0) {
            $tolerance = max($this->durationDrift, 0.05 * $duration);

            if (abs($videoDuration - $duration) > $tolerance) {
                return $this->fail('Durée de la piste vidéo incohérente avec le conteneur.');
            }
        }

        $audioCodec = $audio === null ? null : strtolower((string) ($audio['codec_name'] ?? ''));

        if ($this->requireAudio && ($audio === null || $audioCodec === '' || $audioCodec === 'unknown')) {
            return $this->fail('Piste audio exigée par la configuration mais absente ou inexploitable.');
        }

        return [
            'ok' => true,
            'error' => null,
            'info' => [
                'container' => $container,
                'duration' => $duration,
                'width' => $width,
                'height' => $height,
                'video_codec' => $videoCodec,
                'audio_codec' => $audioCodec,
                'streams' => count($streams),
                'reported_size' => $reportedSize,
                'probe' => 'ffprobe',
            ],
        ];
    }

    /** @return array{ok: false, error: string, info: array<string, mixed>} */
    private function fail(string $reason): array
    {
        return ['ok' => false, 'error' => 'Validation FFprobe : '.$reason, 'info' => ['probe' => 'ffprobe']];
    }
}
