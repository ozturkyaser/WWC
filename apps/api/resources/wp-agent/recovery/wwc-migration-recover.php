<?php

/**
 * Notfall-Rücknahme, wenn wp-admin nicht erreichbar ist.
 * Liegt außerhalb des Webroots. Aufruf: php wwc-migration-recover.php
 * Liest state.json im selben Ordner und die Zugangsdaten aus wp-config.php.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Nur über die Kommandozeile ausführen.\n");
    exit(1);
}

$stateFile = __DIR__.'/state.json';
$state = json_decode((string) @file_get_contents($stateFile), true);
if (! is_array($state)) {
    fwrite(STDERR, "state.json fehlt.\n");
    exit(1);
}

$config = (string) ($state['wp_config'] ?? '');
$contentDir = (string) ($state['content_dir'] ?? '');
$prefix = (string) ($state['prefix'] ?? 'wp_');
$tables = is_array($state['tables'] ?? null) ? $state['tables'] : [];
$folders = is_array($state['folders'] ?? null) ? $state['folders'] : ['themes', 'plugins', 'uploads'];
$source = (string) @file_get_contents($config);
if ($source === '') {
    fwrite(STDERR, "wp-config.php nicht lesbar.\n");
    exit(1);
}

$constant = static function (string $name) use ($source): string {
    $pattern = "/define\\(\\s*'".preg_quote($name, '/')."'\\s*,\\s*'((?:\\\\'|[^'])*)'\\s*\\)/";
    if (! preg_match($pattern, $source, $match)) {
        $pattern = '/define\\(\\s*"'.preg_quote($name, '/').'"\\s*,\\s*"((?:\\\\"|[^"])*)"\\s*\\)/';
        if (! preg_match($pattern, $source, $match)) {
            throw new RuntimeException($name.' fehlt in wp-config.php');
        }
    }

    return stripcslashes($match[1]);
};

try {
    $dbName = $constant('DB_NAME');
    $dbUser = $constant('DB_USER');
    $dbPassword = $constant('DB_PASSWORD');
    $dbHost = $constant('DB_HOST');
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}

$host = $dbHost;
$port = 3306;
if (str_contains($dbHost, ':')) {
    [$host, $portPart] = explode(':', $dbHost, 2);
    if (ctype_digit($portPart)) {
        $port = (int) $portPart;
    }
}

$mysqli = @new mysqli($host, $dbUser, $dbPassword, $dbName, $port);
if ($mysqli->connect_error) {
    fwrite(STDERR, "Datenbank nicht erreichbar.\n");
    exit(1);
}

$clauses = [];
foreach ($tables as $base) {
    $base = preg_replace('/[^A-Za-z0-9_]/', '', (string) $base) ?? '';
    if ($base === '') {
        continue;
    }
    $live = $prefix.$base;
    $old = $prefix.'wwcold_'.$base;
    $staged = $prefix.'wwcnew_'.$base;
    $known = $mysqli->query("SHOW TABLES LIKE '".$mysqli->real_escape_string($old)."'");
    if (! $known || $known->num_rows < 1) {
        continue;
    }
    $clauses[] = '`'.$live.'` TO `'.$staged.'`, `'.$old.'` TO `'.$live.'`';
}
if ($clauses !== []) {
    $sql = 'RENAME TABLE '.implode(', ', $clauses);
    if (! $mysqli->query($sql)) {
        fwrite(STDERR, "Tabellen konnten nicht zurückbenannt werden.\n");
        exit(1);
    }
}

foreach ($folders as $folder) {
    $folder = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $folder) ?? '';
    if ($folder === '') {
        continue;
    }
    $live = rtrim($contentDir, '/').'/'.$folder;
    $old = rtrim($contentDir, '/').'/.wwc-old/'.$folder;
    $staged = rtrim($contentDir, '/').'/.wwc-staging/'.$folder;
    if (! is_dir($old)) {
        continue;
    }
    if (is_dir($live) && ! @rename($live, $staged)) {
        fwrite(STDERR, "Ordner {$folder} ließ sich nicht beiseitelegen.\n");
        exit(1);
    }
    if (! @rename($old, $live)) {
        fwrite(STDERR, "Ordner {$folder} ließ sich nicht zurücklegen.\n");
        exit(1);
    }
}

$marker = rtrim($contentDir, '/').'/.wwc-old/SWAPPED';
if (is_file($marker)) {
    @unlink($marker);
}

fwrite(STDOUT, "Rücknahme abgeschlossen.\n");
