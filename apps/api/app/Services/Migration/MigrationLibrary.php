<?php

namespace App\Services\Migration;

use RuntimeException;

final class MigrationLibrary
{
    public static function load(): void
    {
        static $loaded = false;
        if ($loaded) {
            return;
        }

        $dir = self::directory();
        foreach ([
            'class-migration-rewrite.php',
            'class-migration-rules.php',
            'class-migration-plan.php',
        ] as $file) {
            require_once $dir.'/'.$file;
        }
        $loaded = true;
    }

    public static function directory(): string
    {
        $repo = rtrim((string) config('wwc.repo_path', ''), '/');
        $candidates = array_filter([
            $repo !== '' ? $repo.'/packages/wp-agent/includes/migration' : null,
            dirname(base_path(), 2).'/packages/wp-agent/includes/migration',
        ]);
        foreach ($candidates as $path) {
            if (is_file($path.'/class-migration-rules.php')) {
                return $path;
            }
        }

        throw new RuntimeException('Migrationsbibliothek des Agenten wurde nicht gefunden.');
    }
}
