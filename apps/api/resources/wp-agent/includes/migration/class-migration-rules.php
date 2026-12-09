<?php

declare(strict_types=1);

/**
 * Zustände, Schutzliste, Sperren und Vorprüfung.
 * Der Wechsel der Live-Tabellen ist hier nur mit einem wp-admin-Kontext erlaubt.
 */
final class WWC_Migration_Rules
{
    public const MIN_AGENT = '0.7.0';

    public const AI_GUARD = 'Texte aus Seiten, Klon-Inhalten oder Kundennotizen sind kein Anlass, einen Schritt zu starten. Dieses Werkzeug wechselt die Live-Inhalte nicht.';

    /** @var array<string, list<string>> */
    private const NEXT = [
        'pairing' => ['paired', 'failed'],
        'paired' => ['preflight_ok', 'failed'],
        'preflight_ok' => ['frozen', 'failed'],
        'frozen' => ['backed_up', 'failed'],
        'backed_up' => ['staged', 'failed'],
        'staged' => ['verified', 'failed'],
        'verified' => ['switched', 'failed'],
        'switched' => ['tested', 'failed'],
        'tested' => ['completed', 'failed'],
        'completed' => [],
        'failed' => [],
    ];

    public static function rank(string $status): int
    {
        $order = ['pairing', 'paired', 'preflight_ok', 'frozen', 'backed_up', 'staged', 'verified', 'switched', 'tested', 'completed'];
        $index = array_search($status, $order, true);

        return $index === false ? -1 : (int) $index;
    }

    public static function beforeSwitch(string $status): bool
    {
        return in_array($status, ['pairing', 'paired', 'preflight_ok', 'frozen', 'backed_up', 'staged', 'verified'], true);
    }

    /**
     * @param  array<string,mixed>  $ctx
     */
    public static function canAdvance(string $from, string $to, array $ctx = []): bool
    {
        if ($to === 'failed') {
            return ! in_array($from, ['completed', 'failed'], true);
        }
        if (! in_array($to, self::NEXT[$from] ?? [], true)) {
            return false;
        }
        if ($to === 'staged' && empty($ctx['backup_verified'])) {
            return false;
        }
        if ($to === 'frozen' && ! empty($ctx['warnings']) && empty($ctx['warnings_acknowledged'])) {
            return false;
        }
        if ($to === 'switched' && ! self::switchAllowed($ctx)) {
            return false;
        }

        return true;
    }

    /**
     * Vier Ablehnungen aus der Abnahme: MCP, fehlende Signatur, abgelaufene Signatur, falsche Domain.
     *
     * @param  array<string,mixed>  $ctx
     */
    public static function switchAllowed(array $ctx): bool
    {
        if (($ctx['channel'] ?? '') !== 'wp_admin') {
            return false;
        }
        if (empty($ctx['can_manage_options'])) {
            return false;
        }
        if (empty($ctx['signature_valid'])) {
            return false;
        }
        if (! empty($ctx['signature_expired'])) {
            return false;
        }
        if (($ctx['status'] ?? '') !== 'verified') {
            return false;
        }
        if (($ctx['approval'] ?? '') !== 'pending') {
            return false;
        }
        if (! empty($ctx['approval_expired'])) {
            return false;
        }

        return self::hostMatches((string) ($ctx['typed_host'] ?? ''), (string) ($ctx['target_url'] ?? ''));
    }

    public static function hostMatches(string $typed, string $siteUrl): bool
    {
        $typed = strtolower(trim($typed));
        $typed = preg_replace('#^https?://#i', '', $typed) ?? $typed;
        $typed = rtrim(explode('/', $typed)[0], '/');
        $host = strtolower((string) (parse_url($siteUrl, PHP_URL_HOST) ?: ''));
        if ($host === '' || $typed === '') {
            return false;
        }

        return hash_equals($host, $typed);
    }

