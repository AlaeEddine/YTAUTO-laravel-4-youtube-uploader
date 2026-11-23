<?php

namespace Tests\Unit;

use App\Services\L4\ChannelResolver;
use Tests\TestCase;

final class ChannelResolverTest extends TestCase
{
    private function row(?string $language, ?string $metaJson = null): object
    {
        return (object) ['language' => $language, 'meta' => $metaJson];
    }

    public function test_language_ar_ou_variant_ar_vers_chaine_ar(): void
    {
        $resolver = app(ChannelResolver::class);

        $this->assertSame('ar', $resolver->resolveCode($this->row('ar')));
        $this->assertSame('ar', $resolver->resolveCode($this->row('ar-MA')));
        $this->assertSame('ar', $resolver->resolveCode($this->row('Arabic')));
        $this->assertSame('ar', $resolver->resolveCode($this->row('fr', '{"variant":"ar"}')));
    }

    public function test_tout_le_reste_vers_chaine_fr(): void
    {
        $resolver = app(ChannelResolver::class);

        $this->assertSame('fr', $resolver->resolveCode($this->row('fr')));
        $this->assertSame('fr', $resolver->resolveCode($this->row('fr-FR')));
        $this->assertSame('fr', $resolver->resolveCode($this->row('en', '{"variant":"fr"}')));
        $this->assertSame('fr', $resolver->resolveCode($this->row('', null)));
        $this->assertSame('fr', $resolver->resolveCode($this->row(null)));
    }

    public function test_resolve_channel_trouve_la_bonne_ligne(): void
    {
        $resolver = app(ChannelResolver::class);

        $channel = $resolver->resolveChannel($this->row('ar'));

        $this->assertSame('ar', $channel->code);
        $this->assertSame(
            (string) config('youtube.channels.ar.google_project'),
            $channel->google_project,
            'chaque chaîne doit résoudre son propre projet Google'
        );
    }

    public function test_decode_meta_tolerant(): void
    {
        $resolver = app(ChannelResolver::class);

        $this->assertSame(['a' => 1], $resolver->decodeMeta('{"a":1}'));
        $this->assertSame(['a' => 1], $resolver->decodeMeta(['a' => 1]));
        $this->assertSame([], $resolver->decodeMeta('pas du json'));
        $this->assertSame([], $resolver->decodeMeta(null));
    }
}
