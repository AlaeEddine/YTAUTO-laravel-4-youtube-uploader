<?php

/**
 * NJ63 isolated, idempotent recovery harness (dry-run by default).
 *
 * Reads the REAL L3 artifacts read-only, copies them into an isolated L4
 * storage sandbox, validates them, enforces a disk preflight and an exclusive
 * per-job lock, then records a manifest/report. It NEVER writes to the L3
 * database, NEVER dispatches a queue job, NEVER publishes, and NEVER renders
 * unless --render is explicitly passed (still only inside the sandbox).
 */

declare(strict_types=1);

/** Racine L3 résolue depuis l'environnement (aucun chemin machine en dur). */
function l3_base(): string
{
    $configured = trim((string) (getenv('L3_STORAGE_PATH') ?: ''));

    return rtrim($configured !== '' ? $configured : (__DIR__.'/../../storage/app/l3-source'), '/\\');
}

/** FFprobe résolu depuis l'environnement (PATH sinon L4_FFPROBE_BINARY). */
function ffprobe_binary(): string
{
    $configured = trim((string) (getenv('L4_FFPROBE_BINARY') ?: ''));

    return $configured !== '' ? $configured : 'ffprobe';
}

/** Chemin L3 lisible à partir d'une relatif (séparateur hôte). */
function l3_path(string $relative): string
{
    return l3_base().DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
}

/** @param list<string> $args */
function run_cmd(array $args): array
{
    $desc = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $proc = @proc_open($args, $desc, $pipes);
    if (! is_resource($proc)) {
        return ['exit' => -1, 'out' => '', 'err' => 'proc_open failed'];
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);

    return ['exit' => $exit, 'out' => (string) $out, 'err' => (string) $err];
}

/** @return array<string,mixed> */
function probe(string $path): array
{
    $r = run_cmd([ffprobe_binary(), '-v', 'error', '-show_entries',
        'format=duration,size:stream=codec_name,codec_type,sample_rate,channels,width,height',
        '-of', 'json', $path]);

    return [
        'exit' => $r['exit'],
        'json' => json_decode($r['out'], true),
        'stderr' => trim($r['err']),
    ];
}

/** @return array<string,mixed> */
function fail(string $reason, array $extra = [], int $code = 1): array
{
    return ['ok' => false, 'reason' => $reason] + $extra + ['_exit' => $code];
}

