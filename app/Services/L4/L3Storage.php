<?php

namespace App\Services\L4;

use App\Services\L4\Support\SecretScrubber;

/**
 * Résolution des chemins de médias L3 (LECTURE SEULE).
 *
 * L3 stocke sur son disque public avec des chemins RELATIFS
 * (ex. "videos/xxx.mp4"). Chemin absolu =
 * {L3_STORAGE_PATH}/{video_path} — idem thumbnail_path, transcript_path.
 *
 * Règles absolues :
 *  - ne jamais supprimer ni déplacer un fichier L3 ;
 *  - les noms étant horodatés, les fichiers sont immuables : aucune copie
 *    n'est nécessaire, L4 lit directement.
 */
class L3Storage
{
    private string $base;

    public function __construct(?string $base = null)
    {
        $configured = $base ?? (string) config('youtube.l3_storage_path');
        $this->base = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $configured), DIRECTORY_SEPARATOR);
    }

    public function base(): string
    {
        return $this->base;
    }

    public function isConfigured(): bool
    {
        return $this->base !== '';
    }

    public function exists(): bool
    {
        return $this->isConfigured() && is_dir($this->base);
    }

    public function absolute(?string $relativePath): ?string
    {
        if (! $relativePath || trim($relativePath) === '') {
            return null;
        }

        $relative = trim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath), DIRECTORY_SEPARATOR);

        // Sécurité : rester sous la racine L3 (aucune traversée).
        if (str_contains($relative, '..')) {
            return null;
        }

        return $this->base.DIRECTORY_SEPARATOR.$relative;
    }

    public function existsFile(?string $relativePath): bool
    {
        $absolute = $this->absolute($relativePath);

        return $absolute !== null && is_file($absolute);
    }

    public function size(?string $relativePath): int
    {
        $absolute = $this->absolute($relativePath);

        return $absolute !== null && is_file($absolute) ? (int) filesize($absolute) : 0;
    }

    /**
     * Vérifie existence + taille > 0.
     *
     * @return array{ok: bool, path: ?string, size: int, error: ?string}
     */
    public function check(?string $relativePath, string $label): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'path' => null, 'size' => 0,
                'error' => 'L3_STORAGE_PATH non configuré dans le .env de L4.', ];
        }

        if (! $this->exists()) {
            return ['ok' => false, 'path' => null, 'size' => 0,
                'error' => "Le répertoire L3 est introuvable : {$this->base}", ];
        }

        if (! $relativePath || trim($relativePath) === '') {
            return ['ok' => false, 'path' => null, 'size' => 0,
                'error' => "Aucun chemin de {$label} fourni par L3.", ];
        }

        $absolute = $this->absolute($relativePath);

        if ($absolute === null || ! is_file($absolute)) {
            return ['ok' => false, 'path' => $absolute, 'size' => 0,
                'error' => "Fichier {$label} L3 introuvable : {$absolute} (chemin relatif « {$relativePath} »).", ];
        }

        $size = (int) filesize($absolute);

        if ($size <= 0) {
            return ['ok' => false, 'path' => $absolute, 'size' => 0,
                'error' => "Fichier {$label} L3 vide (0 octet) : {$absolute}.", ];
        }

        return ['ok' => true, 'path' => $absolute, 'size' => $size, 'error' => null];
    }

    /** Nettoyage pour affichage (jamais de secret dans les chemins, par principe). */
    public static function displayPath(?string $path): string
    {
        return SecretScrubber::clean((string) $path, 300);
    }
}