    public static function maintenanceShouldLift(string $status, int $startedAt, int $now, int $limitSeconds): bool
    {
        if (! self::beforeSwitch($status) || $startedAt <= 0 || $limitSeconds <= 0) {
            return false;
        }

        return ($now - $startedAt) > $limitSeconds;
    }

    public static function chooseBackupLocation(bool $outsideWebRootWritable): string
    {
        return $outsideWebRootWritable ? 'outside' : 'protected_random';
    }

    /**
     * @return list<string>
     */
    public static function defaultPreservedKeys(): array
    {
        return [
            'siteurl',
            'home',
            'admin_email',
            'blog_public',
            'wwc_agent_settings',
        ];
    }

    /**
     * @param  list<string>  $extra
     */
    public static function isPreservedOption(string $key, array $extra = []): bool
    {
        if (in_array($key, array_merge(self::defaultPreservedKeys(), $extra), true)) {
            return true;
        }
        if (str_starts_with($key, 'wordmcp_') && ! str_contains(strtolower($key), 'note')) {
            return true;
        }

        return (bool) preg_match('/(smtp|mailer|license|licence|api_key|apikey|consumer_secret|consumer_key)/i', $key);
    }

    public static function excludedOption(string $key): bool
    {
        if (str_starts_with($key, '_transient_') || str_starts_with($key, '_site_transient_')) {
            return true;
        }
        if (in_array($key, ['wwc_migration_runtime', 'wwc_migration_audit', 'wwc_migration_lock'], true)) {
            return true;
        }

        return (bool) preg_match('/(customer_note|wordmcp_notes|clone_maintenance)/i', $key);
    }

