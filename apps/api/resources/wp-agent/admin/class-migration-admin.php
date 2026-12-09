<?php

declare(strict_types=1);

final class WWC_Agent_Migration_Admin
{
    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_wwc_migration_pair', [self::class, 'handle_pair']);
        add_action('admin_post_wwc_migration_switch', [self::class, 'handle_switch']);
        add_action('admin_post_wwc_migration_rollback', [self::class, 'handle_rollback']);
    }

    public static function menu(): void
    {
        add_options_page('WWC Umzug', 'WWC Umzug', 'manage_options', 'wwc-migration', [self::class, 'render']);
    }

    public static function render(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }
        $runtime = WWC_Agent_Migration::runtime();
        $state = WWC_Agent_Migration::state();
        $remote = WWC_Agent_Migration::portal('/migrations/current', [], 'GET');
        $remote = is_array($remote) ? $remote : [];
        $error = isset($_GET['error']) ? sanitize_text_field(wp_unslash((string) $_GET['error'])) : '';
        $notice = isset($_GET['notice']) ? sanitize_text_field(wp_unslash((string) $_GET['notice'])) : '';
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $changes = WWC_Agent_Migration_Work::changes_since_switch();
        $days = isset($remote['rollback_days_left']) ? (int) $remote['rollback_days_left'] : null;
        ?>
        <div class="wrap">
            <h1>WWC Umzug</h1>
            <p>Der Klon ersetzt die Live-Site vollständig. Konten, Adresse und Zugänge bleiben. Der Wechsel startet nur hier, nachdem die Live-Domain eingetippt wurde.</p>
            <?php if ($error !== ''): ?>
                <div class="notice notice-error"><p><?php echo esc_html($error); ?></p></div>
            <?php endif; ?>
            <?php if ($notice !== ''): ?>
                <div class="notice notice-success"><p><?php echo esc_html($notice); ?></p></div>
            <?php endif; ?>

            <h2>Kopplung</h2>
            <?php
            $remoteStatus = (string) ($remote['status'] ?? 'none');
            $serverCoupled = in_array($remoteStatus, ['paired', 'preflight_ok', 'frozen', 'backed_up', 'staged', 'verified', 'switched', 'tested', 'completed'], true);
            $localCoupled = ($runtime['role'] ?? '') === 'target' && ! empty($runtime['clone_url']);
            $isSource = ($runtime['role'] ?? '') === 'source';
            ?>
            <?php if ($isSource): ?>
                <div class="notice notice-success"><p>Dieser Klon ist die Quelle und bereits gekoppelt. Hier wird kein Code eingetragen und kein Code angezeigt. Der nächste Schritt liegt im WWC-Portal unter dem Tab Umzug: Vorprüfung.</p></div>
            <?php elseif ($localCoupled && $serverCoupled): ?>
                <p>Gekoppelt mit <code><?php echo esc_html((string) $runtime['clone_url']); ?></code>
                    <?php if (! empty($runtime['paired_at'])): ?>
                        seit <?php echo esc_html((string) $runtime['paired_at']); ?>
                    <?php endif; ?>
                </p>
            <?php else: ?>
                <?php if ($localCoupled): ?>
                    <div class="notice notice-warning"><p>Diese Seite merkt sich eine alte Kopplung. Der Server steht auf „<?php echo esc_html($remoteStatus); ?>“. Trag den neuen Code ein.</p></div>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('wwc_migration_pair'); ?>
                    <input type="hidden" name="action" value="wwc_migration_pair">
                    <table class="form-table">
                        <tr>
                            <th><label for="wwc_migration_code">Einmalcode</label></th>
                            <td><input class="regular-text" id="wwc_migration_code" name="code" required autocomplete="off" placeholder="XXXX-XXXX"></td>
                        </tr>
                    </table>
                    <?php submit_button('Koppeln'); ?>
                </form>
            <?php endif; ?>

            <h2>Vorprüfung</h2>
            <?php if (! empty($remote['findings']) && is_array($remote['findings'])): ?>
                <ul>
                    <?php foreach (array_slice($remote['findings'], 0, 20) as $line): ?>
                        <li><?php echo esc_html((string) $line); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p>Noch kein Bericht. Die Vorprüfung startet im WWC-Portal.</p>
            <?php endif; ?>
            <?php if (! empty($remote['backup']['verified'])): ?>
                <p>Sicherung geprüft<?php echo ! empty($remote['backup']['created_at']) ? ', '.esc_html((string) $remote['backup']['created_at']) : ''; ?>
                    <?php if (! empty($remote['backup']['bytes'])): ?>
                        , <?php echo esc_html(size_format((int) $remote['backup']['bytes'])); ?>
                    <?php endif; ?>
                </p>
            <?php endif; ?>

            <h2>Wechsel</h2>
            <p>Zustand: <strong><?php echo esc_html((string) ($remote['status'] ?? $state['status'] ?? 'keiner')); ?></strong></p>
            <?php if (($remote['approval'] ?? '') === 'pending'): ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="wwc-switch-form">
                    <?php wp_nonce_field('wwc_migration_switch'); ?>
                    <input type="hidden" name="action" value="wwc_migration_switch">
                    <p>Tippen Sie die Live-Domain <code><?php echo esc_html($host); ?></code> exakt ein. Solange sie nicht übereinstimmt, bleibt der Wechsel gesperrt.</p>
                    <p><input class="regular-text" id="wwc-switch-host" name="typed_host" autocomplete="off" placeholder="<?php echo esc_attr($host); ?>"></p>
                    <?php submit_button('Live-Site jetzt ersetzen', 'primary', 'submit', false, ['id' => 'wwc-switch-button', 'disabled' => 'disabled']); ?>
                </form>
                <script>
                    (function () {
                        var input = document.getElementById('wwc-switch-host');
                        var button = document.getElementById('wwc-switch-button');
                        var host = <?php echo wp_json_encode($host); ?>;
                        if (!input || !button) return;
                        var sync = function () { button.disabled = input.value.trim().toLowerCase() !== String(host).toLowerCase(); };
                        input.addEventListener('input', sync);
                        sync();
                    }());
                </script>
            <?php else: ?>
                <p>Ohne offene Freigabe aus dem Portal gibt es hier keinen Wechsel.</p>
            <?php endif; ?>

            <h2>Ergebnis und Rücknahme</h2>
            <?php if ($days !== null): ?>
                <p>Rücknahme noch <?php echo esc_html((string) $days); ?> Tage möglich.</p>
            <?php endif; ?>
            <?php if (is_file(WP_CONTENT_DIR.'/.wwc-old/SWAPPED')): ?>
                <p>Seit dem Wechsel geänderte Beiträge: <?php echo esc_html((string) $changes['changes']); ?>.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('wwc_migration_rollback'); ?>
                    <input type="hidden" name="action" value="wwc_migration_rollback">
                    <p><label>Domain zur Bestätigung<br><input class="regular-text" name="typed_host" required></label></p>
                    <?php if ($changes['changes'] > 0): ?>
                        <p><label><input type="checkbox" name="changes_confirmed" value="1"> Ich weiß, dass <?php echo esc_html((string) $changes['changes']); ?> Änderungen seit dem Wechsel verloren gehen.</label></p>
                    <?php endif; ?>
                    <?php submit_button('Auf den Stand vor dem Wechsel zurück', 'delete'); ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    public static function handle_pair(): void
    {
        self::guard('wwc_migration_pair');
        $code = sanitize_text_field((string) wp_unslash($_POST['code'] ?? ''));
        $result = WWC_Agent_Migration::portal('/migrations/pair', ['code' => $code]);
        if (is_wp_error($result) || empty($result['secret'])) {
            self::back(['error' => is_wp_error($result) ? $result->get_error_message() : 'Kopplung abgelehnt.']);
        }
        WWC_Agent_Migration::store_pair([
            'id' => (string) ($result['migration_id'] ?? ''),
            'secret' => (string) $result['secret'],
            'clone_url' => (string) ($result['clone_url'] ?? ''),
            'clone_path' => (string) ($result['clone_path'] ?? ''),
            'target_url' => (string) ($result['target_url'] ?? ''),
            'preserve' => is_array($result['preserve'] ?? null) ? $result['preserve'] : [],
            'settings' => is_array($result['settings'] ?? null) ? $result['settings'] : [],
        ]);
        self::back(['notice' => 'Gekoppelt. Die Vorbereitung startet im Portal.']);
    }

    public static function handle_switch(): void
    {
        self::guard('wwc_migration_switch');
        $typed = sanitize_text_field((string) wp_unslash($_POST['typed_host'] ?? ''));
        $report = ['typed_host' => $typed, 'can_manage_options' => true];
        $auth = WWC_Agent_Migration::portal('/migrations/switch-auth', $report);
        if (is_wp_error($auth) || empty($auth['ok'])) {
            self::back(['error' => is_wp_error($auth) ? $auth->get_error_message() : 'Wechsel abgelehnt.']);
        }
        $swap = WWC_Agent_Migration_Work::swap();
        if (empty($swap['ok'])) {
            self::back(['error' => (string) ($swap['error'] ?? 'Tausch fehlgeschlagen.')]);
        }
        $marked = WWC_Agent_Migration::portal('/migrations/switched', $report);
        if (is_wp_error($marked)) {
            WWC_Agent_Migration_Work::rollback(true);
            self::back(['error' => 'Der Server hat den Tausch nicht angenommen. Lokal zurückgesetzt.']);
        }
        $tests = WWC_Agent_Migration_Work::test_and_finish(true);
        if (empty($tests['ok'])) {
            self::back(['error' => 'Tests fehlgeschlagen. Die vorherige Fassung ist wieder aktiv.']);
        }
        self::back(['notice' => 'Umzug abgeschlossen. Die Tests waren in Ordnung.']);
    }

    public static function handle_rollback(): void
    {
        self::guard('wwc_migration_rollback');
        $changes = WWC_Agent_Migration_Work::changes_since_switch();
        $report = [
            'typed_host' => sanitize_text_field((string) wp_unslash($_POST['typed_host'] ?? '')),
            'can_manage_options' => true,
            'change_count' => (int) $changes['changes'],
            'changes_confirmed' => ! empty($_POST['changes_confirmed']),
        ];
        if ($changes['changes'] > 0 && empty($report['changes_confirmed'])) {
            self::back(['error' => 'Bitte bestätigen Sie, dass neuere Änderungen verloren gehen.']);
        }
        $authorized = WWC_Agent_Migration::portal('/migrations/rollback-confirm', $report);
        if (is_wp_error($authorized)) {
            self::back(['error' => $authorized->get_error_message()]);
        }
        $result = WWC_Agent_Migration_Work::rollback(false);
        if (empty($result['ok'])) {
            self::back(['error' => (string) ($result['error'] ?? 'Rücknahme fehlgeschlagen.')]);
        }
        $report['performed'] = true;
        WWC_Agent_Migration::portal('/migrations/rollback-confirm', $report);
        self::back(['notice' => 'Die Fassung vor dem Wechsel ist wieder aktiv.']);
    }

    private static function guard(string $action): void
    {
        if (! current_user_can('manage_options')) {
            wp_die('Forbidden');
        }
        check_admin_referer($action);
    }

    /**
     * @param  array<string, string>  $args
     */
    private static function back(array $args): void
    {
        wp_safe_redirect(add_query_arg($args, admin_url('options-general.php?page=wwc-migration')));
        exit;
    }
}
