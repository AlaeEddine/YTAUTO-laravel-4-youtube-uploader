<?php
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Upload;
use App\Services\L4\PublishingScheduler;
use App\Services\L4\UploadService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

Queue::fake();
Artisan::call('config:clear');
if (getenv('DB_DATABASE')) {
    Config::set('database.connections.mysql.host', getenv('DB_HOST') ?: config('database.connections.mysql.host'));
    Config::set('database.connections.mysql.port', getenv('DB_PORT') ?: config('database.connections.mysql.port'));
    Config::set('database.connections.mysql.database', getenv('DB_DATABASE'));
    Config::set('database.connections.mysql.username', getenv('DB_USERNAME') ?: config('database.connections.mysql.username'));
    Config::set('database.connections.mysql.password', getenv('DB_PASSWORD') ?: config('database.connections.mysql.password'));
    Config::set('database.default', 'mysql');
    DB::purge('mysql');
    DB::reconnect('mysql');
}

$payload = json_decode(base64_decode($argv[1] ?? ''), true) ?: [];
$ids = $payload['ids'] ?? [];
$mode = $payload['mode'] ?? 'dispatch';
$holdSeconds = (int) ($payload['hold_seconds'] ?? 0);
$lockDay = $payload['lock_day'] ?? '2026-12-01';
$lockName = $payload['lock_name'] ?? ('l4_cadence_'.$lockDay);
$lockTimeout = (int) ($payload['lock_timeout'] ?? 10);
$killAfterAcquire = (bool) ($payload['kill_after_acquire'] ?? false);
$reportFile = $payload['report_file'] ?? null;
$svc = app(UploadService::class);
$scheduler = app(PublishingScheduler::class);
$db = DB::connection()->getDatabaseName();
$connId = (int) (DB::selectOne('SELECT CONNECTION_ID() AS id')->id ?? 0);

$emit = function (array $data) use ($db, $connId, $reportFile) {
    $row = array_merge(['db'=>$db,'pid'=>getmypid(),'connection_id'=>$connId,'ts'=>microtime(true)], $data);
    echo json_encode($row, JSON_UNESCAPED_UNICODE).PHP_EOL;
    if (is_string($reportFile) && $reportFile !== '') {
        @file_put_contents($reportFile, json_encode($row, JSON_UNESCAPED_UNICODE).PHP_EOL, FILE_APPEND);
    }
};

$touchBarrier = function (string $dir, string $name): void {
    if ($dir !== '') @file_put_contents(rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$name, (string) microtime(true));
};
$waitBarrier = function (string $dir, string $name, int $timeoutSeconds = 20): bool {
    $file = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$name;
    $deadline = microtime(true) + $timeoutSeconds;
    while (microtime(true) < $deadline) {
        if (file_exists($file)) return true;
        usleep(50000);
    }
    return false;
};