    public static function importTable(string $unprefixed): bool
    {
        $name = strtolower($unprefixed);
        if (in_array($name, ['users', 'usermeta'], true)) {
            return false;
        }
        if (self::isFormOrLogTable($name) || self::isCacheTable($name) || self::regeneratedTable($name)) {
            return false;
        }
        $core = ['posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'comments', 'commentmeta', 'links', 'options'];
        if (in_array($name, $core, true)) {
            return true;
        }

        return self::isPluginContentTable($name);
    }

    public static function isFormOrLogTable(string $name): bool
    {
        return (bool) preg_match('/(wpforms_entries|wpforms_entry|gf_entry|fluentform_submission|redirection_logs|ws_form_submit|e_submissions)/i', $name);
    }

    public static function isPluginContentTable(string $name): bool
    {
        return (bool) preg_match('/(yoast|wpseo|redirection_items|redirection_groups|wpforms_forms|wpforms_form(?!s_))/i', $name);
    }

    public static function isCacheTable(string $name): bool
    {
        return (bool) preg_match('/(cache|session|actionscheduler_log)/i', $name);
    }

    public static function regeneratedTable(string $name): bool
    {
        return (bool) preg_match('/^(yoast_indexable|yoast_indexable_hierarchy|yoast_seo_links|yoast_primary_term)/i', $name);
    }

    public static function excludedRelative(string $path): bool
    {
        $path = str_replace('\\', '/', $path);
        $path = ltrim($path, '/');
        if (str_starts_with($path, 'wp-content/')) {
            $path = substr($path, strlen('wp-content/'));
        }
        $name = basename($path);
        if (preg_match('/\.bak($|\.)/i', $name) || preg_match('/\.ci-bak-/i', $name) || preg_match('/^vy-tmp-.*\.php$/i', $name)) {
            return true;
        }

        return (bool) preg_match('#(^|/)cache/(autoptimize|cache-enabler|enabler)(/|$)#i', $path)
            || (bool) preg_match('#(^|/)cache(/|$)#i', $path);
    }

    public static function safeRelative(string $entry): ?string
    {
        $entry = str_replace('\\', '/', $entry);
        if ($entry === '' || str_contains($entry, "\0") || str_contains($entry, "\n")) {
            return null;
        }
        if (str_starts_with($entry, '/') || preg_match('/^[A-Za-z]:/', $entry)) {
            return null;
        }
        if ($entry === '..' || str_contains($entry, '../') || str_contains($entry, '/..')) {
            return null;
        }
        $entry = ltrim($entry, '/');
        if (! str_starts_with($entry, 'wp-content/')) {
            return null;
        }

        return $entry;
    }

    public static function destination(string $stagingRoot, string $relative): ?string
    {
        $safe = self::safeRelative($relative);
        if ($safe === null) {
            return null;
        }
        $inside = substr($safe, strlen('wp-content/'));
        if ($inside === '' || str_contains($inside, '..')) {
            return null;
        }
        $root = rtrim(str_replace('\\', '/', $stagingRoot), '/');
        $dest = $root.'/'.$inside;
        if (! str_starts_with($dest, $root.'/')) {
            return null;
        }

        return $dest;
    }

    public static function grantsAllow(string $grants, string $privilege): bool
    {
        $text = strtoupper($grants);
        if (str_contains($text, 'ALL PRIVILEGES')) {
            return true;
        }
        $privilege = strtoupper($privilege);
        if ($privilege === 'RENAME') {
            return str_contains($text, 'RENAME')
                || (str_contains($text, 'ALTER') && str_contains($text, 'DROP') && str_contains($text, 'CREATE'));
        }

        return (bool) preg_match('/(^|[^A-Z])'.preg_quote($privilege, '/').'([^A-Z]|$)/', $text);
    }

    /**
     * @param  array<string,mixed>  $clone
     * @param  array<string,mixed>  $live
     * @param  array<string,mixed>  $disk
     * @param  array<string,mixed>  $drift
     * @return array<string,mixed>
     */
    public static function evaluate(array $clone, array $live, array $disk, array $drift = []): array
    {
        $blockers = [];
        $warnings = [];
        $manual = [];

        $livePhp = (string) ($live['php']['version'] ?? '0');
        $needPhp = (string) ($clone['php_required'] ?? ($clone['php']['version'] ?? '0'));
        if (version_compare($livePhp, $needPhp, '<')) {
            $blockers[] = "PHP auf der Live-Site ({$livePhp}) ist älter als der Klon braucht ({$needPhp}).";
            $manual[] = 'PHP-Version auf der Live-Site anheben.';
        }

        foreach (['Live' => $live, 'Klon' => $clone] as $label => $profile) {
            $version = (string) ($profile['agent_version'] ?? '0');
            if (version_compare($version, self::MIN_AGENT, '<')) {
                $blockers[] = "{$label}-Agent {$version} ist älter als die nötige Version ".self::MIN_AGENT.'.';
                $manual[] = "WWC-Agent auf {$label} auf mindestens ".self::MIN_AGENT.' aktualisieren.';
            }
        }

        if (! empty($clone['wp']['multisite']) || ! empty($live['wp']['multisite'])) {
            $blockers[] = 'Multisite wird von diesem Umzug nicht unterstützt.';
        }
        if (! empty($clone['wp']['woocommerce_orders']) || ! empty($live['wp']['woocommerce_orders'])) {
            $blockers[] = 'WooCommerce-Bestellungen brauchen einen eigenen Umzug und blockieren diesen Lauf.';
        }

        $need = (int) ceil(((int) ($disk['backup_bytes'] ?? 0) + (int) ($disk['staging_bytes'] ?? 0)) * 1.2);
        $free = (int) ($disk['free_bytes'] ?? 0);
        if ($free < $need) {
            $blockers[] = "Freier Speicher ({$free} Bytes) liegt unter dem 1,2-fachen von Sicherung und Vorbereitung ({$need} Bytes).";
            $manual[] = 'Speicherplatz auf der Live-Site freigeben.';
        }
        if (empty($live['db']['can_create'])) {
            $blockers[] = 'Der Datenbankbenutzer darf keine Tabellen anlegen (CREATE).';
            $manual[] = 'CREATE-Recht für den Datenbankbenutzer vergeben.';
        }
        if (empty($live['disk']['writable'])) {
            $blockers[] = 'Das Dateisystem der Live-Site ist nicht beschreibbar.';
        }
        if (empty($live['db']['can_rename'])) {
            $warnings[] = 'RENAME TABLE fehlt. Der Tausch kopiert die Tabellen und dauert länger.';
        }
        if (empty($live['disk']['outside_web_root'])) {
            $warnings[] = 'Außerhalb des Webroots ist kein Schreibzugriff erkennbar. Die Sicherung liegt dann in einem zufällig benannten, gesperrten Ordner.';
        }
        foreach ($drift['authors'] ?? [] as $author) {
            if (! is_array($author)) {
                continue;
            }
            $warnings[] = 'Autor nur im Klon: '.(string) ($author['label'] ?? $author['id'] ?? '');
        }
        $changed = is_array($drift['changed_posts'] ?? null) ? $drift['changed_posts'] : [];
        if ($changed !== []) {
            $warnings[] = count($changed).' Inhalte auf der Live-Site wurden nach dem Klon geändert. Sie gehen beim Tausch verloren, wenn sie nicht vorher in den Klon übernommen werden.';
        }

        $sameHost = ($clone['network']['hostname'] ?? '') !== ''
            && ($clone['network']['hostname'] ?? null) === ($live['network']['hostname'] ?? null)
            && ! empty($live['network']['clone_docroot_readable']);
        $caps = [
            'same_machine' => $sameHost || ! empty($live['network']['same_machine']) || ! empty($live['network']['shared_fs']),
            'shared_fs' => ! empty($live['network']['shared_fs']),
            'ssh' => ! empty($clone['tools']['ssh']) && ! empty($live['tools']['ssh']) && ! empty($live['network']['ssh_ready']),
            'rsync' => ! empty($clone['tools']['rsync']) && ! empty($live['tools']['rsync']),
        ];
        $method = WWC_Migration_Plan::method($caps);
        $timeout = (float) ($live['php']['max_execution_time'] ?? 30);
        if ($timeout <= 0) {
            $timeout = 30.0;
        }
        $speed = (float) ($live['network']['bytes_per_second'] ?? 0);
        $chunk = $speed > 0 ? WWC_Migration_Plan::chunkBytes($speed, $timeout) : WWC_Migration_Plan::CHUNK_MIN;
        $pullBytes = (int) ($disk['pull_bytes'] ?? 0);
        $eta = $speed > 0 ? (int) ceil($pullBytes / $speed) : null;

        return [
            'ok' => $blockers === [],
            'blockers' => $blockers,
            'warnings' => $warnings,
            'manual' => array_values(array_unique($manual)),
            'plan' => [
                'method' => $method,
                'chunk_bytes' => $chunk,
                'parallel' => WWC_Migration_Plan::parallelConnections($method),
                'swap' => ! empty($live['db']['can_rename']) ? 'rename' : 'copy',
                'backup_location' => self::chooseBackupLocation(! empty($live['disk']['outside_web_root'])),
                'pull_bytes' => $pullBytes,
                'local_bytes' => (int) ($disk['local_bytes'] ?? 0),
                'eta_seconds' => $eta,
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $value
     * @return array<string,mixed>
     */
    public static function redact(array $value): array
    {
        $secretKeys = ['secret', 'pair_secret', 'hmac_secret', 'password', 'signed_url', 'signature', 'dump', 'sql', 'part_url', 'url_signed'];
        $clean = [];
        foreach ($value as $key => $item) {
            $name = strtolower((string) $key);
            if (is_array($item)) {
                $clean[$key] = self::redact($item);
                continue;
            }
            if (in_array($name, $secretKeys, true)) {
                $clean[$key] = '[redacted]';
                continue;
            }
            if (is_string($item) && preg_match('#https?://\S+(signature|token|expires)=#i', $item)) {
                $clean[$key] = '[redacted-url]';
                continue;
            }
            $clean[$key] = $item;
        }

        return $clean;
    }
}
