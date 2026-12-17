<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\UploadSlot;
use App\Services\L4\PublishingScheduler;
use App\Services\L4\UploadSlotSynchronizer;
use Tests\TestCase;

/**
 * Garde-fou de la nouvelle cadence 10:00 / 22:00 : la table des créneaux doit
 * se reconstruire toute seule (elle a déjà été vidée par une restauration de
 * la base partagée) et les anciennes heures ne doivent plus être actives.
 */
final class UploadSlotSynchronizerTest extends TestCase
{
    public function test_official_slots_are_configured_at_10_and_22(): void
    {
        $this->assertSame(['10:00', '22:00'], config('youtube.scheduling.slots'));
        $this->assertSame(['10:00', '22:00'], PublishingScheduler::officialSlots());
        $this->assertSame(['10:00', '22:00'], app(UploadSlotSynchronizer::class)->officialSlots());
    }

    public function test_sync_recreates_slots_and_deactivates_old_hours(): void
    {
        $channel = Channel::query()->where('code', 'fr')->firstOrFail();

        UploadSlot::query()->delete();

        // Ancienne cadence encore en base : elle doit être désactivée.
        UploadSlot::create([
            'channel_id' => $channel->id,
            'weekday' => 1,
            'time_of_day' => '08:00:00',
            'timezone' => 'Africa/Casablanca',
            'is_active' => true,
        ]);

        $stats = app(UploadSlotSynchronizer::class)->syncAll();

        $this->assertSame(2, $stats['channels']);
        $this->assertSame(['10:00', '22:00'], $stats['slots']);
        $this->assertSame(28, $stats['active'], '2 chaînes x 7 jours x 2 créneaux');

        $this->assertDatabaseHas('l4_upload_slots', [
            'channel_id' => $channel->id,
            'weekday' => 1,
            'time_of_day' => '10:00:00',
            'is_active' => 1,
        ]);
        $this->assertDatabaseHas('l4_upload_slots', [
            'channel_id' => $channel->id,
            'weekday' => 1,
            'time_of_day' => '22:00:00',
            'is_active' => 1,
        ]);
        $this->assertDatabaseHas('l4_upload_slots', [
            'channel_id' => $channel->id,
            'weekday' => 1,
            'time_of_day' => '08:00:00',
            'is_active' => 0,
        ]);

        $this->assertSame(28, UploadSlot::query()->where('is_active', true)->count());

        // Idempotent : un second passage ne crée rien de neuf.
        $again = app(UploadSlotSynchronizer::class)->syncAll();
        $this->assertSame(0, $again['created']);
        $this->assertSame(28, UploadSlot::query()->where('is_active', true)->count());
    }
}
