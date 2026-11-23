<?php

namespace Tests\Unit;

use App\Models\Upload;
use App\Services\L4\SeoService;
use Tests\TestCase;

final class SeoServiceTest extends TestCase
{
    private function upload(array $attributes = []): Upload
    {
        return new Upload(array_merge([
            'description' => "Description L3.\nPostulez ici. #Emploi",
            'tags' => ['emploi', 'laravel', 'casablanca', 'dream job'],
        ], $attributes));
    }

    public function test_ajoute_3_hashtags_en_tete_sans_dupliquer(): void
    {
        $seo = app(SeoService::class);

        $result = $seo->buildDescription($this->upload());

        // #Emploi existe déjà en fin de description => non dupliqué ;
        // les 3 candidats suivants passent en tête, ligne vide ensuite.
        $this->assertStringStartsWith('#Laravel #Casablanca #Dreamjob'."\n\n", $result);
        // la description d'origine est intacte en dessous
        $this->assertStringContainsString('Postulez ici. #Emploi', $result);
        // le hashtag déjà présent n'apparaît qu'une fois
        $this->assertSame(1, substr_count($result, '#Emploi'));
    }

    public function test_aucun_hashtag_si_tous_deja_present(): void
    {
        $seo = app(SeoService::class);

        $upload = $this->upload([
            'description' => '#Emploi #Laravel #Casablanca #DreamJob déjà présents en tête',
            'tags' => ['emploi', 'laravel', 'casablanca'],
        ]);

        $this->assertSame($upload->description, $seo->buildDescription($upload));
    }

    public function test_hashtags_arabes_supportes(): void
    {
        $seo = app(SeoService::class);

        $upload = $this->upload([
            'description' => 'وصف الوظيفة بالعربية',
            'tags' => ['وظائف المغرب', 'توظيف'],
        ]);

        $result = $seo->buildDescription($upload);

        $this->assertStringStartsWith('#وظائفالمغرب #توظيف'."\n\n", $result);
    }

    public function test_normalize_tags_json_tableau_ou_chaine(): void
    {
        $seo = app(SeoService::class);

        $this->assertSame(['a', 'b'], $seo->normalizeTags('["a","b"]'));
        $this->assertSame(['a', 'b'], $seo->normalizeTags('a, b'));
        $this->assertSame(['a', 'b'], $seo->normalizeTags(['a', 'b']));
        $this->assertSame([], $seo->normalizeTags(null));
        $this->assertSame([], $seo->normalizeTags(''));
    }

    public function test_youtube_tags_plafonnes_a_480_caracteres(): void
    {
        $seo = app(SeoService::class);

        $upload = $this->upload(['tags' => [
            str_repeat('a', 200), str_repeat('b', 200), str_repeat('c', 200), 'x',
        ]]);

        $tags = $seo->youtubeTags($upload);

        $this->assertLessThanOrEqual(480, array_sum(array_map('mb_strlen', $tags)));
        $this->assertNotContains(str_repeat('c', 200), $tags, 'les tags ne dépassent pas ~500 caractères cumulés');
    }

    public function test_sanitise_titre_et_description(): void
    {
        $seo = app(SeoService::class);

        $this->assertSame(95, mb_strlen($seo->sanitizeTitle(str_repeat('é', 300))));
        $this->assertSame(4900, mb_strlen($seo->sanitizeDescription(str_repeat('x', 6000))));
    }
}