/** @return array<string,mixed> */
function main(array $argv): array
{
    $sandboxRoot = (string) ($argv[1] ?? '');
    $render = in_array('--render', $argv, true);
    if ($sandboxRoot === '') {
        return fail('missing sandbox root');
    }
    $sandbox = rtrim($sandboxRoot, '\\/');
    if (! is_dir($sandbox) && ! @mkdir($sandbox, 0777, true)) {
        return fail('cannot create sandbox');
    }

    $disk = DIRECTORY_SEPARATOR;
    $audioRel = 'audio\\narration_job_63_20261128_050033_9ecn.wav';
    $srtRel = 'transcript\\narration_job_63_20261128_104828.srt';
    $txtRel = 'transcript\\narration_job_63_20261128_104828.txt';
    $thumbRel = 'thumbnail\\narration_job_63_20261128_102217.jpg';
    $dbThumbRel = 'thumbnail\\narration_job_63_20261128_104828.jpg';
    $partialRel = 'video\\narration_job_63_20261128_081904.mp4';

    $sources = [
        'audio' => l3_path($audioRel),
        'srt' => l3_path($srtRel),
        'txt' => l3_path($txtRel),
        'thumbnail' => l3_path($thumbRel),
    ];
    foreach ($sources as $key => $path) {
        if (! is_file($path)) {
            return fail("missing source: {$key}", ['path' => $path]);
        }
    }

    $lockPath = $sandbox.$disk.'job63.lock';
    $lock = @fopen($lockPath, 'c');
    if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) fclose($lock);
        return fail('concurrent recovery already holds the lock', ['lock' => $lockPath], 3);
    }

    try {
        $free = @disk_free_space($sandbox);
        $required = 2 * 1024 * 1024 * 1024; // 2 GiB: ~4-5x comparable 1080p60 outputs.
        if ($free === false || $free < $required) {
            return fail('disk preflight failed', [
                'free_bytes' => $free, 'required_bytes' => $required,
            ], 4);
        }

        $copies = [];
        foreach ($sources as $key => $src) {
            $dst = $sandbox.$disk.str_replace('\\', $disk, $key.'.'.pathinfo($src, PATHINFO_EXTENSION));
            if (! @copy($src, $dst)) {
                return fail('copy failed', ['key' => $key]);
            }
            $copies[$key] = $dst;
        }

        $audioProbe = probe($copies['audio']);
        $audioFmt = $audioProbe['json']['format'] ?? [];
        $audioStream = null;
        foreach (($audioProbe['json']['streams'] ?? []) as $s) {
            if (($s['codec_type'] ?? '') === 'audio') { $audioStream = $s; break; }
        }
        $duration = (float) ($audioFmt['duration'] ?? 0);
        if ($audioProbe['exit'] !== 0 || $duration < 220.0 || $duration > 224.0
            || ($audioStream['codec_name'] ?? '') !== 'pcm_s16le') {
            return fail('audio validation failed', ['probe' => $audioProbe]);
        }

        $thumbProbe = probe($copies['thumbnail']);
        $videoStream = null;
        foreach (($thumbProbe['json']['streams'] ?? []) as $s) {
            if (($s['codec_type'] ?? '') === 'video') { $videoStream = $s; break; }
        }
        if ($thumbProbe['exit'] !== 0 || filesize($copies['thumbnail']) < 5000
            || (int) ($videoStream['width'] ?? 0) !== 1280 || (int) ($videoStream['height'] ?? 0) !== 720) {
            return fail('thumbnail validation failed', ['probe' => $thumbProbe]);
        }

        $srt = (string) file_get_contents($copies['srt']);
        $txt = (string) file_get_contents($copies['txt']);
        if (strlen(trim($srt)) < 100 || strlen(trim($txt)) < 100
            || preg_match_all('/(\d{2}:\d{2}:\d{2},\d{3})\s*-->\s*(\d{2}:\d{2}:\d{2},\d{3})/', $srt) < 5) {
            return fail('transcript validation failed');
        }
        $toSeconds = static function (string $t): float {
            [$h, $m, $rest] = explode(':', $t);
            [$s, $ms] = explode(',', $rest);
            return (int) $h * 3600 + (int) $m * 60 + (int) $s + ((int) $ms / 1000);
        };
        preg_match_all('/(\d{2}:\d{2}:\d{2},\d{3})\s*-->\s*(\d{2}:\d{2}:\d{2},\d{3})/', $srt, $m);
        $lastEnd = 0.0;
        $cues = count($m[1]);
        foreach ($m[2] as $end) {
            $sec = $toSeconds($end);
            if ($sec < $lastEnd || $sec > $duration + 2.0) {
                return fail('SRT timing invalid', ['cue_end' => $sec, 'audio_duration' => $duration]);
            }
            $lastEnd = $sec;
        }

        $dbThumb = l3_path($dbThumbRel);
        $partial = l3_path($partialRel);
        $rejected = [
            'db_referenced_thumbnail' => [
                'path' => $dbThumb,
                'exists' => is_file($dbThumb),
                'bytes' => is_file($dbThumb) ? filesize($dbThumb) : null,
                'decision' => 'rejected_zero_byte_or_invalid',
            ],
            'partial_video' => [
                'path' => $partial,
                'exists' => is_file($partial),
                'bytes' => is_file($partial) ? filesize($partial) : null,
                'decision' => 'rejected_never_promoted',
            ],
        ];

        $hashes = [];
        foreach ($copies as $key => $path) {
            $hashes[$key] = hash_file('sha256', $path);
        }
        $manifestPath = $sandbox.$disk.'manifest.json';
        $reportPath = $sandbox.$disk.'report.json';
        $manifest = [
            'job_id' => 63,
            'inputs' => $hashes,
            'audio_duration_seconds' => $duration,
            'srt_cues' => $cues,
            'thumbnail' => ['width' => (int) ($videoStream['width'] ?? 0), 'height' => (int) ($videoStream['height'] ?? 0)],
            'rejected' => $rejected,
        ];

        if (is_file($manifestPath) && is_file($reportPath)) {
            $oldManifest = json_decode((string) file_get_contents($manifestPath), true);
            $oldReport = json_decode((string) file_get_contents($reportPath), true);
            if (is_array($oldManifest) && is_array($oldReport)
                && ($oldManifest['inputs'] ?? null) === $manifest['inputs']
                && ($oldReport['ok'] ?? false) === true) {
                $report = ['ok' => true, 'idempotent_skip' => true,
                    'reason' => 'matching manifest and passing report; renderer not invoked',
                    'manifest' => $manifestPath, 'previous_report' => $reportPath];
                file_put_contents($sandbox.$disk.'idempotent_skip.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                return $report;
            }
        }

        file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $out = $sandbox.$disk.'video'.$disk.'narration_job_63_isolated.mp4';
        if (! is_dir(dirname($out))) @mkdir(dirname($out), 0777, true);
        $renderResult = null;
        if ($render) {
            // Explicit opt-in only. The renderer itself must be pointed at the
            // sandbox URL/output; no production DB row or queue job is touched.
            $renderResult = fail('renderer invocation requires a sandbox URL; dry-run only in this slice');
        }

        $report = [
            'ok' => true,
            'idempotent_skip' => false,
            'render_executed' => false,
            'render_status' => $render ? 'NOT RUN (no sandbox URL)' : 'NOT RUN (dry-run)',
            'disk_preflight' => ['free_bytes' => $free, 'required_bytes' => $required, 'ok' => true],
            'validation' => [
                'audio_codec' => $audioStream['codec_name'] ?? null,
                'audio_duration_seconds' => $duration,
                'sample_rate' => $audioStream['sample_rate'] ?? null,
                'channels' => $audioStream['channels'] ?? null,
                'transcript_cues' => $cues,
                'thumbnail_dimensions' => [$videoStream['width'] ?? null, $videoStream['height'] ?? null],
                'rejected' => $rejected,
            ],
            'manifest' => $manifestPath,
            'outputs' => $copies,
            'render_result' => $renderResult,
            'safety' => [
                'production_db_writes' => 0,
                'queue_dispatches' => 0,
                'youtube_calls' => 0,
                'l3_storage_writes' => 0,
            ],
        ];
        file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $report;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

$result = main($argv);
$exit = (int) ($result['_exit'] ?? 0);
unset($result['_exit']);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), PHP_EOL;
exit($exit);
