<?php

declare(strict_types=1);

final class WWC_Agent_Rest
{
    public static function register(): void
    {
        add_filter('rest_pre_serve_request', [self::class, 'discard_stray_output'], 0, 4);
        add_action('rest_api_init', static function (): void {
            register_rest_route('wwc/v1', '/ping', [
                'methods' => 'GET',
                'callback' => [self::class, 'ping'],
                'permission_callback' => [self::class, 'authorize'],
            ]);
            register_rest_route('wwc/v1', '/inventory', [
                'methods' => 'GET',
                'callback' => [self::class, 'inventory'],
                'permission_callback' => [self::class, 'authorize'],
            ]);
            register_rest_route('wwc/v1', '/execute', [
                'methods' => 'POST',
                'callback' => [self::class, 'execute'],
                'permission_callback' => [self::class, 'authorize'],
            ]);
            register_rest_route('wwc/v1', '/cancel', [
                'methods' => 'POST',
                'callback' => [self::class, 'cancel'],
                'permission_callback' => [self::class, 'authorize'],
            ]);
            register_rest_route('wwc/v1', '/backups/(?P<id>[a-zA-Z0-9\-_]+)/download', [
                'methods' => 'GET',
                'callback' => [self::class, 'download_backup'],
                'permission_callback' => [self::class, 'authorize'],
            ]);
            register_rest_route('wwc/v1', '/backups/(?P<id>[a-zA-Z0-9\-_]+)/parts/(?P<name>[a-zA-Z0-9.\-_]+)', [
                'methods' => 'GET',
                'callback' => [self::class, 'stream_backup_part'],
                'permission_callback' => [self::class, 'authorize'],
            ]);
            register_rest_route('wwc/v1', '/backups/(?P<id>[a-zA-Z0-9\-_]+)/parts', [
                'methods' => 'GET',
                'callback' => [self::class, 'list_backup_parts'],
                'permission_callback' => [self::class, 'authorize'],
            ]);
            register_rest_route('wwc/v1', '/site-map', [
                'methods' => 'GET',
                'callback' => [self::class, 'site_map'],
                'permission_callback' => [self::class, 'authorize'],
            ]);
            register_rest_route('wwc/v1', '/mcp/tools', [
                'methods' => 'GET',
                'callback' => [self::class, 'mcp_tools'],
                'permission_callback' => [self::class, 'authorize'],
            ]);
            register_rest_route('wwc/v1', '/mcp', [
                'methods' => 'POST',
                'callback' => [self::class, 'mcp_call'],
                'permission_callback' => [self::class, 'authorize'],
            ]);
        });
    }

    public static function site_map(): WP_REST_Response
    {
        return new WP_REST_Response(WWC_Agent_Site_Intel::scan());
    }

    public static function mcp_tools(): WP_REST_Response
    {
        return new WP_REST_Response(['ok' => true, 'tools' => WWC_Agent_Mcp::tools()]);
    }

    public static function mcp_call(WP_REST_Request $request): WP_REST_Response
    {
        $tool = (string) $request->get_param('tool');
        $arguments = $request->get_param('arguments');
        if (! is_array($arguments)) {
            $arguments = [];
        }
        $result = WWC_Agent_Mcp::call($tool, $arguments);

        return new WP_REST_Response($result);
    }

    public static function discard_stray_output($served, $result, $request, $server)
    {
        $route = is_object($request) && method_exists($request, 'get_route') ? (string) $request->get_route() : '';
        if (str_starts_with($route, '/wwc/')) {
            @ini_set('display_errors', '0');
            if (! headers_sent()) {
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                header('Pragma: no-cache');
            }
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
        }

        return $served;
    }

    public static function download_backup(WP_REST_Request $request)
    {
        $id = (string) $request->get_param('id');
        if ($id === 'latest' || $id === 'latest-full') {
            $latest = WWC_Agent_Backup::latest_full();
            if (! $latest) {
                return new WP_Error('wwc_backup', 'No full backup available', ['status' => 404]);
            }
            $id = (string) $latest['id'];
        }

        $export = WWC_Agent_Backup::ensure_export($id);
        if (! ($export['ok'] ?? false)) {
            return new WP_Error('wwc_backup', (string) ($export['error'] ?? 'Export failed'), ['status' => 404]);
        }

        $path = (string) $export['path'];
        $filename = (string) ($export['filename'] ?? basename($path));
        if (! is_readable($path)) {
            return new WP_Error('wwc_backup', 'Export file missing', ['status' => 404]);
        }

        // Stream binary response (bypass WP JSON envelope)
        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="'.$filename.'"');
        header('Content-Length: '.(string) filesize($path));
        header('X-WWC-Backup-Id: '.$id);
        readfile($path);
        exit;
    }

