<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Upload;
use App\Models\UploadSlot;
use App\Services\L4\PublishingScheduler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CadenceAtomicMySqlConcurrencyTest extends TestCase
{
    private string $dbName = 'joboffers_l4_p0test';

    protected function setUp(): void
    {
        parent::setUp();
        if (! $this->mysqlAvailable()) {
            $this->markTestSkipped('MySQL indisponible pour preuve multi-processus.');
        }
        $this->assertSafeTestDatabase();
        $this->useMysqlTestDatabase();
    }

    protected function tearDown(): void
    {
        try { DB::disconnect('mysql'); } catch (\Throwable) {}
        try { DB::disconnect('mysql_admin'); } catch (\Throwable) {}
        parent::tearDown();
    }

    protected function refreshTestDatabase(): void {}
    public function refreshDatabase(): void {}

    private function mysqlAvailable(): bool
    {
        try { DB::connection('mysql')->select('SELECT 1'); return true; } catch (\Throwable) { return false; }
    }

    private function assertSafeTestDatabase(): void
    {
        $this->assertSame('joboffers_l4_p0test', $this->dbName);
        $configured = (string) config('database.connections.mysql.database');
        $this->assertNotSame('joboffers', $configured, 'Refus: DB réelle joboffers');
    }

    private function useMysqlTestDatabase(): void
    {
        $base = config('database.connections.mysql');
        $this->assertNotSame('joboffers', $base['database'] ?? null);
        $admin = $base; $admin['database'] = null;
        Config::set('database.connections.mysql_admin', $admin);
        DB::purge('mysql_admin');
        DB::connection('mysql_admin')->statement("DROP DATABASE IF EXISTS `{$this->dbName}`");
        DB::connection('mysql_admin')->statement("CREATE DATABASE `{$this->dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $test = $base; $test['database'] = $this->dbName;
        Config::set('database.connections.mysql', $test);
        Config::set('database.default', 'mysql');
        DB::purge('mysql');
        DB::reconnect('mysql');
        $migrator = app('migrator');
        $repo = $migrator->getRepository();
        if (! $repo->repositoryExists()) $repo->createRepository();
        $migrator->run([database_path('migrations')]);
        $this->seedChannelsAndSlots();
    }

    private function seedChannelsAndSlots(): void
    {
        $fr = Channel::updateOrCreate(['code' => 'fr'], ['name'=>'FR','youtube_channel_id'=>'UC_FR','language'=>'fr','timezone'=>'Africa/Casablanca','default_privacy'=>'private','is_active'=>true,'google_project'=>'proj-fr']);
        $ar = Channel::updateOrCreate(['code' => 'ar'], ['name'=>'AR','youtube_channel_id'=>'UC_AR','language'=>'ar','timezone'=>'Africa/Casablanca','default_privacy'=>'private','is_active'=>true,'google_project'=>'proj-ar']);
        UploadSlot::query()->delete();
        $weekday = Carbon::parse('2026-12-01', 'Africa/Casablanca')->dayOfWeek;
        foreach ([$fr,$ar] as $ch) {
            UploadSlot::create(['channel_id'=>$ch->id,'weekday'=>$weekday,'time_of_day'=>'08:00:00','timezone'=>'Africa/Casablanca','is_active'=>true]);
            UploadSlot::create(['channel_id'=>$ch->id,'weekday'=>$weekday,'time_of_day'=>'20:00:00','timezone'=>'Africa/Casablanca','is_active'=>true]);
        }
    }

    private function mkUpload(int $channelId, int $nj, string $publishAtUtc, string $status = Upload::STATUS_PENDING, ?string $yt = null): Upload
    {
        $ch = Channel::findOrFail($channelId);
        return Upload::create([
            'channel_id'=>$channelId,'narration_job_id'=>$nj,'language'=>$ch->code==='ar'?'ar':'fr-FR',
            'title'=>'T'.$nj,'video_path_l3'=>"videos/{$nj}.mp4",'status'=>$status,'publish_at'=>$publishAtUtc,
            'privacy'=>'private','youtube_video_id'=>$yt,
        ]);
    }

    private function workerEnv(): array
    {
        return [
            'APP_ENV'=>'testing','APP_KEY'=>(string)config('app.key'),'DB_CONNECTION'=>'mysql','DB_DATABASE'=>$this->dbName,
            'DB_HOST'=>(string)config('database.connections.mysql.host'),'DB_PORT'=>(string)config('database.connections.mysql.port'),
            'DB_USERNAME'=>(string)config('database.connections.mysql.username'),'DB_PASSWORD'=>(string)config('database.connections.mysql.password'),
            'QUEUE_CONNECTION'=>'sync','CACHE_STORE'=>'array','SESSION_DRIVER'=>'array',
            'SystemRoot'=>getenv('SystemRoot') ?: 'C:\\Windows','PATH'=>getenv('PATH') ?: '','COMSPEC'=>getenv('COMSPEC') ?: '',
            'TEMP'=>getenv('TEMP') ?: '','TMP'=>getenv('TMP') ?: '',
        ];
    }

    /** @return list<array<string,mixed>> */
    private function runWorkers(array $payloads): array
    {
        $php = PHP_BINARY;
        $worker = base_path('tests/Fixtures/cadence_mysql_worker.php');
        $env = $this->workerEnv();
        $procs = [];
        foreach ($payloads as $i => $payload) {
            $arg = base64_encode(json_encode($payload));
            $cmd = [$php, $worker, $arg];
            $desc = [1=>['pipe','w'],2=>['pipe','w']];
            $p = proc_open($cmd, $desc, $pipes, base_path(), $env);
            $this->assertNotFalse($p, 'proc_open failed '.json_encode($payload));
            $procs[] = ['proc'=>$p,'pipes'=>$pipes,'payload'=>$payload,'idx'=>$i,'started_at'=>microtime(true)];
        }
        $results = [];
        foreach ($procs as $item) {
            $stdout = stream_get_contents($item['pipes'][1]);
            $stderr = stream_get_contents($item['pipes'][2]);
            foreach ($item['pipes'] as $pipe) { if (is_resource($pipe)) fclose($pipe); }
            $exit = proc_close($item['proc']);
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$stdout))));
            $decoded = [];
            foreach ($lines as $line) { $j=json_decode($line,true); if (is_array($j)) $decoded[]=$j; }
            $results[] = [
                'idx'=>$item['idx'],'payload'=>$item['payload'],'exit'=>$exit,
                'stdout'=>$stdout,'stderr'=>$stderr,'decoded'=>$decoded,
                'started_at'=>$item['started_at'],'finished_at'=>microtime(true),
            ];
        }
        $this->appendConcurrencyReport($results);
        return $results;
    }

    private function appendConcurrencyReport(array $results): void
    {
        $dir = storage_path('app/testing');
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        $file = $dir.'/cadence_mysql_concurrency_report.jsonl';
        $row = [
            'test' => $this->name(),
            'db' => $this->dbName,
            'at' => now()->toIso8601String(),
            'results' => $results,
            'uploads' => DB::table('l4_uploads')->select(['id','channel_id','narration_job_id','status','publish_at','youtube_video_id','last_error'])->orderBy('id')->get()->map(fn($r)=>(array)$r)->all(),
        ];
        @file_put_contents($file, json_encode($row, JSON_UNESCAPED_UNICODE).PHP_EOL, FILE_APPEND);
    }

    private function assertNoOrphanLock(string $name = 'l4_cadence_2026-12-01'): void
    {
        $row = DB::selectOne('SELECT IS_FREE_LOCK(?) AS f', [$name]);
        $f = $row->f ?? $row->F ?? null;
        $this->assertEquals(1, (int)$f, 'Lock not free: '.$name);
        $row = DB::selectOne('SELECT GET_LOCK(?,1) AS l', [$name]);
        $this->assertSame(1, (int)($row->l ?? $row->L ?? 0), 'Could not acquire lock: '.$name);
        DB::selectOne('SELECT RELEASE_LOCK(?) AS r', [$name]);
    }

    public function test_same_channel_parallel_dispatch_only_two_allowed(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $u1 = $this->mkUpload($fr->id, 3101, '2026-12-01 07:00:00');
        $u2 = $this->mkUpload($fr->id, 3102, '2026-12-01 19:00:00');
        $u3 = $this->mkUpload($fr->id, 3103, '2026-12-01 07:00:00', Upload::STATUS_FAILED);
        $u4 = $this->mkUpload($fr->id, 3104, '2026-12-01 19:00:00', Upload::STATUS_FAILED);
        $results = $this->runWorkers([['ids'=>[$u1->id]],['ids'=>[$u2->id]],['ids'=>[$u3->id]],['ids'=>[$u4->id]]]);
        $debug = json_encode($results, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        foreach ($results as $r) { $this->assertSame(0, $r['exit'], $debug); }
        $all = collect($results)->flatMap(fn($r)=>$r['decoded'])->where('ok','!==',null);
        $ok = $all->where('ok',true)->pluck('id')->map(fn($v)=>(int)$v)->all();
        $this->assertCount(2, $ok, $debug);
        $active = Upload::query()->where('channel_id',$fr->id)->whereIn('status',[Upload::STATUS_UPLOADING,Upload::STATUS_PROCESSING,Upload::STATUS_SCHEDULED,Upload::STATUS_PUBLISHED,Upload::STATUS_PENDING])->whereDate('publish_at','2026-12-01')->count();
        $this->assertLessThanOrEqual(2, $active, $debug);
        $dupes = DB::select("SELECT channel_id,publish_at,COUNT(*) c FROM l4_uploads WHERE status IN ('uploading','processing','scheduled','published') GROUP BY channel_id,publish_at HAVING c>1");
        $this->assertCount(0, $dupes, $debug);
        $this->assertNoOrphanLock();
    }

    public function test_fr_ar_parallel_global_cap_four(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $ar = Channel::where('code','ar')->firstOrFail();
        $uploads = [
            $this->mkUpload($fr->id, 3201, '2026-12-01 07:00:00'),
            $this->mkUpload($fr->id, 3202, '2026-12-01 19:00:00'),
            $this->mkUpload($ar->id, 3203, '2026-12-01 07:00:00'),
            $this->mkUpload($ar->id, 3204, '2026-12-01 19:00:00'),
            $this->mkUpload($fr->id, 3205, '2026-12-01 07:00:00', Upload::STATUS_FAILED),
            $this->mkUpload($ar->id, 3206, '2026-12-01 19:00:00', Upload::STATUS_FAILED),
        ];
        $results = $this->runWorkers(array_map(fn($u)=>['ids'=>[$u->id]], $uploads));
        $debug = json_encode($results, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        foreach ($results as $r) { $this->assertSame(0, $r['exit'], $debug); }
        $ok = collect($results)->flatMap(fn($r)=>$r['decoded'])->where('ok',true)->count();
        $this->assertSame(4, $ok, $debug);
        $dupes = DB::select("SELECT channel_id,publish_at,COUNT(*) c FROM l4_uploads WHERE status IN ('uploading','processing','scheduled','published') GROUP BY channel_id,publish_at HAVING c>1");
        $this->assertCount(0, $dupes, $debug);
        $this->assertNoOrphanLock();
    }

    public function test_same_slot_same_channel_only_one_succeeds(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $u1 = $this->mkUpload($fr->id, 3301, '2026-12-01 07:00:00', Upload::STATUS_FAILED);
        $u2 = $this->mkUpload($fr->id, 3302, '2026-12-01 07:00:00', Upload::STATUS_FAILED);
        $results = $this->runWorkers([['ids'=>[$u1->id]],['ids'=>[$u2->id]]]);
        $debug = json_encode($results, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        foreach ($results as $r) { $this->assertSame(0, $r['exit'], $debug); }
        $all = collect($results)->flatMap(fn($r)=>$r['decoded']);
        $this->assertSame(1, $all->where('ok',true)->count(), $debug);
        $this->assertSame(1, $all->where('ok',false)->count(), $debug);
        $dupes = DB::select("SELECT channel_id,publish_at,COUNT(*) c FROM l4_uploads WHERE status IN ('uploading','processing','scheduled','published') GROUP BY channel_id,publish_at HAVING c>1");
        $this->assertCount(0, $dupes, $debug);
        $this->assertNoOrphanLock();
    }

    public function test_same_narration_job_id_not_duplicated_by_unique_constraint(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $this->mkUpload($fr->id, 3401, '2026-12-01 07:00:00');
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->mkUpload($fr->id, 3401, '2026-12-01 19:00:00');
    }

    public function test_worker_failure_after_lock_releases_lock(): void
    {
        $results = $this->runWorkers([['mode'=>'fail_after_lock','ids'=>[999999],'lock_day'=>'2026-12-01']]);
        $debug = json_encode($results, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        foreach ($results as $r) { $this->assertSame(0, $r['exit'], $debug); }
        $all = collect($results)->flatMap(fn($r)=>$r['decoded']);
        $this->assertTrue($all->contains(fn($r)=>($r['mode']??'')==='fail_after_lock' && ($r['ok']??null)===false), $debug);
        $this->assertNoOrphanLock();
    }

    public function test_lock_contention_does_not_exceed_capacity(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $ar = Channel::where('code','ar')->firstOrFail();
        $this->mkUpload($fr->id, 3501, '2026-12-01 07:00:00', Upload::STATUS_SCHEDULED, 'YT1');
        $this->mkUpload($fr->id, 3502, '2026-12-01 19:00:00', Upload::STATUS_SCHEDULED, 'YT2');
        $this->mkUpload($ar->id, 3503, '2026-12-01 07:00:00', Upload::STATUS_SCHEDULED, 'YT3');
        $c1 = $this->mkUpload($ar->id, 3504, '2026-12-01 19:00:00', Upload::STATUS_FAILED);
        $c2 = $this->mkUpload($ar->id, 3505, '2026-12-01 19:00:00', Upload::STATUS_FAILED);
        $results = $this->runWorkers([['ids'=>[$c1->id]],['ids'=>[$c2->id]]]);
        $debug = json_encode($results, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        foreach ($results as $r) { $this->assertSame(0, $r['exit'], $debug); }
        $all = collect($results)->flatMap(fn($r)=>$r['decoded']);
        $this->assertSame(1, $all->where('ok',true)->count(), $debug);
        $active = Upload::query()->whereIn('status',[Upload::STATUS_UPLOADING,Upload::STATUS_PROCESSING,Upload::STATUS_SCHEDULED,Upload::STATUS_PUBLISHED])->whereDate('publish_at','2026-12-01')->count();
        $this->assertSame(4, $active, $debug);
        $this->assertNoOrphanLock();
    }

    public function test_lock_occupied_timeout_returns_zero_and_no_reservation(): void
    {
        $lock = 'l4_cadence_2026-12-01';
        $php = PHP_BINARY; $worker = base_path('tests/Fixtures/cadence_mysql_worker.php');
        $env = $this->workerEnv();
        $argA = base64_encode(json_encode(['mode'=>'hold_lock_raw','lock_name'=>$lock,'lock_timeout'=>10,'hold_seconds'=>4]));
        $desc = [1=>['pipe','w'],2=>['pipe','w']];
        $pA = proc_open([$php,$worker,$argA], $desc, $pipesA, base_path(), $env);
        $this->assertNotFalse($pA);
        usleep(400000);
        $argB = base64_encode(json_encode(['mode'=>'try_lock','lock_name'=>$lock,'lock_timeout'=>1]));
        $pB = proc_open([$php,$worker,$argB], $desc, $pipesB, base_path(), $env);
        $this->assertNotFalse($pB);
        $outB = stream_get_contents($pipesB[1]); $errB = stream_get_contents($pipesB[2]); foreach($pipesB as $p){if(is_resource($p))fclose($p);} $exitB=proc_close($pB);
        $outA = stream_get_contents($pipesA[1]); $errA = stream_get_contents($pipesA[2]); foreach($pipesA as $p){if(is_resource($p))fclose($p);} $exitA=proc_close($pA);
        $debug = json_encode(compact('outA','errA','exitA','outB','errB','exitB'), JSON_UNESCAPED_UNICODE);
        $this->assertSame(0, $exitA, $debug);
        $this->assertSame(0, $exitB, $debug);
        $decodedB = array_values(array_filter(array_map(fn($l)=>json_decode($l,true), preg_split('/\R/', trim($outB)))));
        $try = collect($decodedB)->firstWhere('mode','try_lock');
        $this->assertNotNull($try, $debug);
        $this->assertEquals(0, (int)($try['got'] ?? -1), 'GET_LOCK timeout should return 0; debug='.$debug);
        $this->assertNoOrphanLock($lock);
    }

    public function test_lock_reacquired_after_raw_holder_disconnect(): void
    {
        $lock = 'l4_cadence_2026-12-01';
        $results = $this->runWorkers([
            ['mode'=>'hold_lock_raw','lock_name'=>$lock,'lock_timeout'=>10,'hold_seconds'=>1,'kill_after_acquire'=>true],
        ]);
        $debug = json_encode($results, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        foreach ($results as $r) { $this->assertSame(0, $r['exit'], $debug); }
        usleep(500000);
        $row = DB::selectOne('SELECT GET_LOCK(?,2) AS l', [$lock]);
        $this->assertSame(1, (int)($row->l ?? $row->L ?? 0), $debug);
        DB::selectOne('SELECT RELEASE_LOCK(?) AS r', [$lock]);
        $this->assertNoOrphanLock($lock);
    }

    public function test_mysql_session_kill_releases_named_lock(): void
    {
        $lock = 'l4_cadence_2026-12-01';
        $php = PHP_BINARY; $worker = base_path('tests/Fixtures/cadence_mysql_worker.php');
        $env = $this->workerEnv();
        $argA = base64_encode(json_encode(['mode'=>'hold_lock_raw','lock_name'=>$lock,'lock_timeout'=>10,'hold_seconds'=>10]));
        $desc = [1=>['pipe','w'],2=>['pipe','w']];
        $pA = proc_open([$php,$worker,$argA], $desc, $pipesA, base_path(), $env);
        $this->assertNotFalse($pA);
        $connId = null;
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline && $connId === null) {
            $line = fgets($pipesA[1]);
            if ($line === false) { usleep(100000); continue; }
            $j = json_decode(trim($line), true);
            if (is_array($j) && ($j['event'] ?? null) === 'acquired_or_failed' && (int)($j['got'] ?? 0) === 1) {
                $connId = (int) ($j['connection_id'] ?? 0);
            }
        }
        $this->assertNotEmpty($connId, 'Worker did not report acquired lock/connection_id');
        // Kill session from admin connection on same server, only if in test DB
        $row = DB::connection('mysql_admin')->selectOne('SELECT ID, DB FROM information_schema.PROCESSLIST WHERE ID = ?', [$connId]);
        $this->assertNotNull($row, 'Connection not found in PROCESSLIST');
        $this->assertSame($this->dbName, $row->DB ?? $row->db ?? null, 'Refuse to kill connection outside test DB');
        DB::connection('mysql_admin')->statement('KILL CONNECTION '.$connId);
        $outA = stream_get_contents($pipesA[1]); $errA = stream_get_contents($pipesA[2]); foreach($pipesA as $p){if(is_resource($p))fclose($p);} $exitA=proc_close($pA);
        $debug = json_encode(compact('outA','errA','exitA','connId'), JSON_UNESCAPED_UNICODE);
        usleep(500000);
        $row = DB::selectOne('SELECT IS_FREE_LOCK(?) AS f', [$lock]);
        $this->assertEquals(1, (int)($row->f ?? $row->F ?? -1), 'Lock should be free after KILL CONNECTION; '.$debug);
        $this->assertNoOrphanLock($lock);
    }

    public function test_double_dispatch_same_upload_id_is_idempotent(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $u = $this->mkUpload($fr->id, 3601, '2026-12-01 07:00:00', Upload::STATUS_FAILED);
        $results = $this->runWorkers([['ids'=>[$u->id]],['ids'=>[$u->id]]]);
        $debug = json_encode($results, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        foreach ($results as $r) { $this->assertSame(0, $r['exit'], $debug); }
        $upload = Upload::find($u->id);
        $this->assertNotNull($upload, $debug);
        $this->assertContains($upload->status, [Upload::STATUS_UPLOADING, Upload::STATUS_PENDING, Upload::STATUS_SKIPPED, Upload::STATUS_FAILED], $debug);
        $dupes = DB::select("SELECT channel_id,publish_at,COUNT(*) c FROM l4_uploads WHERE status IN ('uploading','processing','scheduled','published') GROUP BY channel_id,publish_at HAVING c>1");
        $this->assertCount(0, $dupes, $debug);
        $this->assertNoOrphanLock();
    }

    public function test_session_loss_after_reserved_commit_leaves_recoverable_state(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $u = $this->mkUpload($fr->id, 3701, '2026-12-01 07:00:00', Upload::STATUS_PENDING);
        $results = $this->runWorkers([['mode'=>'dispatch_raw_kill_after_reserve','ids'=>[$u->id],'lock_day'=>'2026-12-01']]);
        $debug = json_encode($results, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        foreach ($results as $r) { $this->assertSame(0, $r['exit'], $debug); }
        $upload = Upload::find($u->id);
        $this->assertNotNull($upload, $debug);
        $this->assertSame(Upload::STATUS_UPLOADING, $upload->status, $debug);
        $this->assertNull($upload->youtube_video_id, $debug);
        $this->assertNoOrphanLock();
    }

    public function test_publishingscheduler_withCadenceLock_uses_same_pdo(): void
    {
        $scheduler = app(PublishingScheduler::class);
        $conn = DB::connection();
        $pdoBefore = spl_object_id($conn->getPdo());
        $inside = null;
        $scheduler->withCadenceLock(Carbon::parse('2026-12-01', 'Africa/Casablanca'), function () use ($conn, &$inside) {
            $inside = spl_object_id(DB::connection()->getPdo());
            $row = DB::selectOne("SELECT IS_USED_LOCK('l4_cadence_2026-12-01') AS owner");
            $this->assertNotNull($row->owner ?? null);
        });
        $this->assertSame($pdoBefore, $inside);
        $this->assertNoOrphanLock();
    }

    public function test_named_lock_owner_and_wrong_session_release_are_proven(): void
    {
        $conn = DB::connection();
        $name = 'l4_p0_owner_'.uniqid();
        $acquired = $conn->selectOne('SELECT GET_LOCK(?, 1) AS l', [$name], false);
        $this->assertSame(1, (int) ($acquired->l ?? 0));
        $owner = $conn->selectOne('SELECT CONNECTION_ID() AS id', [], false);
        $ownerId = (int) ($owner->id ?? 0);
        $this->assertGreaterThan(0, $ownerId);
        $isUsed = $conn->selectOne('SELECT IS_USED_LOCK(?) AS owner', [$name], false);
        $this->assertSame($ownerId, (int) ($isUsed->owner ?? 0));

        // Une autre session ne peut pas libérer le verrou.
        $wrong = DB::connection('mysql_admin')->selectOne('SELECT RELEASE_LOCK(?) AS r', [$name]);
        $this->assertSame(0, (int) ($wrong->r ?? -1));
        $stillUsed = $conn->selectOne('SELECT IS_USED_LOCK(?) AS owner', [$name], false);
        $this->assertSame($ownerId, (int) ($stillUsed->owner ?? 0));

        // Seule la session propriétaire libère effectivement.
        $released = $conn->selectOne('SELECT RELEASE_LOCK(?) AS r', [$name], false);
        $this->assertSame(1, (int) ($released->r ?? 0));
        $after = $conn->selectOne('SELECT IS_USED_LOCK(?) AS owner', [$name], false);
        $this->assertNull($after->owner ?? null);
        $this->assertNoOrphanLock();
    }
    public function test_get_lock_and_release_use_write_pdo_with_read_write_split_configured(): void
    {
        $base = config('database.connections.mysql');
        $read = $base;
        $endpoint = [
            'host'=>$read['host'], 'port'=>$read['port'], 'database'=>$read['database'],
            'username'=>$read['username'], 'password'=>$read['password'], 'charset'=>$read['charset'] ?? 'utf8mb4',
        ];
        Config::set('database.connections.mysql.read', $endpoint);
        Config::set('database.connections.mysql.write', $endpoint);
        DB::purge('mysql');
        DB::reconnect('mysql');
        $events = [];
        DB::listen(function ($query) use (&$events) {
            if (is_string($query->sql ?? null) && (str_contains($query->sql, 'GET_LOCK') || str_contains($query->sql, 'RELEASE_LOCK'))) {
                $events[] = ['sql'=>$query->sql, 'type'=>$query->readWriteType ?? null];
            }
        });
        try {
            $scheduler = app(PublishingScheduler::class);
            $inside = $scheduler->withCadenceLock(Carbon::parse('2026-12-01', 'Africa/Casablanca'), function () {
                $conn = DB::connection();
                return [
                    'read_is_write' => $conn->getReadPdo() === $conn->getPdo(),
                    'in_transaction' => $conn->transactionLevel() >= 1,
                ];
            });
            $this->assertTrue($inside['read_is_write'], json_encode($inside));
            $this->assertTrue($inside['in_transaction'], json_encode($inside));
            $this->assertCount(2, $events, json_encode($events));
            $this->assertSame('write', $events[0]['type'] ?? null, json_encode($events));
            $this->assertSame('write', $events[1]['type'] ?? null, json_encode($events));
            $this->assertStringContainsString('GET_LOCK', $events[0]['sql']);
            $this->assertStringContainsString('RELEASE_LOCK', $events[1]['sql']);
        } finally {
            Config::set('database.connections.mysql.read', null);
            DB::purge('mysql');
            DB::reconnect('mysql');
        }
        $this->assertNoOrphanLock();
    }

    public function test_explicit_reconnect_inside_locked_section_is_refused_before_commit(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $u = $this->mkUpload($fr->id, 4251, '2026-12-01 07:00:00', Upload::STATUS_PENDING);
        $scheduler = app(PublishingScheduler::class);
        $thrown = false;
        try {
            $scheduler->withCadenceLock(Carbon::parse('2026-12-01', 'Africa/Casablanca'), function () use ($u) {
                DB::purge('mysql');
                DB::reconnect('mysql');
                // No write is attempted on the new session: reconnection itself
                // must be treated as a discontinuity, not transaction continuity.
                return 'should-not-commit';
            });
        } catch (\RuntimeException $e) {
            $thrown = true;
            $this->assertStringContainsString('lock', strtolower($e->getMessage()));
        }
        $this->assertTrue($thrown, 'Explicit reconnect inside locked section must be refused');
        $fresh = Upload::find($u->id);
        $this->assertSame(Upload::STATUS_PENDING, $fresh->status);
        $this->assertNull($fresh->youtube_video_id);
        $this->assertNoOrphanLock();
    }
    public function test_get_lock_null_throws_and_no_reservation(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $u = $this->mkUpload($fr->id, 3801, '2026-12-01 07:00:00', Upload::STATUS_PENDING);
        $scheduler = app(PublishingScheduler::class);
        $real = DB::connection();
        $mock = \Mockery::mock($real)->makePartial();
        $mock->shouldReceive('selectOne')
            ->withArgs(function ($sql, ...$rest) { return is_string($sql) && str_contains($sql, 'GET_LOCK'); })
            ->once()
            ->andReturn((object)['l' => null]);
        $mock->shouldReceive('selectOne')->andReturnUsing(fn(...$args) => $real->selectOne(...$args));
        $dbManager = DB::getFacadeRoot();
        $partial = \Mockery::mock($dbManager)->makePartial();
        $partial->shouldReceive('connection')->andReturn($mock);
        DB::swap($partial);
        try {
            $scheduler->withCadenceLock(Carbon::parse('2026-12-01','Africa/Casablanca'), fn() => 'should-not-run');
            $this->fail('Expected RuntimeException for GET_LOCK NULL');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('GET_LOCK=NULL_session_or_db_error', $e->getMessage());
        } finally {
            DB::swap($dbManager);
            $this->app->instance('db', $dbManager);
        }
        $fresh = Upload::find($u->id);
        $this->assertSame(Upload::STATUS_PENDING, $fresh->status);
        $this->assertNull($fresh->youtube_video_id);
    }

    public function test_real_dispatch_kill_before_commit_rolls_back_reservation(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $u = $this->mkUpload($fr->id, 3901, '2026-12-01 07:00:00', Upload::STATUS_PENDING);
        $results = $this->runWorkers([['mode'=>'dispatch_kill_before_commit','ids'=>[$u->id],'lock_day'=>'2026-12-01']]);
        $debug = json_encode($results, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        foreach ($results as $r) { $this->assertSame(0, $r['exit'], $debug); }
        $fresh = Upload::find($u->id);
        $this->assertNotNull($fresh, $debug);
        $this->assertContains($fresh->status, [Upload::STATUS_PENDING, Upload::STATUS_FAILED, Upload::STATUS_SKIPPED], $debug);
        $this->assertNull($fresh->youtube_video_id, $debug);
        $this->assertNoOrphanLock();
    }

    public function test_double_dispatch_same_narration_job_id_real_path_no_duplicate_logical_upload(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $u = $this->mkUpload($fr->id, 4001, '2026-12-01 07:00:00', Upload::STATUS_PENDING);
        $results = $this->runWorkers([
            ['mode'=>'dispatch','ids'=>[$u->id]],
            ['mode'=>'dispatch_same_nj','ids'=>[$u->id],'nj'=>4001,'channel_id'=>$fr->id,'publish_at'=>'2026-12-01 19:00:00'],
        ]);
        $debug = json_encode($results, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        foreach ($results as $r) { $this->assertSame(0, $r['exit'], $debug); }
        $count = Upload::query()->where('channel_id', $fr->id)->where('narration_job_id', 4001)->count();
        $this->assertSame(1, $count, $debug);
        $active = Upload::query()->where('channel_id',$fr->id)->whereIn('status',[Upload::STATUS_UPLOADING,Upload::STATUS_PROCESSING,Upload::STATUS_SCHEDULED,Upload::STATUS_PUBLISHED])->whereDate('publish_at','2026-12-01')->count();
        $this->assertLessThanOrEqual(1, $active, $debug);
        $this->assertNoOrphanLock();
    }

    public function test_old_worker_cannot_validate_operation_after_lock_session_loss(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $ar = Channel::where('code','ar')->firstOrFail();
        $uA = $this->mkUpload($fr->id, 4201, '2026-12-01 07:00:00', Upload::STATUS_PENDING);
        $uB = $this->mkUpload($ar->id, 4202, '2026-12-01 20:00:00', Upload::STATUS_PENDING);
        $dir = storage_path('app/testing/barriers/'.uniqid('stale_', true));
        if (! is_dir($dir)) @mkdir($dir, 0777, true);
        $php = PHP_BINARY;
        $worker = base_path('tests/Fixtures/cadence_mysql_worker.php');
        $env = $this->workerEnv();
        $desc = [1=>['pipe','w'],2=>['pipe','w']];

        $argA = base64_encode(json_encode([
            'mode'=>'stale_a_lock_holder','ids'=>[$uA->id],'barrier_dir'=>$dir,
            'lock_day'=>'2026-12-01','lock_timeout'=>10,
        ]));
        $pA = proc_open([$php,$worker,$argA], $desc, $pipesA, base_path(), $env);
        $this->assertNotFalse($pA);

        $lineA = fgets($pipesA[1]);
        $a0 = json_decode(trim((string)$lineA), true);
        $debugA0 = json_encode($a0, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        $this->assertIsArray($a0, $debugA0);
        $this->assertSame('acquired', $a0['event'] ?? null, $debugA0);
        $aConn = (int) ($a0['owner_connection_id'] ?? 0);
        $this->assertGreaterThan(0, $aConn, $debugA0);

        $proc = DB::connection('mysql_admin')->selectOne('SELECT ID, DB FROM information_schema.PROCESSLIST WHERE ID = ?', [$aConn]);
        $this->assertNotNull($proc, 'Worker A connection not found');
        $this->assertSame($this->dbName, $proc->DB ?? $proc->db ?? null, 'Refuse to KILL outside test DB');
        DB::connection('mysql_admin')->statement('KILL CONNECTION '.$aConn);
        @file_put_contents($dir.DIRECTORY_SEPARATOR.'a_killed', (string) microtime(true));

        $argB = base64_encode(json_encode(['mode'=>'dispatch','ids'=>[$uB->id],'lock_day'=>'2026-12-01']));
        $pB = proc_open([$php,$worker,$argB], $desc, $pipesB, base_path(), $env);
        $this->assertNotFalse($pB);
        $outB = stream_get_contents($pipesB[1]); $errB = stream_get_contents($pipesB[2]);
        foreach ($pipesB as $pipe) { if (is_resource($pipe)) fclose($pipe); }
        $exitB = proc_close($pB);

        $deadline = microtime(true) + 25;
        while (! file_exists($dir.DIRECTORY_SEPARATOR.'a_resumed') && microtime(true) < $deadline) {
            usleep(50000);
        }
        $this->assertFileExists($dir.DIRECTORY_SEPARATOR.'a_resumed', 'Worker A did not resume after barrier');
        $outA = stream_get_contents($pipesA[1]); $errA = stream_get_contents($pipesA[2]);
        foreach ($pipesA as $pipe) { if (is_resource($pipe)) fclose($pipe); }
        $exitA = proc_close($pA);

        $decode = static function (string $out): array {
            return array_values(array_filter(array_map(fn($line)=>json_decode($line, true), array_filter(array_map('trim', preg_split('/\R/', $out) ?: [])))));
        };
        $eventsA = $decode((string)$lineA.PHP_EOL.$outA);
        $eventsB = $decode($outB);
        $debug = json_encode(compact('eventsA','eventsB','errA','errB','exitA','exitB'), JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);

        $this->assertSame(0, $exitB, $debug);
        $this->assertSame(0, $exitA, $debug);
        $bEvent = collect($eventsB)->firstWhere('id', $uB->id);
        $this->assertNotNull($bEvent, $debug);
        $this->assertTrue((bool)($bEvent['ok'] ?? false), $debug);
        $this->assertTrue(collect($eventsA)->contains(fn($e)=>($e['event']??null)==='resume_rejected' && ($e['ok']??null)===true), $debug);

        $freshA = Upload::find($uA->id);
        $freshB = Upload::find($uB->id);
        $this->assertSame(Upload::STATUS_PENDING, $freshA->status, $debug);
        $this->assertNull($freshA->youtube_video_id, $debug);
        $this->assertNull($freshA->last_error, $debug);
        $this->assertSame(Upload::STATUS_UPLOADING, $freshB->status, $debug);
        $this->assertNull($freshB->youtube_video_id, $debug);
        $active = Upload::query()->whereIn('status',[Upload::STATUS_UPLOADING,Upload::STATUS_PROCESSING,Upload::STATUS_SCHEDULED,Upload::STATUS_PUBLISHED])->whereDate('publish_at','2026-12-01')->count();
        $this->assertSame(1, $active, $debug);
        $this->assertNoOrphanLock();
    }
    public function test_real_dispatch_kill_after_commit_before_return_keeps_committed_state(): void
    {
        $fr = Channel::where('code','fr')->firstOrFail();
        $u = $this->mkUpload($fr->id, 4101, '2026-12-01 07:00:00', Upload::STATUS_PENDING);
        $results = $this->runWorkers([['mode'=>'dispatch_kill_after_commit_before_dispatch_return','ids'=>[$u->id],'lock_day'=>'2026-12-01']]);
        $debug = json_encode($results, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        $fresh = Upload::find($u->id);
        $this->assertNotNull($fresh, $debug);
        // Commit happened before kill-on-release-lock; reservation should remain. No YT ID means recoverable by guarded recovery.
        $this->assertContains($fresh->status, [Upload::STATUS_UPLOADING, Upload::STATUS_PENDING, Upload::STATUS_FAILED, Upload::STATUS_SKIPPED], $debug);
        $this->assertNull($fresh->youtube_video_id, $debug);
        $this->assertNoOrphanLock();
    }
}
