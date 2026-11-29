<?php
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
use App\Models\Upload;
use App\Services\L4\UploadService;
use Illuminate\Support\Facades\Queue;
Queue::fake();
$arg = json_decode($argv[1] ?? '{}', true);
$id = (int) ($arg['id'] ?? 0);
$u = Upload::with('channel')->findOrFail($id);
$res = app(UploadService::class)->dispatchSafely($u);
echo json_encode(['id' => $id, 'ok' => (bool) ($res['ok'] ?? false), 'reason' => $res['reason'] ?? null], JSON_UNESCAPED_UNICODE);
