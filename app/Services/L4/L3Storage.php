<?php

namespace App\Services\L4;

use App\Services\L4\Support\FfprobeVideoProbe;
use App\Services\L4\Support\SecretScrubber;

/**
 * Résolution des chemins de médias L3 (LECTURE SEULE).
 *
 * L3 stocke sur son disque public avec des chemins RELATIFS
 * (ex. "videos/xxx.mp4"). Chemin absolu =
 * {L3_STORAGE_PATH}/{video_path} — idem thumbnail_path, transcript_path.
 *
 * Règles absolues :
 *  - ne jamais supprimer ni déplacer un fichier L3 ;
 *  - les noms étant horodatés, les fichiers sont immuables : aucune copie
 *    n'est nécessaire, L4 lit directement ;
 *  - aucun chemin ne peut sortir de la racine L3 (traversée, absolu,
 *    symlink) ;
 *  - l'identité du fichier est revérifiée juste avant consommation
 *    (TOCTOU).
 */
class L3Storage
{
    private string $base;

    /** @var null|callable(string): bool */
    private $readabilityCheck;

    /**
     * @param null|callable(string): bool $readabilityCheck Point d'injection
     *        de test pour le cas « accès refusé » (is_readable en production).
     */
    public function __construct(?string $base = null, ?callable $readabilityCheck = null)
    {
        $configured = $base ?? (string) config('youtube.l3_storage_path');
        $this->base = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $configured), DIRECTORY_SEPARATOR);
        $this->readabilityCheck = $readabilityCheck;
    }

    public function base(): string
    {
        return $this->base;
    }

    public function isConfigured(): bool
    {
        return $this->base !== '';
    }

    public function exists(): bool
    {
        return $this->isConfigured() && is_dir($this->base);
    }

    /**
     * Résout un chemin RELATIF sous la racine L3, en le canonicalisant.
     *
     * Refuse : chemins absents/vides, absolus (Unix ou Windows), traversée
     * `..`, et tout lien symbolique résolvant hors de la racine autorisée.
     */
    public function absolute(?string $relativePath): ?string
    {
        if ($relativePath === null || trim($relativePath) === '') {
            return null;
        }

        $trimmed = trim($relativePath);

        // Chemins absolus inattendus : jamais acceptés, même sous Windows.
        if ($trimmed[0] === '/' || $trimmed[0] === '\\'
            || preg_match('/^[A-Za-z]:[\/\\\\]/', $trimmed) === 1) {
            return null;
        }

        $relative = trim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $trimmed), DIRECTORY_SEPARATOR);

        // Sécurité : rester sous la racine L3 (aucune traversée).
        if ($relative === '' || str_contains($relative, '..')) {
            return null;
        }

        $realBase = realpath($this->base);

        if ($realBase === false) {
            return null;
        }

        $candidate = $realBase.DIRECTORY_SEPARATOR.$relative;
        $real = realpath($candidate);

        if ($real === false || ! $this->isInside($realBase, $real)) {
            return null;
        }

        // Un lien symbolique (ou une jonction Windows) peut être réécrit
        // après validation : le refuser, même s'il pointe dans la racine.
        // realpath() résout ces réparse points : une différence entre le
        // chemin lexical et le chemin réel prouve leur présence.
        if (! $this->sameLexicalPath($candidate, $real)) {
            return null;
        }

        return $real;
    }

    private function isInside(string $base, string $path): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return str_starts_with(strtolower(str_replace('/', '\\', $path)), strtolower(str_replace('/', '\\', $base)).'\\');
        }

        return str_starts_with($path, rtrim($base, '/').'/');
    }

    private function sameLexicalPath(string $lexical, string $real): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return strtolower(str_replace('/', '\\', $lexical)) === strtolower(str_replace('/', '\\', $real));
        }

        return $lexical === $real;
    }

    private function readable(string $absolute): bool
    {
        return $this->readabilityCheck === null
            ? is_readable($absolute)
            : (bool) call_user_func($this->readabilityCheck, $absolute);
    }

    public function existsFile(?string $relativePath): bool
    {
        $absolute = $this->absolute($relativePath);

        return $absolute !== null && is_file($absolute);
    }

    public function size(?string $relativePath): int
    {
        $absolute = $this->absolute($relativePath);

        return $absolute !== null && is_file($absolute) ? (int) filesize($absolute) : 0;
    }

    /**
     * Vérifie existence + taille > 0 + lisibilité.
     *
     * @return array{ok: bool, path: ?string, size: int, error: ?string}
     */
    public function check(?string $relativePath, string $label): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'path' => null, 'size' => 0,
                'error' => 'L3_STORAGE_PATH non configuré dans le .env de L4.', ];
        }

        if (! $this->exists()) {
            return ['ok' => false, 'path' => null, 'size' => 0,
                'error' => "Le répertoire L3 est introuvable : {$this->base}", ];
        }

        if (! $relativePath || trim($relativePath) === '') {
            return ['ok' => false, 'path' => null, 'size' => 0,
                'error' => "Aucun chemin de {$label} fourni par L3.", ];
        }

        $absolute = $this->absolute($relativePath);

        if ($absolute === null || ! is_file($absolute)) {
            return ['ok' => false, 'path' => $absolute, 'size' => 0,
                'error' => "Fichier {$label} L3 introuvable ou hors racine autorisée (chemin relatif « {$relativePath} »).", ];
        }

        if (! $this->readable($absolute)) {
            return ['ok' => false, 'path' => $absolute, 'size' => 0,
                'error' => "Fichier {$label} L3 non lisible (accès refusé) : {$absolute}.", ];
        }

        clearstatcache(true, $absolute);
        $size = (int) filesize($absolute);

        if ($size <= 0) {
            return ['ok' => false, 'path' => $absolute, 'size' => 0,
                'error' => "Fichier {$label} L3 vide (0 octet) : {$absolute}.", ];
        }

        return ['ok' => true, 'path' => $absolute, 'size' => $size, 'error' => null];
    }

    /**
     * Contrôle L4 d'exploitabilité d'un MP4 reçu de L3 (lecture seule).
     *
     * 1. racine et lisibilité (voir check()) ;
     * 2. structure du conteneur : en-tête `ftyp`, atom `moov`, boxes
     *    bornées (aucune box ne peut dépasser la fin du fichier) ;
     * 3. taille maximale configurée ;
     * 4. validation FFprobe si elle est activée : conteneur, piste vidéo,
     *    codecs, dimensions, durée cohérente, absence d'erreur de parsing ;
     * 5. empreinte d'identité légère (taille, mtime, inode, tête/queue)
     *    pour détecter un remplacement avant consommation.
     *
     * @return array{ok: bool, path: ?string, size: int, error: ?string, code: ?string, identity: ?string, probe: ?array<string, mixed>}
     */
    public function checkVideo(?string $relativePath): array
    {
        $check = $this->check($relativePath, 'vidéo');

        if (! $check['ok']) {
            return $check + [
                'code' => 'invalid_video_artifact',
                'identity' => null,
                'probe' => null,
            ];
        }

        $path = (string) $check['path'];
        $size = (int) $check['size'];
        $maxBytes = (int) (config('youtube.artifacts.max_file_bytes') ?? (8 * 1024 * 1024 * 1024));

        if ($maxBytes > 0 && $size > $maxBytes) {
            return $this->invalidVideo($path, $size, "fichier trop volumineux ({$size} octets)");
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return $this->invalidVideo($path, $size, 'fichier illisible');
        }

        try {
            $header = fread($handle, 12);

            if ($header === false || strlen($header) < 12 || substr($header, 4, 4) !== 'ftyp') {
                return $this->invalidVideo($path, $size, 'en-tête MP4 invalide (ftyp absent)');
            }

            $offset = 0;
            $boxes = 0;
            $moovFound = false;
            $complete = false;

            // Parcours de TOUTES les boxes de premier niveau : s'arrêter à la
            // première box `moov` validerait un fichier tronqué juste après.
            while ($offset + 8 <= $size && $boxes < 1024) {
                if (fseek($handle, $offset) !== 0) {
                    break;
                }

                $raw = fread($handle, 8);

                if ($raw === false || strlen($raw) < 8) {
                    break;
                }

                $boxSize = unpack('N', substr($raw, 0, 4))[1];
                $type = substr($raw, 4, 4);
                $headerSize = 8;

                if ($boxSize === 1) {
                    $extended = fread($handle, 8);

                    if ($extended === false || strlen($extended) < 8) {
                        break;
                    }

                    // 'J' = entier non signé 64 bits big-endian (taille étendue).
                    $boxSize = unpack('J', $extended)[1];
                    $headerSize = 16;
                }

                // size=0 : la box couvre la fin du fichier ; sinon la box ne
                // peut ni être plus courte que son en-tête ni dépasser EOF.
                if ($boxSize === 0) {
                    $next = $size;
                } elseif ($boxSize < $headerSize) {
                    break;
                } else {
                    $next = $offset + $boxSize;

                    if ($next <= $offset || $next > $size) {
                        break;
                    }
                }

                if ($type === 'moov') {
                    $moovFound = true;
                }

                $offset = $next;
                $boxes++;

                if ($offset === $size) {
                    $complete = true;
                    break;
                }
            }
        } finally {
            fclose($handle);
        }

        if (! $complete) {
            return $this->invalidVideo($path, $size, 'table de boxes invalide ou tronquée');
        }

        if (! $moovFound) {
            return $this->invalidVideo($path, $size, 'atom moov absent — MP4 incomplet ou corrompu');
        }

        $identity = $this->identity($path, $size);
        $probeInfo = $this->probe($path, $identity);

        if ($probeInfo === null) {
            return $this->invalidVideo($path, $size, 'FFprobe exigé mais indisponible');
        }

        if (! ($probeInfo['ok'] ?? false)) {
            return $this->invalidVideo($path, $size, (string) ($probeInfo['error'] ?? 'validation FFprobe'));
        }

        return $check + [
            'code' => null,
            'identity' => $identity,
            'probe' => $probeInfo['info'],
        ];
    }

    /**
     * Vérifie que l'artefact validé n'a pas été remplacé entre le contrôle
     * et la consommation par l'upload (TOCTOU).
     *
     * @return array{ok: bool, path: ?string, size: int, error: ?string, code: ?string, identity: ?string, probe: ?array<string, mixed>}
     */
    public function assertUnchanged(string $relativePath, ?string $expectedIdentity): array
    {
        $current = $this->checkVideo($relativePath);

        if (! $current['ok']) {
            return $current;
        }

        if ($expectedIdentity === null || $current['identity'] !== $expectedIdentity) {
            return array_replace($current, [
                'ok' => false,
                'error' => 'Artefact L3 modifié ou remplacé après validation — upload refusé.',
                'code' => 'invalid_video_artifact',
            ]);
        }

        return $current;
    }

    /**
     * Identité légère : assez sensible pour détecter un remplacement, sans
     * lire l'intégralité d'une vidéo de plusieurs centaines de Mo.
     */
    private function identity(string $absolute, int $size): string
    {
        clearstatcache(true, $absolute);
        $stat = @stat($absolute);

        if ($stat === false) {
            return '';
        }

        $head = '';
        $tail = '';
        $handle = @fopen($absolute, 'rb');

        if ($handle !== false) {
            $head = (string) fread($handle, 65536);

            if ($size > 65536) {
                @fseek($handle, -65536, SEEK_END);
                $tail = (string) fread($handle, 65536);
            }

            fclose($handle);
        }

        return implode(':', [
            (int) $stat['size'],
            (int) $stat['mtime'],
            (int) $stat['ino'],
            hash('sha256', $head),
            hash('sha256', $tail),
        ]);
    }

    /**
     * @return array{ok: bool, error: ?string, info: array<string, mixed>}|null Null si FFprobe est désactivé.
     */
    private function probe(string $absolute, string $identity): ?array
    {
        if (! (bool) (config('youtube.artifacts.ffprobe_enabled') ?? true)) {
            // Ne jamais déclarer PASS une validation FFprobe qui n'a pas eu
            // lieu : le refus est explicite et traçable.
            return [
                'ok' => false,
                'error' => 'Validation FFprobe désactivée : artefact refusé par principe (aucune validation de décodabilité exécutée).',
                'info' => ['probe' => 'disabled', 'identity' => $identity],
            ];
        }

        return FfprobeVideoProbe::fromConfig()->probe($absolute);
    }

    /**
     * @return array{ok: false, path: string, size: int, error: string, code: string, identity: null, probe: null}
     */
    private function invalidVideo(string $path, int $size, string $reason): array
    {
        return ['ok' => false, 'path' => $path, 'size' => $size,
            'error' => "MP4 L3 inexploitable ({$reason}) : {$path}.",
            'code' => 'invalid_video_artifact',
            'identity' => null,
            'probe' => null, ];
    }

    /** Nettoyage pour affichage (jamais de secret dans les chemins, par principe). */
    public static function displayPath(?string $path): string
    {
        return SecretScrubber::clean((string) $path, 300);
    }
}
