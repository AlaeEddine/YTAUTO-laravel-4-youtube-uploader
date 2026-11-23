<?php

namespace App\Services\L4\Support;

use App\Models\Upload;

/**
 * Commentaire auteur publié sous chaque vidéo (non bloquant) :
 * lien de l'offre (meta.offer_url de L3) + lien de don Dream Job.
 * Le même message que le CTA don de la description, en version courte.
 */
class CommentComposer
{
    public function compose(Upload $upload): string
    {
        $donation = trim((string) config('youtube.donation.url'));
        $offer = $upload->offerUrl();

        if ($upload->languageCode() === 'ar') {
            $lines = [];

            if ($offer !== null) {
                $lines[] = "قدم مباشرة على هذه الوظيفة : {$offer}";
            }

            $lines[] = "☕ عاونونا نكملو هاد المبادرة — ساهم معانا بقهوة : {$donation}";
            $lines[] = '#وظائف #توظيف #DreamJob';

            return implode("\n\n", $lines);
        }

        $lines = [];

        if ($offer !== null) {
            $lines[] = "Postulez directement à l'offre : {$offer}";
        }

        $lines[] = "☕ Soutenez notre mission — offrez-nous un café : {$donation}";
        $lines[] = '#DreamJob #Emploi #Recrutement';

        return implode("\n\n", $lines);
    }
}