    public static function list_backup_parts(WP_REST_Request $request): WP_REST_Response
    {
        $listed = WWC_Agent_Backup::payload_files((string) $request->get_param('id'));
        if (! ($listed['ok'] ?? false)) {
            return new WP_REST_Response($listed, 404);
        }

        return new WP_REST_Response($listed);
    }

    public static function stream_backup_part(WP_REST_Request $request)
    {
        $part = WWC_Agent_Backup::part_path(
            (string) $request->get_param('id'),
            (string) $request->get_param('name')
        );
        if (! ($part['ok'] ?? false)) {
            return new WP_Error('wwc_backup', (string) ($part['error'] ?? 'Part missing'), ['status' => 404]);
        }

        $path = (string) $part['path'];
        $name = (string) $part['name'];
        $mime = 'application/octet-stream';
        if (str_ends_with($name, '.zip')) {
            $mime = 'application/zip';
        } elseif (str_ends_with($name, '.json')) {
            $mime = 'application/json';
        } elseif (str_ends_with($name, '.sql')) {
            $mime = 'application/sql';
        }

        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', '0');
        @set_time_limit(0);
        ignore_user_abort(true);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $size = (int) filesize($path);
        $start = 0;
        $end = $size > 0 ? $size - 1 : 0;
        $range = (string) ($_SERVER['HTTP_RANGE'] ?? '');
        if ($range !== '' && preg_match('/bytes=(\d+)-(\d*)/', $range, $m) === 1) {
            $start = (int) $m[1];
            if ($m[2] !== '') {
                $end = min($end, (int) $m[2]);
            }
            if ($start < 0 || $start > $end) {
                return new WP_Error('wwc_backup', 'Ungültiger Range', ['status' => 416]);
            }
        }

        nocache_headers();
        header('Content-Type: '.$mime);
        header('Content-Disposition: attachment; filename="'.$name.'"');
        header('Accept-Ranges: bytes');
        header('X-WWC-Backup-Id: '.(string) $part['backup_id']);
        header('X-WWC-Part-Name: '.$name);
        $length = $end - $start + 1;
        if ($start > 0) {
            header('HTTP/1.1 206 Partial Content');
            header('Content-Range: bytes '.$start.'-'.$end.'/'.$size);
        }
        header('Content-Length: '.(string) max(0, $length));

        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return new WP_Error('wwc_backup', 'Datei nicht lesbar', ['status' => 404]);
        }
        if ($start > 0) {
            fseek($fh, $start);
        }
        $sent = 0;
        while ($sent < $length && ! feof($fh)) {
            $chunk = fread($fh, min(262144, $length - $sent));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            $sent += strlen($chunk);
            if (function_exists('flush')) {
                flush();
            }
        }
        fclose($fh);
        exit;
    }

    public static function authorize(WP_REST_Request $request)
    {
        if (defined('WWC_AGENT_DISABLED') && WWC_AGENT_DISABLED) {
            return new WP_Error('wwc_disabled', 'Agent disabled', ['status' => 503]);
        }
        if (! WWC_Agent_Config::is_paired()) {
            return new WP_Error('wwc_unpaired', 'Not paired', ['status' => 401]);
        }

        $timestamp = (string) $request->get_header('x-wwc-timestamp');
        $nonce = (string) $request->get_header('x-wwc-nonce');
        $signature = (string) $request->get_header('x-wwc-signature');
        if ($timestamp === '' || $nonce === '' || $signature === '') {
            return new WP_Error('wwc_auth', 'Missing HMAC headers', ['status' => 401]);
        }
        if (! WWC_Agent_Hmac::fresh($timestamp)) {
            return new WP_Error('wwc_auth', 'Stale timestamp', ['status' => 401]);
        }

        $used = get_transient('wwc_nonce_'.$nonce);
        if ($used) {
            return new WP_Error('wwc_auth', 'Nonce replay', ['status' => 401]);
        }
        set_transient('wwc_nonce_'.$nonce, 1, 300);

        $uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '/wp-json/wwc/v1/'.trim((string) $request->get_route(), '/');
        $body = $request->get_body();
        $cfg = WWC_Agent_Config::all();
        $secrets = array_filter([$cfg['hmac_secret'], $cfg['hmac_secret_previous']]);
        foreach ($secrets as $secret) {
            if (WWC_Agent_Hmac::verify($request->get_method(), $uriPath, $timestamp, $nonce, $body, $signature, $secret)) {
                return true;
            }
        }

        return new WP_Error('wwc_auth', 'Invalid signature', ['status' => 401]);
    }

    public static function ping(): WP_REST_Response
    {
        return new WP_REST_Response([
            'ok' => true,
            'agent_version' => WWC_AGENT_VERSION,
            'wp_version' => get_bloginfo('version'),
            'php_version' => PHP_VERSION,
            'time' => gmdate('c'),
        ]);
    }

    public static function inventory(): WP_REST_Response
    {
        return new WP_REST_Response(WWC_Agent_Collector::inventory(false));
    }

    public static function cancel(WP_REST_Request $request): WP_REST_Response
    {
        $jobId = (string) $request->get_param('job_id');
        if ($jobId === '') {
            return new WP_REST_Response(['ok' => false, 'error' => 'job_id required'], 400);
        }

        return new WP_REST_Response(WWC_Agent_Background::cancel($jobId));
    }

    public static function execute(WP_REST_Request $request): WP_REST_Response
    {
        $command = (string) $request->get_param('command');
        $payload = $request->get_param('payload');
        $jobId = (string) $request->get_param('job_id');
        if (! is_array($payload)) {
            $payload = [];
        }

        if ($jobId !== '' && WWC_Agent_Background::is_cancelled($jobId)) {
            return new WP_REST_Response([
                'ok' => true,
                'cancelled' => true,
                'job_id' => $jobId,
                'message' => 'Job already cancelled',
            ]);
        }

        $allowed = [
            'ping', 'inventory', 'update_plugin', 'update_theme', 'update_core', 'run_scan', 'self_update',
            'backup_full', 'backup_incremental', 'backup_scan', 'restore_backup', 'list_backups',
            'delete_backup', 'purge_wwc',
            'staging_create', 'staging_destroy', 'staging_status', 'staging_grant_admin',
            'staging_update_plugin', 'staging_update_theme', 'update_batch', 'staging_promote',
            'apply_clone_promote',
            'security_harden', 'security_status',
            ...WWC_Agent_Migration::remote_commands(),
            'site_scan', 'content_apply', 'mcp',
        ];
        if (! in_array($command, $allowed, true)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Command not allowed'], 400);
        }

        // Heavy work runs in background so the site/API request is not blocked
        if (WWC_Agent_Background::is_heavy($command)) {
            WWC_Agent_Background::enqueue($jobId, $command, $payload);

            return new WP_REST_Response([
                'ok' => true,
                'accepted' => true,
                'queued' => true,
                'job_id' => $jobId,
                'command' => $command,
                'message' => 'Command queued for background execution',
            ], 202);
        }

        try {
            $result = match ($command) {
                'ping' => ['ok' => true],
                'security_harden' => WWC_Agent_Hardening::apply($payload),
                'security_status' => ['ok' => true, 'status' => WWC_Agent_Hardening::status()],
                'site_scan' => WWC_Agent_Site_Intel::scan(),
                'content_apply' => WWC_Agent_Site_Intel::apply(is_array($payload['ops'] ?? null) ? $payload['ops'] : []),
                'mcp' => WWC_Agent_Mcp::handle($payload),
                'migration_profile', 'migration_inventory', 'migration_lift' => WWC_Agent_Migration::handle($command, $payload),
                'purge_wwc' => WWC_Agent_Backup::purge_managed(),
                'delete_backup' => WWC_Agent_Backup::delete((string) ($payload['backup_id'] ?? '')),
                'list_backups' => WWC_Agent_Backup::list(),
                default => ['ok' => true],
            };

            if ($jobId !== '') {
                WWC_Agent_Api_Client::request('POST', '/jobs/'.rawurlencode($jobId).'/result', [
                    'status' => ! isset($result['ok']) || $result['ok'] !== false ? 'completed' : 'failed',
                    'result' => $result,
                    'error' => ($result['ok'] ?? true) === false ? (string) ($result['error'] ?? 'failed') : null,
                ]);
            }

            return new WP_REST_Response([
                'ok' => true,
                'job_id' => $jobId,
                'result' => $result,
            ]);
        } catch (Throwable $e) {
            if ($jobId !== '') {
                WWC_Agent_Api_Client::request('POST', '/jobs/'.rawurlencode($jobId).'/result', [
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                ]);
            }

            return new WP_REST_Response(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }
}
