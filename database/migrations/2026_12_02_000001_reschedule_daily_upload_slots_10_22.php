<?php

use App\Services\L4\UploadSlotSynchronizer;
use Illuminate\Database\Migrations\Migration;

/**
 * Nouvelle cadence : 10:00 et 22:00 Africa/Casablanca (au lieu de 08:00 et
 * 20:00), 2 créneaux par chaîne et par jour.
 *
 * Idempotent et non destructif : les lignes officielles sont créées/réactivées
 * et les anciennes heures sont seulement désactivées. Aucun upload n'est
 * modifié. La même synchronisation tourne à chaque `l4:sync` (3 min) et
 * `l4:select`, ce qui répare automatiquement la table si elle est vidée lors
 * d'une restauration de la base partagée.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(UploadSlotSynchronizer::class)->syncAll();
    }

    public function down(): void
    {
        // Forward-only : on ne retire pas les créneaux (des uploads peuvent
        // déjà être programmés dessus). La cadence est verrouillée en config.
    }
};
