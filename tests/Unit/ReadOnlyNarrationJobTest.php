<?php

namespace Tests\Unit;

use App\Exceptions\L4ReadOnlyException;
use App\Models\NarrationJob;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesL3Tables;
use Tests\TestCase;

/**
 * Acceptation n°3 (garde statique) : le modèle NarrationJob (table L3)
 * est STRICTEMENT en lecture seule — toute écriture lève une exception.
 */
final class ReadOnlyNarrationJobTest extends TestCase
{
    use CreatesL3Tables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createL3Tables();
        DB::table('narration_jobs')->insert(['id' => 1, 'youtube_title' => 'test']);
    }

    public function test_les_lectures_fonctionnent(): void
    {
        $this->assertSame(1, NarrationJob::count());
        $this->assertSame('test', NarrationJob::find(1)->youtube_title);
        $this->assertNotNull(NarrationJob::where('id', 1)->first());
    }

    public function test_save_est_interdit(): void
    {
        $this->expectException(L4ReadOnlyException::class);
        $job = NarrationJob::find(1);
        $job->youtube_title = 'modifié';
        $job->save();
    }

    public function test_create_est_interdit(): void
    {
        $this->expectException(L4ReadOnlyException::class);
        NarrationJob::create(['youtube_title' => 'nouveau']);
    }

    public function test_update_est_interdit(): void
    {
        $this->expectException(L4ReadOnlyException::class);
        NarrationJob::find(1)->update(['youtube_title' => 'x']);
    }

    public function test_delete_est_interdit(): void
    {
        $this->expectException(L4ReadOnlyException::class);
        NarrationJob::find(1)->delete();
    }

    public function test_query_update_est_interdit(): void
    {
        $this->expectException(L4ReadOnlyException::class);
        NarrationJob::query()->where('id', 1)->update(['youtube_title' => 'x']);
    }

    public function test_query_delete_est_interdit(): void
    {
        $this->expectException(L4ReadOnlyException::class);
        NarrationJob::query()->delete();
    }

    public function test_truncate_est_interdit(): void
    {
        $this->expectException(L4ReadOnlyException::class);
        NarrationJob::query()->truncate();
    }

    public function test_update_or_create_est_interdit(): void
    {
        $blocked = false;

        try {
            NarrationJob::query()->updateOrCreate(['id' => 1], ['youtube_title' => 'x']);
        } catch (\Throwable) {
            $blocked = true; // L4ReadOnlyException (save) ou MassAssignment avant toute écriture
        }

        $this->assertTrue($blocked, 'aucune voie d\'écriture ne doit aboutir');
        $this->assertSame('test', DB::table('narration_jobs')->find(1)->youtube_title);
    }

    public function test_first_or_create_est_interdit(): void
    {
        $blocked = false;

        try {
            NarrationJob::query()->firstOrCreate(['id' => 999]);
        } catch (\Throwable) {
            $blocked = true;
        }

        $this->assertTrue($blocked);
        $this->assertSame(1, NarrationJob::count(), 'aucune ligne créée dans la table L3');
    }

    public function test_la_table_reste_intacte_apres_toutes_les_tentatives(): void
    {
        try {
            NarrationJob::create([]);
        } catch (L4ReadOnlyException) {
        }
        try {
            NarrationJob::query()->update(['title' => 'hack']);
        } catch (L4ReadOnlyException) {
        }
        try {
            NarrationJob::query()->delete();
        } catch (L4ReadOnlyException) {
        }

        $this->assertSame(1, NarrationJob::count());
        $this->assertSame('test', DB::table('narration_jobs')->find(1)->youtube_title);
    }
}
