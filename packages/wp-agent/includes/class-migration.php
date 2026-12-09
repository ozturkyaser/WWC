<?php

declare(strict_types=1);

require_once __DIR__.'/migration/class-migration-rewrite.php';
require_once __DIR__.'/migration/class-migration-rules.php';
require_once __DIR__.'/migration/class-migration-plan.php';

/**
 * Klon→Live-Umzug auf dem Agenten.
 * Fernbefehle können vorbereiten und prüfen. Der Tabellentausch hängt nur am wp-admin.
 */
final class WWC_Agent_Migration
{
    public const RUNTIME = 'wwc_migration_runtime';

    public const STATE = 'wwc_migration_state';

    /** @return list<string> */
    public static function remote_commands(): array
    {
        return [
            'migration_profile',
            'migration_inventory',
            'migration_prepare',
            'migration_test',
            'migration_finish',
            'migration_abort',
            'migration_lift',
        ];
    }

    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'routes']);
        add_action('init', [self::class, 'maybe_lift_maintenance']);
        add_action('init', [self::class, 'maybe_cleanup']);
        add_action('template_redirect', [self::class, 'maintenance_gate']);
        add_filter('wp_insert_post_data', [self::class, 'lock_clone_content'], 1, 2);
    }

    public static function is_source(): bool
    {
        $runtime = self::runtime();

        return ($runtime['role'] ?? '') === 'source';
    }

    /**
     * @return array<string, mixed>
     */
    public static function runtime(): array
    {
        $value = get_option(self::RUNTIME, []);

        return is_array($value) ? $value : [];
    }

    /**
     * @param  array<string, mixed>  $runtime
     */
    public static function store_pair(array $runtime): void
    {
        $runtime['role'] = 'target';
        $runtime['paired_at'] = gmdate('c');
        $runtime['status'] = 'paired';
        update_option(self::RUNTIME, $runtime, false);
        self::save_state([
            'id' => (string) ($runtime['id'] ?? $runtime['migration_id'] ?? ''),
            'status' => 'paired',
            'maintenance' => false,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function state(): array
    {
        $value = get_option(self::STATE, []);

        return is_array($value) ? $value : [];
    }

    /**
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    public static function save_state(array $patch): array
    {
        $state = array_merge(self::state(), $patch);
        update_option(self::STATE, $state, false);

        return $state;
    }

    public static function routes(): void
    {
        register_rest_route('wwc/v1', '/migration/(?P<command>profile|inventory|pack|database|speed|peer|freeze|unfreeze)', [
            'methods' => 'POST',
            'callback' => [self::class, 'rest_command'],
            'permission_callback' => [self::class, 'authorize'],
        ]);
        register_rest_route('wwc/v1', '/migration/part', [
            'methods' => 'GET',
            'callback' => [self::class, 'rest_part'],
            'permission_callback' => '__return_true',
        ]);
    }

    public static function authorize(WP_REST_Request $request)
    {
        $secret = (string) (self::runtime()['secret'] ?? '');
        if ($secret === '') {
            return new WP_Error('wwc_migration', 'Umzug ist nicht gekoppelt', ['status' => 401]);
        }
        $timestamp = (string) $request->get_header('x-wwc-timestamp');
        $nonce = (string) $request->get_header('x-wwc-nonce');
        $signature = (string) $request->get_header('x-wwc-signature');
        if ($timestamp === '' || $nonce === '' || $signature === '') {
            return new WP_Error('wwc_migration', 'Signatur fehlt', ['status' => 401]);
        }
        if (! WWC_Agent_Hmac::fresh($timestamp, 300)) {
            return new WP_Error('wwc_migration', 'Signatur ist zu alt', ['status' => 401]);
        }
        if (get_transient('wwc_m_nonce_'.$nonce)) {
            return new WP_Error('wwc_migration', 'Nonce wurde schon verwendet', ['status' => 401]);
        }
        set_transient('wwc_m_nonce_'.$nonce, 1, 300);

        $body = (string) $request->get_body();
        $route = '/wp-json/wwc/v1/migration/'.(string) $request->get_param('command');
        $requestPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
        $candidates = array_unique(array_filter([$requestPath, $route, rtrim((string) (parse_url((string) (self::runtime()['clone_url'] ?? ''), PHP_URL_PATH) ?: ''), '/').$route]));
        foreach ($candidates as $path) {
            if (WWC_Agent_Hmac::verify($request->get_method(), $path, $timestamp, $nonce, $body, $signature, $secret)) {
                return true;
            }
        }

        return new WP_Error('wwc_migration', 'Signatur ungültig', ['status' => 401]);
    }

    public static function rest_command(WP_REST_Request $request): WP_REST_Response
    {
        $command = (string) $request->get_param('command');
        $payload = $request->get_json_params();
        if (! is_array($payload)) {
            $payload = [];
        }

        return new WP_REST_Response(self::source_command($command, $payload));
    }

    public static function rest_part(WP_REST_Request $request): WP_REST_Response
    {
        $runtime = self::runtime();
        $secret = (string) ($runtime['secret'] ?? '');
        $migration = (string) $request->get_param('migration');
        $part = (string) $request->get_param('part');
        $expires = (int) $request->get_param('expires');
        $signature = (string) $request->get_param('signature');
        if (! WWC_Migration_Plan::partUrlValid($migration, $part, $expires, $secret, $signature, time())) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Paketadresse ungültig oder abgelaufen'], 403);
        }
        if (! preg_match('/^[a-z0-9._-]+$/i', $part)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Teilname ungültig'], 400);
        }
        $path = self::private_dir().'/parts/'.$part;
        if (! is_file($path)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Teil nicht gefunden'], 404);
        }
        header('Content-Type: application/octet-stream');
        header('Content-Length: '.filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        exit;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function handle(string $command, array $payload): array
    {
        self::raise_limits();

        return match ($command) {
            'migration_profile' => self::profile($payload),
            'migration_inventory' => self::inventory(),
            'migration_prepare' => WWC_Agent_Migration_Work::prepare($payload),
            'migration_test' => WWC_Agent_Migration_Work::test_and_finish(false),
            'migration_finish' => WWC_Agent_Migration_Work::finish(),
            'migration_abort' => WWC_Agent_Migration_Work::abort(),
            'migration_lift' => self::lift_maintenance('remote'),
            default => ['ok' => false, 'error' => 'Befehl ist nicht erlaubt'],
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function source_command(string $command, array $payload): array
    {
        self::raise_limits();

        return match ($command) {
            'profile' => self::profile($payload),
            'inventory' => self::inventory(),
            'speed' => ['ok' => true, 'sample' => str_repeat('a', 5242880)],
            'peer' => ['ok' => true, 'hostname' => (string) gethostname(), 'docroot' => ABSPATH],
            'freeze' => self::freeze_source(),
            'unfreeze' => self::unfreeze_source(),
            'pack' => WWC_Agent_Migration_Work::pack_files(
                is_array($payload['paths'] ?? null) ? $payload['paths'] : [],
                (int) ($payload['chunk_bytes'] ?? WWC_Migration_Plan::CHUNK_MIN),
                (string) ($payload['part_prefix'] ?? '')
            ),
            'database' => WWC_Agent_Migration_Work::export_database((int) ($payload['chunk_bytes'] ?? WWC_Migration_Plan::CHUNK_MIN)),
            default => ['ok' => false, 'error' => 'Unbekannt'],
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function profile(array $payload = []): array
    {
        global $wpdb;
        $disabled = array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions'))));
        $can = static function (string $fn) use ($disabled): bool {
            return function_exists($fn) && ! in_array($fn, $disabled, true);
        };
        $grants = '';
        $grantRows = $wpdb->get_col('SHOW GRANTS');
        if (is_array($grantRows)) {
            $grants = implode("\n", $grantRows);
        }
        $dbBytes = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = %s',
            $wpdb->dbname
        ));
        $authors = $wpdb->get_results("SELECT ID AS id, display_name AS label FROM {$wpdb->users}", ARRAY_A);
        $changed = [];
        if (! empty($payload['since'])) {
            $changed = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_title, post_modified_gmt FROM {$wpdb->posts} WHERE post_modified_gmt > %s AND post_status NOT IN ('auto-draft','inherit') ORDER BY post_modified_gmt DESC LIMIT 50",
                gmdate('Y-m-d H:i:s', strtotime((string) $payload['since']) ?: 0)
            ), ARRAY_A);
        }
        $phpRequired = PHP_VERSION;
        $plugins = [];
        if (! function_exists('get_plugins')) {
            require_once ABSPATH.'wp-admin/includes/plugin.php';
        }
        $active = (array) get_option('active_plugins', []);
        foreach (get_plugins() as $file => $data) {
            if (! in_array($file, $active, true)) {
                continue;
            }
            $needs = (string) ($data['RequiresPHP'] ?? '');
            if ($needs !== '' && version_compare($needs, $phpRequired, '>')) {
                $phpRequired = $needs;
            }
            $plugins[] = ['file' => (string) $file, 'version' => (string) ($data['Version'] ?? ''), 'requires_php' => $needs];
        }
        $theme = wp_get_theme();
        $themeNeeds = (string) $theme->get('RequiresPHP');
        if ($themeNeeds !== '' && version_compare($themeNeeds, $phpRequired, '>')) {
            $phpRequired = $themeNeeds;
        }
        $parent = dirname(untrailingslashit(ABSPATH));
        $outside = $parent !== untrailingslashit(ABSPATH) && is_writable($parent);
        $network = [
            'hostname' => (string) gethostname(),
            'docroot' => ABSPATH,
            'https' => is_ssl(),
        ];
        if (! self::is_source() && (string) (self::runtime()['secret'] ?? '') !== '') {
            $sampleStarted = microtime(true);
            $speed = self::signed_post('speed', []);
            $seconds = max(0.001, microtime(true) - $sampleStarted);
            $sample = (string) ($speed['sample'] ?? '');
            if ($sample !== '') {
                $network['bytes_per_second'] = (int) (strlen($sample) / $seconds);
            }
            $peer = self::signed_post('peer', []);
            $docroot = (string) ($peer['docroot'] ?? '');
            if ($docroot !== '' && is_dir($docroot)) {
                $network['clone_docroot_readable'] = true;
            }
            if (($peer['hostname'] ?? '') !== '' && ($peer['hostname'] ?? '') === $network['hostname'] && ! empty($network['clone_docroot_readable'])) {
                $network['same_machine'] = true;
            }
        }

        return [
            'ok' => true,
            'agent_version' => WWC_AGENT_VERSION,
            'php_required' => $phpRequired,
            'php' => [
                'version' => PHP_VERSION,
                'memory_limit' => (string) ini_get('memory_limit'),
                'max_execution_time' => (int) ini_get('max_execution_time'),
                'post_max_size' => (string) ini_get('post_max_size'),
                'disabled' => array_values($disabled),
                'open_basedir' => (string) ini_get('open_basedir'),
                'extensions' => [
                    'zip' => class_exists(ZipArchive::class),
                    'zlib' => function_exists('gzopen'),
                    'phar' => class_exists(Phar::class),
                ],
            ],
            'db' => [
                'server' => method_exists($wpdb, 'db_server_info') ? (string) $wpdb->db_server_info() : '',
                'charset' => (string) $wpdb->charset,
                'collation' => (string) $wpdb->collate,
                'prefix' => (string) $wpdb->prefix,
                'can_create' => WWC_Migration_Rules::grantsAllow($grants, 'CREATE'),
                'can_rename' => WWC_Migration_Rules::grantsAllow($grants, 'RENAME'),
                'can_drop' => WWC_Migration_Rules::grantsAllow($grants, 'DROP'),
                'can_lock' => WWC_Migration_Rules::grantsAllow($grants, 'LOCK TABLES') || WWC_Migration_Rules::grantsAllow($grants, 'LOCK'),
                'max_allowed_packet' => (int) $wpdb->get_var('SELECT @@max_allowed_packet'),
            ],
            'db_bytes' => $dbBytes,
            'content_bytes' => self::content_bytes(),
            'disk' => [
                'free_bytes' => (int) disk_free_space(WP_CONTENT_DIR),
                'writable' => is_writable(WP_CONTENT_DIR),
                'outside_web_root' => $outside,
                'hardlink' => null,
            ],
            'tools' => [
                'wp_cli' => $can('exec') && self::tool_exists('wp'),
                'mysqldump' => $can('exec') && self::tool_exists('mysqldump'),
                'mysql' => $can('exec') && self::tool_exists('mysql'),
                'rsync' => $can('exec') && self::tool_exists('rsync'),
                'ssh' => $can('exec') && self::tool_exists('ssh'),
                'tar' => $can('exec') && self::tool_exists('tar'),
                'gzip' => $can('exec') && self::tool_exists('gzip'),
            ],
            'network' => $network,
            'wp' => [
                'version' => get_bloginfo('version'),
                'multisite' => is_multisite(),
                'theme' => (string) $theme->get_stylesheet(),
                'plugins' => $plugins,
                'object_cache' => wp_using_ext_object_cache(),
                'woocommerce_orders' => in_array('woocommerce/woocommerce.php', $active, true),
            ],
            'authors' => is_array($authors) ? $authors : [],
            'changed_since' => is_array($changed) ? $changed : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function inventory(): array
    {
        $files = [];
        $excluded = 0;
        $root = WP_CONTENT_DIR;
        if (is_dir($root)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->isLink()) {
                    continue;
                }
                $relative = 'wp-content/'.ltrim(substr($file->getPathname(), strlen($root)), '/\\');
                $relative = str_replace('\\', '/', $relative);
                if (WWC_Migration_Rules::excludedRelative($relative) || str_contains($relative, '/.wwc-')) {
                    $excluded++;
                    continue;
                }
                $files[] = [
                    'path' => $relative,
                    'size' => (int) $file->getSize(),
                    'mtime' => (int) $file->getMTime(),
                    'type' => 'file',
                ];
            }
        }

        return [
            'ok' => true,
            'files' => $files,
            'packages' => self::packages(),
            'excluded_count' => $excluded,
        ];
    }

    /**
     * @return array{ok:bool}
     */
    public static function freeze_source(): array
    {
        self::save_state(['content_locked' => true, 'status' => 'frozen']);

        return ['ok' => true];
    }

    /**
     * @return array{ok:bool}
     */
    public static function unfreeze_source(): array
    {
        self::save_state(['content_locked' => false]);

        return ['ok' => true];
    }

    public static function maintenance_gate(): void
    {
        $state = self::state();
        if (empty($state['maintenance']) || self::is_source()) {
            return;
        }
        if (is_user_logged_in() && current_user_can('manage_options')) {
            return;
        }
        $page = (string) ($GLOBALS['pagenow'] ?? '');
        if (in_array($page, ['wp-login.php', 'wp-cron.php'], true)) {
            return;
        }
        if (! headers_sent()) {
            status_header(503);
            header('Retry-After: 60');
            header('Content-Type: text/html; charset=utf-8');
        }
        echo '<!doctype html><meta charset="utf-8"><title>Wartung</title><p>Diese Website wird kurz aktualisiert. Bitte in wenigen Minuten erneut versuchen.</p>';
        exit;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $postarr
     * @return array<string, mixed>
     */
    public static function lock_clone_content(array $data, array $postarr): array
    {
        $state = self::state();
        if (! self::is_source() || empty($state['content_locked'])) {
            return $data;
        }
        if (defined('WWC_MIGRATION_INTERNAL') && WWC_MIGRATION_INTERNAL) {
            return $data;
        }
        wp_die('Der Klon ist für den Umzug eingefroren. Inhalte können gerade nicht geändert werden.', '', ['response' => 423]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function maybe_lift_maintenance(): array
    {
        $state = self::state();
        $runtime = self::runtime();
        $limit = max(60, (int) ($runtime['settings']['maintenance_minutes'] ?? 60) * 60);
        $started = (int) ($state['maintenance_started_at'] ?? 0);
        if (! WWC_Migration_Rules::maintenanceShouldLift((string) ($state['status'] ?? ''), $started, time(), $limit)) {
            return ['ok' => true, 'lifted' => false];
        }

        return self::lift_maintenance('limit');
    }

    /**
     * @return array<string, mixed>
     */
    public static function lift_maintenance(string $reason): array
    {
        $state = self::save_state(['maintenance' => false]);
        $file = ABSPATH.'.maintenance';
        if (is_file($file)) {
            @unlink($file);
        }
        self::local_audit('maintenance', $reason, 'Wartungsmodus beendet');

        return ['ok' => true, 'lifted' => true, 'status' => (string) ($state['status'] ?? '')];
    }

    public static function maybe_cleanup(): void
    {
        $state = self::state();
        $after = (int) ($state['cleanup_after'] ?? 0);
        if (($state['status'] ?? '') !== 'completed' || $after <= 0 || time() < $after || ! empty($state['cleaned'])) {
            return;
        }
        WWC_Agent_Migration_Work::cleanup_old();
        self::save_state(['cleaned' => true]);
        self::local_audit('cleanup', 'agent', 'Alte Tabellen und Vorbereitung entfernt');
    }

    public static function private_dir(): string
    {
        $state = self::state();
        if (! empty($state['private_dir']) && is_string($state['private_dir'])) {
            return $state['private_dir'];
        }
        $parent = dirname(untrailingslashit(ABSPATH));
        if ($parent !== untrailingslashit(ABSPATH) && (is_dir($parent) && is_writable($parent))) {
            $dir = $parent.'/wwc-migration-private';
            $location = 'outside';
        } else {
            $dir = WP_CONTENT_DIR.'/.wwc-private-'.bin2hex(random_bytes(8));
            $location = 'protected_random';
        }
        if (! is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        if ($location === 'protected_random') {
            file_put_contents($dir.'/.htaccess', "Require all denied\nDeny from all\n");
            file_put_contents($dir.'/index.php', "<?php\n// Silence is golden.\n");
        }
        self::save_state(['private_dir' => $dir, 'backup_location' => $location]);

        return $dir;
    }

    public static function local_audit(string $step, string $actor, string $result): void
    {
        $log = get_option('wwc_migration_audit', []);
        if (! is_array($log)) {
            $log = [];
        }
        $row = ['step' => $step, 'actor' => $actor, 'at' => gmdate('c'), 'result' => $result];
        $last = $log === [] ? null : $log[array_key_last($log)];
        if (is_array($last) && ($last['step'] ?? '') === $step && ($last['result'] ?? '') === $result) {
            return;
        }
        $log[] = $row;
        update_option('wwc_migration_audit', $log, false);
        $dir = self::state()['private_dir'] ?? '';
        if (is_string($dir) && $dir !== '' && is_dir($dir)) {
            @file_put_contents($dir.'/audit.log', wp_json_encode($row)."\n", FILE_APPEND);
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function signed_post(string $command, array $body): array
    {
        $runtime = self::runtime();
        $clone = rtrim((string) ($runtime['clone_url'] ?? ''), '/');
        $secret = (string) ($runtime['secret'] ?? '');
        if ($clone === '' || $secret === '') {
            return ['ok' => false, 'error' => 'Klon-Adresse fehlt in der Kopplung.'];
        }
        $basePath = rtrim((string) (wp_parse_url($clone, PHP_URL_PATH) ?: ''), '/');
        $path = $basePath.'/wp-json/wwc/v1/migration/'.$command;
        $json = (string) wp_json_encode($body);
        $timestamp = (string) time();
        $nonce = wp_generate_password(32, false, false);
        $signature = WWC_Agent_Hmac::sign('POST', $path, $timestamp, $nonce, $json, $secret);
        $response = wp_remote_post($clone.'/wp-json/wwc/v1/migration/'.$command, [
            'timeout' => 90,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'X-WWC-Timestamp' => $timestamp,
                'X-WWC-Nonce' => $nonce,
                'X-WWC-Signature' => $signature,
            ],
            'body' => $json,
        ]);
        if (is_wp_error($response)) {
            return ['ok' => false, 'error' => $response->get_error_message()];
        }
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);

        return is_array($decoded) ? $decoded : ['ok' => false, 'error' => 'Antwort nicht lesbar'];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|WP_Error
     */
    public static function portal(string $path, array $body = [], string $method = 'POST')
    {
        return WWC_Agent_Api_Client::request($method, $path, $body, 60);
    }

    private static function raise_limits(): void
    {
        $memory = @ini_set('memory_limit', '512M');
        $time = @set_time_limit(0);
        self::save_state([
            'limits' => [
                'memory_raised' => $memory !== false,
                'time_raised' => $time !== false,
            ],
        ]);
    }

    private static function content_bytes(): int
    {
        $total = 0;
        if (! is_dir(WP_CONTENT_DIR)) {
            return 0;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(WP_CONTENT_DIR, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && ! $file->isLink()) {
                $total += (int) $file->getSize();
            }
        }

        return $total;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function packages(): array
    {
        $packages = [];
        foreach (['plugins', 'themes'] as $kind) {
            $base = WP_CONTENT_DIR.'/'.$kind;
            if (! is_dir($base)) {
                continue;
            }
            foreach (scandir($base) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..' || ! is_dir($base.'/'.$entry)) {
                    continue;
                }
                $packages[] = self::package_summary($kind.'/'.$entry, $base.'/'.$entry);
            }
        }

        return $packages;
    }

    /**
     * @return array<string, mixed>
     */
    private static function package_summary(string $relative, string $dir): array
    {
        $lines = [];
        $version = '';
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->isLink()) {
                continue;
            }
            $lines[] = str_replace('\\', '/', substr($file->getPathname(), strlen($dir))).'|'.$file->getSize().'|'.$file->getMTime();
            if ($version === '' && preg_match('/\.(css|php)$/i', $file->getFilename())) {
                $head = (string) @file_get_contents($file->getPathname(), false, null, 0, 8192);
                if (preg_match('/^\s*(?:\*\s*)?Version:\s*([0-9][0-9a-zA-Z._-]*)/mi', $head, $match)) {
                    $version = $match[1];
                }
            }
        }
        sort($lines);

        return [
            'path' => 'wp-content/'.$relative,
            'type' => 'package',
            'version' => $version,
            'sha256' => hash('sha256', implode("\n", $lines)),
        ];
    }

    private static function tool_exists(string $tool): bool
    {
        $output = [];
        $code = 1;
        @exec('command -v '.escapeshellarg($tool).' 2>/dev/null', $output, $code);

        return $code === 0 && $output !== [];
    }
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('wwc migration rollback', static function (): void {
        $result = WWC_Agent_Migration_Work::rollback(true);
        if (empty($result['ok'])) {
            WP_CLI::error((string) ($result['error'] ?? 'Rücknahme fehlgeschlagen'));
        }
        WP_CLI::success('Zurückgesetzt.');
    });
}
