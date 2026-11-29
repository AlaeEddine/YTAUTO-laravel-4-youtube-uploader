<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\UploadEvent;
use App\Models\UploadSlot;
use App\Services\L4\Google\FakeYoutubeGateway;
use App\Services\L4\L3Storage;
use App\Services\L4\UploadPipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\Support\CreatesL3Tables;
use Tests\TestCase;

/**
 * Audit MP4 de la frontière de confiance L3 -> L4.
 *
 * Tous les artefacts sont locaux et simulés. Aucun appel YouTube réel,
 * aucune écriture L3, aucun rendu TTS/vidéo. FFprobe est utilisé en lecture
 * seule lorsqu'il est disponible ; son absence est un refus explicite.
 */
final class Mp4IntegrityTest extends TestCase
{
    use CreatesL3Tables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createL3Tables();
        UploadSlot::query()->delete();
    }

    private function bytes(string $fixture): string
    {
        $path = __DIR__.'/../Fixtures/mp4/'.$fixture;

        return (string) file_get_contents($path);
    }

    private function write(string $relative, string $contents): string
    {
        $base = $this->fakeL3Storage();
        @mkdir($base.'/'.dirname($relative), 0777, true);
        file_put_contents($base.'/'.$relative, $contents);

        return $relative;
    }

    private function makeUpload(string $path, int $jobId = 9500): Upload
    {
        $channel = $this->connectChannel('fr');

        return Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => $jobId,
            'source_ref' => 'l3:narration_jobs:'.$jobId,
            'language' => 'fr',
            'title' => 'Titre contrôlé',
            'description' => 'Description contrôlée',
            'tags' => ['emploi'],
            'video_path_l3' => $path,
            'privacy' => 'public',
            'category_id' => 27,
            'status' => Upload::STATUS_PENDING,
        ]);
    }

    private function createReparseLink(string $target, string $link): bool
    {
        if (@symlink($target, $link)) {
            return true;
        }

        if (PHP_OS_FAMILY === 'Windows' && function_exists('exec')) {
            $command = 'cmd /c mklink /J '.escapeshellarg($link).' '.escapeshellarg($target).' 2>nul';
            exec($command, $output, $code);

            return $code === 0;
        }

        return false;
    }

    public function test_valid_mp4_are_probed_and_no_audio_is_not_rejected_by_default(): void
    {
        $av = $this->write('videos/valid_av.mp4', $this->bytes('valid_av.mp4'));
        $silent = $this->write('videos/valid_noaudio.mp4', $this->bytes('valid_noaudio.mp4'));
        $storage = app(L3Storage::class);

        $withAudio = $storage->checkVideo($av);
        $withoutAudio = $storage->checkVideo($silent);

        $this->assertTrue($withAudio['ok'], (string) ($withAudio['error'] ?? ''));
        $this->assertTrue($withoutAudio['ok'], (string) ($withoutAudio['error'] ?? ''));
        $this->assertSame('ffprobe', $withAudio['probe']['probe'] ?? null);
        $this->assertSame('ffprobe', $withoutAudio['probe']['probe'] ?? null);
        $this->assertSame('h264', $withAudio['probe']['video_codec'] ?? null);
        $this->assertSame('aac', $withAudio['probe']['audio_codec'] ?? null);
        $this->assertNull($withoutAudio['probe']['audio_codec'] ?? null);
        $this->assertGreaterThan(0, (float) ($withAudio['probe']['duration'] ?? 0));
        $this->assertSame(320, (int) ($withAudio['probe']['width'] ?? 0));
        $this->assertSame(240, (int) ($withAudio['probe']['height'] ?? 0));
        $this->assertSame(0, FakeYoutubeGateway::count('upload'));
    }

    public function test_audio_can_be_required_by_explicit_contract_only(): void
    {
        $silent = $this->write('videos/silent.mp4', $this->bytes('valid_noaudio.mp4'));
        $av = $this->write('videos/with_audio.mp4', $this->bytes('valid_av.mp4'));
        config(['youtube.artifacts.require_audio' => true]);
        $storage = app(L3Storage::class);

        $silentResult = $storage->checkVideo($silent);
        $avResult = $storage->checkVideo($av);

        $this->assertFalse($silentResult['ok']);
        $this->assertStringContainsString('audio', (string) $silentResult['error']);
        $this->assertTrue($avResult['ok'], (string) ($avResult['error'] ?? ''));
    }

    public function test_ffprobe_missing_or_disabled_is_an_explicit_refusal_not_a_pass(): void
    {
        $video = $this->write('videos/probe-guard.mp4', $this->bytes('valid_av.mp4'));
        $base = $this->fakeL3Storage();
        config(['youtube.artifacts.ffprobe_binary' => $base.'/does-not-exist']);
        $missing = app(L3Storage::class)->checkVideo($video);

        $this->assertFalse($missing['ok']);
        $this->assertStringContainsString('FFprobe exigé mais indisponible', (string) $missing['error']);

        config([
            'youtube.artifacts.ffprobe_binary' => null,
            'youtube.artifacts.ffprobe_enabled' => false,
        ]);
        $disabled = app(L3Storage::class)->checkVideo($video);

        $this->assertFalse($disabled['ok']);
        $this->assertStringContainsString('désactivée', (string) $disabled['error']);
        $this->assertSame(0, FakeYoutubeGateway::count('upload'));
    }

    public function test_ftyp_only_empty_and_random_files_are_refused(): void
    {
        $storage = app(L3Storage::class);

        $ftypOnly = $this->write('videos/ftyp-only.mp4', $this->bytes('fake_ftyp_only.mp4'));
        $empty = $this->write('videos/empty.mp4', $this->bytes('empty.mp4'));
        $random = $this->write('videos/random.mp4', $this->bytes('random_corrupt.mp4'));

        foreach ([$ftypOnly, $empty, $random] as $path) {
            $result = $storage->checkVideo($path);
            $this->assertFalse($result['ok'], $path.'must be rejected');
            $this->assertSame('invalid_video_artifact', $result['code']);
        }
    }

    public function test_truncated_moov_trailing_bytes_and_invalid_offsets_are_refused(): void
    {
        $storage = app(L3Storage::class);

        $cases = [
            $this->write('videos/moov-truncated.mp4', $this->bytes('moov_truncated.mp4')),
            $this->write('videos/trailing-bytes.mp4', $this->bytes('truncated_after_moov.mp4')),
            $this->write('videos/bad-offsets.mp4', $this->bytes('invalid_offsets.mp4')),
        ];

        foreach ($cases as $path) {
            $result = $storage->checkVideo($path);
            $this->assertFalse($result['ok'], $path.'must be rejected');
            $this->assertSame('invalid_video_artifact', $result['code']);
        }
    }

    public function test_unreadable_file_is_refused_with_explicit_access_error(): void
    {
        $video = $this->write('videos/denied.mp4', $this->bytes('valid_av.mp4'));
        $storage = new L3Storage($this->fakeL3Storage(), static fn (string $path): bool => false);

        $result = $storage->checkVideo($video);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('non lisible', (string) $result['error']);
        $this->assertSame('invalid_video_artifact', $result['code']);
    }

    public function test_absolute_traversal_dot_and_reparse_paths_are_refused(): void
    {
        $base = $this->fakeL3Storage();
        $storage = new L3Storage($base);
        $outside = sys_get_temp_dir().'/l4-outside-'.uniqid();
        @mkdir($outside, 0777, true);
        @mkdir($base.'/links', 0777, true);
        file_put_contents($outside.'/secret.mp4', $this->bytes('valid_av.mp4'));
        $link = $base.'/links/escape';

        $this->assertTrue(
            $this->createReparseLink($outside, $link),
            'Ce test exige la création d’un lien symbolique ou d’une jonction Windows.'
        );

        foreach ([
            '/etc/passwd',
            'C:\\secret.mp4',
            'videos/../../secret.mp4',
            'videos/./valid.mp4',
            'links/escape/secret.mp4',
        ] as $path) {
            $this->assertNull($storage->absolute($path), $path.'must not resolve');
        }

        $this->assertFalse($storage->checkVideo('links/escape/secret.mp4')['ok']);
        $this->assertSame(0, FakeYoutubeGateway::count('upload'));
    }

    public function test_replacement_and_deletion_between_validation_and_upload_are_refused(): void
    {
        $video = $this->write('videos/mutable.mp4', $this->bytes('valid_av.mp4'));
        $storage = app(L3Storage::class);
        $validated = $storage->checkVideo($video);
        $this->assertTrue($validated['ok']);

        file_put_contents(
            $this->fakeL3Storage().'/'.$video,
            $this->bytes('valid_noaudio.mp4')
        );
        clearstatcache(true, $this->fakeL3Storage().'/'.$video);
        $replaced = $storage->assertUnchanged($video, (string) $validated['identity']);

        $this->assertFalse($replaced['ok']);
        $this->assertStringContainsString('modifié ou remplacé', (string) $replaced['error']);

        $validated = $storage->checkVideo($video);
        $this->assertTrue($validated['ok']);
        unlink($this->fakeL3Storage().'/'.$video);
        clearstatcache(true, $this->fakeL3Storage().'/'.$video);
        $deleted = $storage->assertUnchanged($video, (string) $validated['identity']);

        $this->assertFalse($deleted['ok']);
        $this->assertSame(0, FakeYoutubeGateway::count('upload'));
    }

    public function test_invalid_artifact_never_reaches_youtube_quota_or_queue(): void
    {
        $video = $this->write('videos/rejected.mp4', $this->bytes('moov_truncated.mp4'));
        $upload = $this->makeUpload($video, 9600);
        $quotaBefore = DB::table('l4_quota_usage')->count();
        Log::spy();

        app(UploadPipeline::class)->process($upload);

        $upload->refresh();
        $this->assertSame(Upload::STATUS_FAILED, $upload->status);
        $this->assertNull($upload->youtube_video_id);
        $this->assertStringContainsString('L3 inexploitable', (string) $upload->last_error);
        $this->assertSame(0, FakeYoutubeGateway::count('upload'));
        $this->assertSame($quotaBefore, DB::table('l4_quota_usage')->count());
        $this->assertSame(0, DB::table('l4_jobs')->count());
        $this->assertSame(
            'invalid_video_artifact',
            UploadEvent::where('upload_id', $upload->id)->value('error_code')
        );
        Log::shouldHaveReceived('warning')->with(
            'L4 refuse un artefact L3 inexploitable — régénération L3 requise',
            Mockery::on(fn ($context): bool => ($context['narration_job_id'] ?? null) === 9600
                && ($context['source_ref'] ?? null) === 'l3:narration_jobs:9600')
        );
    }
}
