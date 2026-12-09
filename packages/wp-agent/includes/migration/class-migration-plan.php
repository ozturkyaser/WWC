<?php

declare(strict_types=1);

/**
 * Transferplan: Stückgröße, Weg, Dateidifferenz, Paketteile.
 * Keine Grenze ist fest im Ablauf verdrahtet; die Zahlen kommen aus dem Profil.
 */
final class WWC_Migration_Plan
{
    public const CHUNK_MIN = 2097152;

    public const CHUNK_MAX = 52428800;

    public static function chunkBytes(float $bytesPerSecond, float $timeoutSeconds): int
    {
        if ($bytesPerSecond <= 0 || $timeoutSeconds <= 0) {
            return self::CHUNK_MIN;
        }
        $size = (int) floor($bytesPerSecond * ($timeoutSeconds / 2));

        return max(self::CHUNK_MIN, min(self::CHUNK_MAX, $size));
    }

    /**
     * @param  array{same_machine?:bool,shared_fs?:bool,ssh?:bool,rsync?:bool}  $caps
     */
    public static function method(array $caps): string
    {
        if (! empty($caps['same_machine']) || ! empty($caps['shared_fs'])) {
            return 'local';
        }
        if (! empty($caps['ssh']) && ! empty($caps['rsync'])) {
            return 'rsync';
        }

        return 'https';
    }

    public static function parallelConnections(string $method): int
    {
        return $method === 'https' ? 3 : 1;
    }

