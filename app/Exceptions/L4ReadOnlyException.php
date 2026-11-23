<?php

namespace App\Exceptions;

/**
 * Toute tentative d'écriture sur une table L3 (ex. narration_jobs)
 * via les modèles Eloquent de L4 lève cette exception.
 *
 * L4 est LECTURE SEULE sur les tables de L3 : aucun INSERT/UPDATE/DELETE,
 * jamais. La source de vérité reste L3.
 */
class L4ReadOnlyException extends L4Exception
{
    public function __construct(string $table = 'narration_jobs')
    {
        parent::__construct(
            "Accès en écriture interdit : la table `{$table}` appartient à L3. ".
            'L4 y accède en lecture seule (source de vérité L3, aucun INSERT/UPDATE/DELETE).'
        );
    }
}