try {
if ($mode === 'stale_a_lock_holder') {
    // Worker A: acquire the real cadence lock, publish a barrier, lose the
    // MySQL session on external KILL, then try to resume the old operation
    // and validate it. The stale transaction/session must be rejected.
    $dir = (string) ($payload['barrier_dir'] ?? '');
    $id = (int) ($ids[0] ?? 0);
    $day = \Illuminate\Support\Carbon::parse($lockDay, 'Africa/Casablanca');
    try {
        $scheduler->withCadenceLock($day, function () use ($emit, $touchBarrier, $waitBarrier, $dir, $id, $svc, $connId) {
            $emit(['ok'=>true,'mode'=>'stale_a_lock_holder','event'=>'acquired','upload_id'=>$id,'owner_connection_id'=>$connId]);
            $touchBarrier($dir, 'a_acquired');
            if (! $waitBarrier($dir, 'a_killed', 25)) {
                $emit(['ok'=>false,'mode'=>'stale_a_lock_holder','event'=>'barrier_timeout']);
                return 'barrier_timeout';
            }
            $emit(['ok'=>true,'mode'=>'stale_a_lock_holder','event'=>'resume_attempt','owner_connection_id'=>$connId]);
            $staleOk = false;
            $staleReason = null;
            try {
                // Try to validate the old business operation on the stale
                // connection/transaction: force a YouTube ID and reservation.
                $u = Upload::with('channel')->find($id);
                if ($u) {
                    $u->status = Upload::STATUS_UPLOADING;
                    $u->youtube_video_id = 'STALE_A_'.$id;
                    $u->save();
                    $staleOk = true;
                }
            } catch (\Throwable $e) {
                $staleReason = get_class($e).': '.$e->getMessage();
            }
            $emit([
                'ok'=>!$staleOk,
                'mode'=>'stale_a_lock_holder',
                'event'=>'resume_rejected',
                'stale_write_succeeded'=>$staleOk,
                'reason'=>$staleReason,
            ]);
            $touchBarrier($dir, 'a_resumed');
            return $staleOk ? 'stale_write_succeeded' : 'rejected';
        }, $lockTimeout);
        $emit(['ok'=>true,'mode'=>'stale_a_lock_holder','event'=>'returned']);
    } catch (\Throwable $e) {
        $emit(['ok'=>false,'mode'=>'stale_a_lock_holder','event'=>'exception','reason'=>$e->getMessage(),'class'=>get_class($e)]);
        $touchBarrier($dir, 'a_resumed');
    }
    exit;
}

if ($mode === 'hold_lock') {
    $day = \Illuminate\Support\Carbon::parse($lockDay, 'Africa/Casablanca');
    try {
        $scheduler->withCadenceLock($day, function () use ($holdSeconds, $emit, $lockName) {
            $emit(['ok'=>true,'mode'=>'hold_lock','lock'=>$lockName,'event'=>'acquired']);
            if ($holdSeconds > 0) sleep($holdSeconds);
        }, $lockTimeout);
        $emit(['ok'=>true,'mode'=>'hold_lock_released']);
    } catch (\Throwable $e) {
        $emit(['ok'=>false,'mode'=>'hold_lock','reason'=>$e->getMessage(),'class'=>get_class($e)]);
    }
    exit;
}

if ($mode === 'hold_lock_raw') {
    try {
        $row = DB::selectOne('SELECT GET_LOCK(?, ?) AS l', [$lockName, $lockTimeout]);
        $got = $row->l ?? $row->L ?? null;
        $emit(['ok'=>(int)$got===1,'mode'=>'hold_lock_raw','lock'=>$lockName,'got'=>$got,'event'=>'acquired_or_failed']);
        if ((int) $got === 1) {
            if ($killAfterAcquire) {
                DB::disconnect('mysql');
                $emit(['ok'=>true,'mode'=>'hold_lock_raw','event'=>'disconnected']);
                sleep($holdSeconds > 0 ? $holdSeconds : 2);
                exit;
            }
            if ($holdSeconds > 0) sleep($holdSeconds);
            try { DB::selectOne('SELECT RELEASE_LOCK(?) AS r', [$lockName]); } catch (\Throwable $e) {}
            $emit(['ok'=>true,'mode'=>'hold_lock_raw','event'=>'released']);
        }
    } catch (\Throwable $e) {
        $emit(['ok'=>false,'mode'=>'hold_lock_raw','reason'=>$e->getMessage(),'class'=>get_class($e)]);
    }
    exit;
}

if ($mode === 'hold_lock_and_report') {
    $day = \Illuminate\Support\Carbon::parse($lockDay, 'Africa/Casablanca');
    try {
        $scheduler->withCadenceLock($day, function () use ($holdSeconds, $emit, $lockName) {
            $emit(['ok'=>true,'mode'=>'hold_lock_and_report','lock'=>$lockName,'event'=>'acquired']);
            while ($holdSeconds > 0) { sleep(1); $holdSeconds--; }
        }, $lockTimeout);
        $emit(['ok'=>true,'mode'=>'hold_lock_and_report','event'=>'released']);
    } catch (\Throwable $e) {
        $emit(['ok'=>false,'mode'=>'hold_lock_and_report','reason'=>$e->getMessage(),'class'=>get_class($e)]);
    }
    exit;
}

if ($mode === 'try_lock') {
    try {
        $row = DB::selectOne('SELECT GET_LOCK(?, ?) AS l', [$lockName, $lockTimeout]);
        $got = $row->l ?? $row->L ?? null;
        $emit(['ok'=>(int)$got===1,'mode'=>'try_lock','lock'=>$lockName,'got'=>$got,'timeout'=>$lockTimeout]);
        if ((int) $got === 1) {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS r', [$lockName]);
        }
    } catch (\Throwable $e) {
        $emit(['ok'=>false,'mode'=>'try_lock','reason'=>$e->getMessage(),'class'=>get_class($e)]);
    }
    exit;
}

if ($mode === 'dispatch_after_lock_wait') {
    $day = \Illuminate\Support\Carbon::parse($lockDay, 'Africa/Casablanca');
    try {
        $res = $scheduler->withCadenceLock($day, function () use ($ids, $svc, $emit) {
            $emit(['ok'=>true,'mode'=>'dispatch_after_lock_wait','event'=>'acquired']);
            $out = [];
            foreach ($ids as $id) {
                $u = Upload::with('channel')->find($id);
                $out[] = $svc->dispatchSafely($u);
            }
            return $out;
        }, $lockTimeout);
        $emit(['ok'=>true,'mode'=>'dispatch_after_lock_wait','event'=>'done','result'=>$res]);
    } catch (\Throwable $e) {
        $emit(['ok'=>false,'mode'=>'dispatch_after_lock_wait','reason'=>$e->getMessage(),'class'=>get_class($e)]);
    }
    exit;
}

if ($mode === 'fail_after_lock') {
    $day = \Illuminate\Support\Carbon::parse($lockDay, 'Africa/Casablanca');
    try {
        $scheduler->withCadenceLock($day, function () use ($ids, $emit) {
            $id = $ids[0] ?? null;
            $emit(['ok'=>true,'mode'=>'fail_after_lock_inside','id'=>$id]);
            throw new RuntimeException('boom-after-lock');
        }, $lockTimeout);
    } catch (\Throwable $e) {
        $emit(['ok'=>false,'mode'=>'fail_after_lock','reason'=>$e->getMessage(),'class'=>get_class($e)]);
    }
    exit;
}

if ($mode === 'dispatch_kill_before_commit') {
    // Real UploadService dispatch path, but kill MySQL session during transaction before commit.
    $id = (int) ($ids[0] ?? 0);
    $adminPdo = null;
    try {
        $admin = config('database.connections.mysql');
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s', $admin['host'], $admin['port'], $admin['database']);
        $adminPdo = new PDO($dsn, $admin['username'], $admin['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $killerConnId = (int) $adminPdo->query('SELECT CONNECTION_ID() AS id')->fetch(PDO::FETCH_ASSOC)['id'];
        $emit(['ok'=>true,'mode'=>'dispatch_kill_before_commit','event'=>'admin_ready','admin_connection_id'=>$killerConnId]);
        DB::listen(function ($query) use ($adminPdo, $emit, $id) {
            static $killed = false;
            if ($killed) return;
            $sql = strtolower($query->sql);
            // Kill after reservation update inside transaction, before commit.
            if (str_contains($sql, 'update') && str_contains($sql, 'l4_uploads') && str_contains($sql, 'status')) {
                $appConn = (int) (DB::selectOne('SELECT CONNECTION_ID() AS id')->id ?? 0);
                $emit(['ok'=>true,'mode'=>'dispatch_kill_before_commit','event'=>'about_to_kill','target_connection_id'=>$appConn,'sql'=>$query->sql]);
                try { $adminPdo->exec('KILL CONNECTION '.$appConn); $killed = true; $emit(['ok'=>true,'event'=>'killed','target_connection_id'=>$appConn]); } catch (\Throwable $e) { $emit(['ok'=>false,'event'=>'kill_failed','reason'=>$e->getMessage()]); }
            }
        });
        $u = Upload::with('channel')->find($id);
        $res = $svc->dispatchSafely($u);
        $emit(['ok'=>(bool)($res['ok']??false),'mode'=>'dispatch_kill_before_commit','event'=>'dispatch_returned','result'=>$res,'status_after'=>Upload::find($id)?->status]);
    } catch (\Throwable $e) {
        $fresh = null;
        try { DB::purge('mysql'); DB::reconnect('mysql'); $fresh = Upload::find($id); } catch (\Throwable $e2) {}
        $emit(['ok'=>false,'mode'=>'dispatch_kill_before_commit','event'=>'exception','reason'=>$e->getMessage(),'class'=>get_class($e),'status_after'=>$fresh?->status]);
    }
    exit;
}

if ($mode === 'dispatch_kill_after_commit_before_dispatch_return') {
    $id = (int) ($ids[0] ?? 0);
    try {
        $admin = config('database.connections.mysql');
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s', $admin['host'], $admin['port'], $admin['database']);
        $adminPdo = new PDO($dsn, $admin['username'], $admin['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        DB::listen(function ($query) use ($adminPdo, $emit) {
            static $killed = false;
            if ($killed) return;
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'release_lock')) {
                $appConn = (int) (DB::selectOne('SELECT CONNECTION_ID() AS id')->id ?? 0);
                $emit(['ok'=>true,'mode'=>'dispatch_kill_after_commit','event'=>'about_to_kill_on_release','target_connection_id'=>$appConn]);
                try { $adminPdo->exec('KILL CONNECTION '.$appConn); $killed = true; $emit(['ok'=>true,'event'=>'killed','target_connection_id'=>$appConn]); } catch (\Throwable $e) { $emit(['ok'=>false,'event'=>'kill_failed','reason'=>$e->getMessage()]); }
            }
        });
        $u = Upload::with('channel')->find($id);
        $res = $svc->dispatchSafely($u);
        $emit(['ok'=>(bool)($res['ok']??false),'mode'=>'dispatch_kill_after_commit_before_dispatch_return','event'=>'dispatch_returned','result'=>$res]);
    } catch (\Throwable $e) {
        try { DB::purge('mysql'); DB::reconnect('mysql'); } catch (\Throwable $e2) {}
        $emit(['ok'=>false,'mode'=>'dispatch_kill_after_commit_before_dispatch_return','event'=>'exception','reason'=>$e->getMessage(),'class'=>get_class($e),'status_after'=>Upload::find($id)?->status]);
    }
    exit;
}

if ($mode === 'dispatch_raw_kill_after_reserve') {
    $day = \Illuminate\Support\Carbon::parse($lockDay, 'Africa/Casablanca');
    $lock = 'l4_cadence_'.$day->format('Y-m-d');
    try {
        $row = DB::selectOne('SELECT GET_LOCK(?, 10) AS l', [$lock]);
        $got = (int) ($row->l ?? $row->L ?? 0);
        $emit(['ok'=>$got===1,'mode'=>'dispatch_raw_kill_after_reserve','event'=>'lock','got'=>$got]);
        if ($got !== 1) exit;
        DB::beginTransaction();
        $id = (int) ($ids[0] ?? 0);
        $before = DB::table('l4_uploads')->where('id',$id)->value('status');
        DB::table('l4_uploads')->where('id',$id)->update(['status'=>'uploading','updated_at'=>now()]);
        DB::commit();
        $emit(['ok'=>true,'mode'=>'dispatch_raw_kill_after_reserve','event'=>'reserved','id'=>$id,'status_before'=>$before]);
        DB::disconnect('mysql');
        $emit(['ok'=>true,'mode'=>'dispatch_raw_kill_after_reserve','event'=>'disconnected','id'=>$id]);
        exit(0);
    } catch (\Throwable $e) {
        $emit(['ok'=>false,'mode'=>'dispatch_raw_kill_after_reserve','reason'=>$e->getMessage(),'class'=>get_class($e)]);
    }
    exit;
}

if ($mode === 'dispatch_same_nj') {
    $id = (int) ($ids[0] ?? 0);
    $nj = (int) ($payload['nj'] ?? 0);
    $channelId = (int) ($payload['channel_id'] ?? 0);
    $publishAt = (string) ($payload['publish_at'] ?? '2026-12-01 19:00:00');
    try {
        // Concurrent real-path attempt: try to create+dispatch another upload with same narration_job_id.
        $existing = Upload::where('channel_id', $channelId)->where('narration_job_id', $nj)->first();
        if ($existing) {
            $res = $svc->dispatchSafely($existing);
            $emit(['ok'=>(bool)($res['ok']??false),'mode'=>'dispatch_same_nj','event'=>'existing_dispatch','id'=>$existing->id,'status'=>$existing->fresh()?->status,'result'=>$res]);
            exit;
        }
        $ch = \App\Models\Channel::find($channelId);
        $u = Upload::create([
            'channel_id'=>$channelId,'narration_job_id'=>$nj,'language'=>$ch?->code==='ar'?'ar':'fr-FR',
            'title'=>'T'.$nj,'video_path_l3'=>"videos/{$nj}.mp4",'status'=>Upload::STATUS_PENDING,'publish_at'=>$publishAt,'privacy'=>'private',
        ]);
        $res = $svc->dispatchSafely($u);
        $emit(['ok'=>(bool)($res['ok']??false),'mode'=>'dispatch_same_nj','event'=>'created_dispatch','id'=>$u->id,'status'=>$u->fresh()?->status,'result'=>$res]);
    } catch (\Throwable $e) {
        $emit(['ok'=>false,'mode'=>'dispatch_same_nj','event'=>'exception','reason'=>$e->getMessage(),'class'=>get_class($e)]);
    }
    exit;
}

foreach ($ids as $id) {
    $u = Upload::with('channel')->find($id);
    $before = $u ? $u->status : null;
    $countBefore = Upload::query()->whereIn('status',['pending','uploading','processing','scheduled','published'])->count();
    if (! $u) {
        $emit(['id'=>$id,'ok'=>false,'reason'=>'missing','count_before'=>$countBefore]);
        continue;
    }
    try {
        $res = $svc->dispatchSafely($u);
        $fresh = Upload::with('channel')->find($id);
        $emit([
            'id'=>(int)$id,'ok'=>(bool)($res['ok']??false),'reason'=>$res['reason']??null,
            'count_before'=>$countBefore,'status_before'=>$before,'status_after'=>$fresh?->status,
            'channel'=>$fresh?->channel?->code,'publish_at'=>(string)$fresh?->publish_at,
        ]);
    } catch (\Throwable $e) {
        $fresh = Upload::with('channel')->find($id);
        $emit([
            'id'=>(int)$id,'ok'=>false,'reason'=>'exception:'.$e->getMessage(),'class'=>get_class($e),
            'count_before'=>$countBefore,'status_before'=>$before,'status_after'=>$fresh?->status,
        ]);
    }
}
} catch (\Throwable $e) {
    $emit(['ok'=>false,'mode'=>'fatal','reason'=>$e->getMessage(),'class'=>get_class($e)]);
}