    /**
     * @param  list<array<string,mixed>>  $cloneFiles
     * @param  list<array<string,mixed>>  $liveFiles
     * @return array<string,mixed>
     */
    public static function diff(array $cloneFiles, array $liveFiles): array
    {
        $liveByPath = [];
        foreach ($liveFiles as $file) {
            if (! is_array($file) || ! isset($file['path'])) {
                continue;
            }
            $liveByPath[self::norm((string) $file['path'])] = $file;
        }

        $skipPrefixes = [];
        $skipped = [];
        foreach ($cloneFiles as $file) {
            if (! is_array($file) || ($file['type'] ?? '') !== 'package') {
                continue;
            }
            $path = self::norm((string) $file['path']);
            $livePkg = $liveByPath[$path] ?? null;
            $summary = (string) ($file['sha256'] ?? $file['summary'] ?? '');
            $liveSummary = is_array($livePkg) ? (string) ($livePkg['sha256'] ?? $livePkg['summary'] ?? '') : '';
            $sameVersion = is_array($livePkg) && (string) ($livePkg['version'] ?? '') !== '' && (string) ($livePkg['version'] ?? '') === (string) ($file['version'] ?? '');
            if ($sameVersion && $summary !== '' && hash_equals($summary, $liveSummary)) {
                $skipPrefixes[] = rtrim($path, '/').'/';
                $skipped[] = ['path' => $path, 'reason' => 'package'];
            }
        }

        $pull = [];
        $local = [];
        $excluded = [];
        $seen = [];
        foreach ($cloneFiles as $file) {
            if (! is_array($file) || ($file['type'] ?? 'file') === 'package') {
                continue;
            }
            $path = self::norm((string) ($file['path'] ?? ''));
            if ($path === '') {
                continue;
            }
            $seen[$path] = true;
            if (WWC_Migration_Rules::excludedRelative($path)) {
                $excluded[] = $path;
                continue;
            }
            foreach ($skipPrefixes as $prefix) {
                if (str_starts_with($path, $prefix)) {
                    $local[] = $file + ['path' => $path];
                    continue 2;
                }
            }
            $live = $liveByPath[$path] ?? null;
            if (! is_array($live)) {
                $pull[] = $file + ['path' => $path];
                continue;
            }
            $cloneSha = (string) ($file['sha256'] ?? '');
            $liveSha = (string) ($live['sha256'] ?? '');
            if ($cloneSha !== '' && $liveSha !== '') {
                if (hash_equals($cloneSha, $liveSha)) {
                    $local[] = $file + ['path' => $path];
                } else {
                    $pull[] = $file + ['path' => $path];
                }
                continue;
            }
            $sameSize = (int) ($live['size'] ?? -1) === (int) ($file['size'] ?? -2);
            if ($sameSize && ! self::carriesText($path)) {
                $local[] = $file + ['path' => $path];
                continue;
            }
            $pull[] = $file + ['path' => $path];
        }

        $liveOnly = [];
        foreach ($liveByPath as $path => $file) {
            if (($file['type'] ?? '') === 'package' || isset($seen[$path])) {
                continue;
            }
            if (! WWC_Migration_Rules::excludedRelative($path)) {
                $liveOnly[] = $path;
            }
        }

        $sum = static fn (array $rows): int => array_sum(array_map(static fn (array $row): int => (int) ($row['size'] ?? 0), $rows));

        return [
            'pull' => $pull,
            'local' => $local,
            'skipped' => $skipped,
            'excluded' => $excluded,
            'live_only' => $liveOnly,
            'pull_bytes' => $sum($pull),
            'local_bytes' => $sum($local),
            'pull_count' => count($pull),
            'local_count' => count($local),
            'skipped_count' => count($skipped),
            'excluded_count' => count($excluded),
            'live_only_count' => count($liveOnly),
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $files
     * @return list<list<array<string,mixed>>>
     */
    public static function packParts(array $files, int $chunkBytes): array
    {
        $limit = max(self::CHUNK_MIN, $chunkBytes);
        $parts = [];
        $current = [];
        $size = 0;
        foreach ($files as $file) {
            $fileSize = max(0, (int) ($file['size'] ?? 0));
            if ($current !== [] && $size + $fileSize > $limit) {
                $parts[] = $current;
                $current = [];
                $size = 0;
            }
            $current[] = $file;
            $size += $fileSize;
        }
        if ($current !== []) {
            $parts[] = $current;
        }

        return $parts;
    }

    /**
     * @param  list<array{path:string,bytes:string}>  $files
     */
    public static function encodePart(array $files): string
    {
        $blob = 'WWCMIG1'."\n".count($files)."\n";
        foreach ($files as $file) {
            $path = (string) $file['path'];
            $bytes = (string) $file['bytes'];
            if (WWC_Migration_Rules::safeRelative($path) === null) {
                throw new InvalidArgumentException('Unsicherer Pfad im Paket.');
            }
            $blob .= $path."\n".strlen($bytes)."\n".hash('sha256', $bytes)."\n".$bytes;
        }

        return $blob;
    }

    /**
     * @return list<array{path:string,bytes:string}>
     */
    public static function decodePart(string $blob): array
    {
        $header = "WWCMIG1\n";
        if (! str_starts_with($blob, $header)) {
            throw new InvalidArgumentException('Unbekanntes Paket.');
        }
        $pos = strlen($header);
        $newline = strpos($blob, "\n", $pos);
        if ($newline === false) {
            throw new InvalidArgumentException('Paket ohne Anzahl.');
        }
        $count = (int) substr($blob, $pos, $newline - $pos);
        $pos = $newline + 1;
        $files = [];
        for ($i = 0; $i < $count; $i++) {
            $pathEnd = strpos($blob, "\n", $pos);
            $lenEnd = $pathEnd === false ? false : strpos($blob, "\n", $pathEnd + 1);
            $shaEnd = $lenEnd === false ? false : strpos($blob, "\n", $lenEnd + 1);
            if ($pathEnd === false || $lenEnd === false || $shaEnd === false) {
                throw new InvalidArgumentException('Abgeschnittenes Paket.');
            }
            $path = substr($blob, $pos, $pathEnd - $pos);
            $length = (int) substr($blob, $pathEnd + 1, $lenEnd - $pathEnd - 1);
            $sha = substr($blob, $lenEnd + 1, $shaEnd - $lenEnd - 1);
            $bytes = substr($blob, $shaEnd + 1, $length);
            if (strlen($bytes) !== $length) {
                throw new InvalidArgumentException('Abgeschnittene Datei.');
            }
            if (! hash_equals($sha, hash('sha256', $bytes))) {
                throw new InvalidArgumentException('Prüfsumme stimmt nicht.');
            }
            if (WWC_Migration_Rules::safeRelative($path) === null) {
                throw new InvalidArgumentException('Unsicherer Pfad.');
            }
            $files[] = ['path' => $path, 'bytes' => $bytes];
            $pos = $shaEnd + 1 + $length;
        }

        return $files;
    }

    public static function signPart(string $migrationId, string $part, int $expires, string $secret): string
    {
        return hash_hmac('sha256', $migrationId."\n".$part."\n".$expires, $secret);
    }

    public static function partUrlValid(string $migrationId, string $part, int $expires, string $secret, string $signature, int $now): bool
    {
        if ($secret === '' || $signature === '' || $expires < $now || ($expires - $now) > 900) {
            return false;
        }
        $expected = self::signPart($migrationId, $part, $expires, $secret);

        return hash_equals($expected, $signature);
    }

    /**
     * @param  list<string>  $done
     * @param  list<array{name:string}>  $manifest
     * @return array{name:string}|null
     */
    public static function resumePart(array $done, array $manifest): ?array
    {
        foreach ($manifest as $part) {
            $name = (string) ($part['name'] ?? '');
            if ($name !== '' && ! in_array($name, $done, true)) {
                return $part;
            }
        }

        return null;
    }

    public static function norm(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return ltrim($path, '/');
    }

    /**
     * Text wird auch bei gleicher Größe geholt, weil eine Bearbeitung die Länge nicht ändern muss.
     * Bilder und Schriften mit gleicher Größe bleiben auf der Live-Site und werden nur verknüpft.
     */
    public static function carriesText(string $path): bool
    {
        $ext = strtolower(pathinfo(self::norm($path), PATHINFO_EXTENSION));

        return in_array($ext, ['php', 'css', 'js', 'json', 'html', 'htm', 'txt', 'xml', 'svg', 'po', 'pot', 'mo'], true);
    }
}
