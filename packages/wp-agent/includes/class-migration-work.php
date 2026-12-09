<?php

declare(strict_types=1);

/**
 * Sicherung, Differenztransfer, Tausch und Rücknahme.
 * Schreibt Inhalte über $wpdb, nie über Funktionen, die Zeichen umschreiben.
 */
final class WWC_Agent_Migration_Work
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function prepare(array $payload): array
    {
        $runtime = WWC_Agent_Migration::runtime();
        $id = (string) ($runtime['id'] ?? '');
        if ($id === '' || ($payload['migration_id'] ?? $id) !== $id) {
            return ['ok' => false, 'error' => 'Die Kopplung gehört zu einem anderen Umzug.', 'migration_id' => $id];
        }
        $steps = [];
        $state = WWC_Agent_Migration::state();
        try {
            if (WWC_Migration_Rules::rank((string) ($state['status'] ?? 'paired')) < WWC_Migration_Rules::rank('frozen')) {
                WWC_Agent_Migration::signed_post('freeze', ['migration_id' => $id]);
                WWC_Agent_Migration::save_state([
                    'status' => 'frozen',
                    'maintenance' => true,
                    'maintenance_started_at' => time(),
                    'content_locked' => false,
                ]);
                file_put_contents(ABSPATH.'.maintenance', '<?php $upgrading = '.(time() - 3600).';');
                $steps[] = ['status' => 'frozen', 'summary' => ['maintenance' => true]];
                WWC_Agent_Migration::local_audit('frozen', 'agent', 'Wartungsmodus an');
            }
            $state = WWC_Agent_Migration::state();
            if (WWC_Migration_Rules::rank((string) $state['status']) < WWC_Migration_Rules::rank('backed_up')) {
                $backup = self::backup();
                if (empty($backup['verified'])) {
                    self::fail_before_switch('Sicherung nicht prüfbar');

                    return ['ok' => false, 'status' => 'failed', 'error' => 'Sicherung nicht prüfbar', 'migration_id' => $id, 'steps' => $steps];
                }
                $steps[] = ['status' => 'backed_up', 'backup_verified' => true, 'summary' => [
                    'bytes' => (int) $backup['bytes'],
                    'created_at' => gmdate('c'),
                    'location' => (string) ($backup['location'] ?? ''),
                ]];
                WWC_Agent_Migration::save_state(['status' => 'backed_up']);
            }
            $state = WWC_Agent_Migration::state();
            if ((string) $state['status'] === 'backed_up') {
                $stage = self::stage(is_array($payload['plan'] ?? null) ? $payload['plan'] : [], is_array($payload['preserve'] ?? null) ? $payload['preserve'] : []);
                if (! empty($stage['continue'])) {
                    return ['ok' => true, 'continue' => true, 'status' => 'backed_up', 'migration_id' => $id, 'steps' => $steps];
                }
                $steps[] = ['status' => 'staged', 'backup_verified' => true, 'summary' => $stage['summary'] ?? []];
                WWC_Agent_Migration::save_state(['status' => 'staged', 'received_parts' => []]);
            }
            $state = WWC_Agent_Migration::state();
            if ((string) $state['status'] === 'staged') {
                $verify = self::verify();
                if (($verify['remnants'] ?? 0) > 0) {
                    return [
                        'ok' => false,
                        'status' => 'staged',
                        'error' => 'Klon-Adresse ist noch vorhanden.',
                        'migration_id' => $id,
                        'steps' => $steps,
                        'remnants' => $verify['where'] ?? [],
                    ];
                }
                $steps[] = ['status' => 'verified', 'summary' => ['remnants' => 0, 'tables' => (int) ($verify['tables'] ?? 0)]];
                WWC_Agent_Migration::save_state(['status' => 'verified']);
            }
        } catch (Throwable $e) {
            $attempts = (int) (WWC_Agent_Migration::state()['stage_attempts'] ?? 0) + 1;
            WWC_Agent_Migration::save_state(['stage_attempts' => $attempts]);
            if ($attempts >= 3) {
                self::fail_before_switch($e->getMessage());

                return ['ok' => false, 'status' => 'failed', 'error' => $e->getMessage(), 'migration_id' => $id, 'steps' => $steps];
            }

            return ['ok' => false, 'error' => $e->getMessage(), 'migration_id' => $id, 'steps' => $steps];
        }

        return ['ok' => true, 'status' => 'verified', 'migration_id' => $id, 'steps' => $steps];
    }

    /**
     * @return array<string, mixed>
     */
    public static function backup(): array
    {
        global $wpdb;
        @set_time_limit(0);
        $dir = WWC_Agent_Migration::private_dir();
        $location = (string) (WWC_Agent_Migration::state()['backup_location'] ?? 'outside');
        $dump = $dir.'/database.jsonl';
        $handle = fopen($dump, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Sicherungsdatei nicht schreibbar.');
        }
        $tables = self::backup_tables();
        $count = 0;
        foreach ($tables as $table) {
            $create = $wpdb->get_row('SHOW CREATE TABLE '.self::ident($table), ARRAY_N);
            if (! is_array($create) || ! isset($create[1])) {
                continue;
            }
            fwrite($handle, "-- TABLE {$table}\n");
            fwrite($handle, '-- CREATE '.base64_encode((string) $create[1])."\n");
            $offset = 0;
            do {
                $rows = $wpdb->get_results('SELECT * FROM '.self::ident($table).' LIMIT 100 OFFSET '.$offset, ARRAY_A);
                if (! is_array($rows) || $rows === []) {
                    break;
                }
                foreach ($rows as $row) {
                    fwrite($handle, wp_json_encode($row)."\n");
                }
                $offset += count($rows);
            } while (count($rows) === 100);
            $count++;
        }
        fclose($handle);
        $sha = hash_file('sha256', $dump);
        $verified = self::verify_dump($dump, $count);
        $archive = $dir.'/wp-content.zip';
        self::archive_content($archive);
        $bytes = (int) filesize($dump) + (int) (@filesize($archive) ?: 0) + (int) (@filesize($archive.'.tar') ?: 0);
        self::write_recovery($dir);
        WWC_Agent_Migration::local_audit('backed_up', 'agent', $verified ? 'Sicherung geprüft' : 'Sicherung ungültig');

        return [
            'verified' => $verified && is_string($sha) && $sha !== '',
            'bytes' => $bytes,
            'sha256' => $sha,
            'location' => $location,
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<string>  $preserve
     * @return array<string, mixed>
     */
    public static function stage(array $plan, array $preserve): array
    {
        global $wpdb;
        $chunk = (int) ($plan['chunk_bytes'] ?? WWC_Migration_Plan::CHUNK_MIN);
        $own = WWC_Agent_Migration::inventory();
        $remote = WWC_Agent_Migration::signed_post('inventory', []);
        if (($remote['ok'] ?? true) === false) {
            throw new RuntimeException((string) ($remote['error'] ?? 'Inventar des Klons fehlt.'));
        }
        $diff = WWC_Migration_Plan::diff(
            array_merge(is_array($remote['packages'] ?? null) ? $remote['packages'] : [], is_array($remote['files'] ?? null) ? $remote['files'] : []),
            array_merge(is_array($own['packages'] ?? null) ? $own['packages'] : [], is_array($own['files'] ?? null) ? $own['files'] : [])
        );
        $staging = WP_CONTENT_DIR.'/.wwc-staging';
        if (! is_dir($staging)) {
            wp_mkdir_p($staging);
        }
        $linked = 0;
        foreach ($diff['local'] as $file) {
            $relative = (string) ($file['path'] ?? '');
            $from = self::live_path($relative);
            $to = WWC_Migration_Rules::destination($staging, $relative);
            if ($from === null || $to === null || ! is_file($from) || is_link($from)) {
                continue;
            }
            wp_mkdir_p(dirname($to));
            if (is_file($to)) {
                $linked++;
                continue;
            }
            if (! @link($from, $to)) {
                if (! @copy($from, $to)) {
                    throw new RuntimeException('Lokale Kopie fehlgeschlagen.');
                }
            }
            $linked++;
        }

        $state = WWC_Agent_Migration::state();
        $have = is_array($state['pulled_paths'] ?? null) ? $state['pulled_paths'] : [];
        $have = array_fill_keys(array_map('strval', $have), true);
        $pending = [];
        foreach ($diff['pull'] as $file) {
            $path = (string) ($file['path'] ?? '');
            if ($path === '' || isset($have[$path])) {
                continue;
            }
            $pending[] = $file;
        }
        $pulledBytes = (int) ($state['pulled_bytes'] ?? 0);
        $batchBytes = min(8388608, max(WWC_Migration_Plan::CHUNK_MIN, $chunk));
        $started = microtime(true);
        $batchNo = (int) ($state['pull_batch'] ?? 0);
        while ($pending !== []) {
            if ((microtime(true) - $started) > 50) {
                return ['continue' => true, 'summary' => ['pull_bytes' => $pulledBytes, 'remaining' => count($pending)]];
            }
            $batch = [];
            $size = 0;
            while ($pending !== []) {
                $next = $pending[0];
                $nextSize = max(1, (int) ($next['size'] ?? 1));
                if ($batch !== [] && $size + $nextSize > $batchBytes) {
                    break;
                }
                $batch[] = array_shift($pending);
                $size += $nextSize;
            }
            $paths = array_map(static fn (array $file): string => (string) $file['path'], $batch);
            $prefix = 'b'.$batchNo;
            $packed = WWC_Agent_Migration::signed_post('pack', [
                'migration_id' => (string) (WWC_Agent_Migration::runtime()['id'] ?? ''),
                'paths' => $paths,
                'chunk_bytes' => $batchBytes,
                'part_prefix' => $prefix,
            ]);
            if (($packed['ok'] ?? false) !== true) {
                throw new RuntimeException((string) ($packed['error'] ?? 'Differenzpaket fehlt.'));
            }
            foreach ($packed['parts'] ?? [] as $part) {
                if (! is_array($part)) {
                    continue;
                }
                $blob = self::download((string) ($part['url'] ?? ''));
                if (! hash_equals((string) ($part['sha256'] ?? ''), hash('sha256', $blob))) {
                    throw new RuntimeException('Prüfsumme eines Teils stimmt nicht.');
                }
                foreach (WWC_Migration_Plan::decodePart($blob) as $file) {
                    $dest = WWC_Migration_Rules::destination($staging, $file['path']);
                    if ($dest === null) {
                        throw new RuntimeException('Unsicherer Pfad im Paket.');
                    }
                    wp_mkdir_p(dirname($dest));
                    file_put_contents($dest, $file['bytes']);
                    $pulledBytes += strlen($file['bytes']);
                }
            }
            foreach ($paths as $path) {
                $have[$path] = true;
            }
            $batchNo++;
            WWC_Agent_Migration::save_state([
                'pulled_paths' => array_keys($have),
                'pulled_bytes' => $pulledBytes,
                'pull_batch' => $batchNo,
            ]);
        }

        if (empty(WWC_Agent_Migration::state()['db_imported'])) {
        $database = WWC_Agent_Migration::signed_post('database', [
            'migration_id' => (string) (WWC_Agent_Migration::runtime()['id'] ?? ''),
            'chunk_bytes' => $chunk,
        ]);
        if (($database['ok'] ?? false) !== true) {
            throw new RuntimeException((string) ($database['error'] ?? 'Datenbankpaket fehlt.'));
        }
        $admin = self::first_admin_id();
        $knownUsers = array_map('intval', $wpdb->get_col("SELECT ID FROM {$wpdb->users}"));
        $mapped = [];
        foreach ($database['parts'] ?? [] as $part) {
            if (! is_array($part)) {
                continue;
            }
            $blob = self::download((string) ($part['url'] ?? ''));
            if (! hash_equals((string) ($part['sha256'] ?? ''), hash('sha256', $blob))) {
                throw new RuntimeException('Prüfsumme der Datenbank stimmt nicht.');
            }
            foreach (WWC_Migration_Plan::decodePart($blob) as $file) {
                $mapped = array_merge($mapped, self::import_slice($file['path'], $file['bytes'], $knownUsers, $admin));
            }
        }
        self::apply_preserved($preserve);
        self::rewrite_staged($staging);
        WWC_Agent_Migration::save_state(['db_imported' => true, 'authors_mapped' => count($mapped)]);
        }

        return ['summary' => [
            'pull_count' => (int) $diff['pull_count'],
            'pull_bytes' => $pulledBytes,
            'local_count' => $linked,
            'local_bytes' => (int) $diff['local_bytes'],
            'authors_mapped' => (int) (WWC_Agent_Migration::state()['authors_mapped'] ?? 0),
            'method' => (string) ($plan['method'] ?? 'https'),
        ]];
    }

    /**
     * @param  list<string>  $paths
     * @return array<string, mixed>
     */
    public static function pack_files(array $paths, int $chunkBytes, string $partPrefix = ''): array
    {
        $partPrefix = preg_replace('/[^a-z0-9]/', '', strtolower($partPrefix)) ?? '';
        $groups = [];
        $current = [];
        $size = 0;
        $limit = max(WWC_Migration_Plan::CHUNK_MIN, $chunkBytes);
        foreach ($paths as $path) {
            $safe = WWC_Migration_Rules::safeRelative((string) $path);
            $absolute = $safe ? self::live_path($safe) : null;
            if ($absolute === null || ! is_file($absolute) || is_link($absolute)) {
                continue;
            }
            $bytes = (string) file_get_contents($absolute);
            $fileSize = strlen($bytes);
            if ($current !== [] && $size + $fileSize > $limit) {
                $groups[] = $current;
                $current = [];
                $size = 0;
            }
            $current[] = ['path' => $safe, 'bytes' => $bytes];
            $size += $fileSize;
        }
        if ($current !== []) {
            $groups[] = $current;
        }
        $dir = WWC_Agent_Migration::private_dir().'/parts';
        wp_mkdir_p($dir);
        $parts = [];
        foreach ($groups as $index => $group) {
            $blob = WWC_Migration_Plan::encodePart($group);
            $name = ($partPrefix !== '' ? $partPrefix.'-' : '').'files-'.$index.'.part';
            file_put_contents($dir.'/'.$name, $blob);
            $parts[] = self::part_descriptor($name, $blob);
        }

        return ['ok' => true, 'parts' => $parts];
    }

    /**
     * @return array<string, mixed>
     */
    public static function export_database(int $chunkBytes): array
    {
        global $wpdb;
        $dir = WWC_Agent_Migration::private_dir().'/parts';
        wp_mkdir_p($dir);
        $parts = [];
        $index = 0;
        $limit = max(WWC_Migration_Plan::CHUNK_MIN, $chunkBytes);
        foreach (self::importable_tables() as $base) {
            $table = $wpdb->prefix.$base;
            $createRow = $wpdb->get_row('SHOW CREATE TABLE '.self::ident($table), ARRAY_N);
            $create = is_array($createRow) ? (string) ($createRow[1] ?? '') : '';
            $slice = "WWCDB1\n".base64_encode($create)."\n";
            $sliceIndex = 0;
            $offset = 0;
            do {
                $rows = $wpdb->get_results('SELECT * FROM '.self::ident($table).' LIMIT 100 OFFSET '.$offset, ARRAY_A);
                if (! is_array($rows) || $rows === []) {
                    break;
                }
                foreach ($rows as $row) {
                    if ($base === 'options' && WWC_Migration_Rules::excludedOption((string) ($row['option_name'] ?? ''))) {
                        continue;
                    }
                    $line = wp_json_encode($row)."\n";
                    if (strlen($slice) > 80 && strlen($slice) + strlen($line) > $limit) {
                        $parts[] = self::store_db_part($dir, $base, $sliceIndex, $slice, $index);
                        $index++;
                        $sliceIndex++;
                        $slice = "WWCDB1\n-\n";
                    }
                    $slice .= $line;
                }
                $offset += count($rows);
            } while (count($rows) === 100);
            if ($slice !== "WWCDB1\n-\n") {
                $parts[] = self::store_db_part($dir, $base, $sliceIndex, $slice, $index);
                $index++;
            }
        }

        return ['ok' => true, 'parts' => $parts];
    }

    /**
     * @return array<string, mixed>
     */
    public static function verify(): array
    {
        global $wpdb;
        $runtime = WWC_Agent_Migration::runtime();
        $needles = array_values(array_filter([
            rtrim((string) ($runtime['clone_url'] ?? ''), '/'),
            (string) ($runtime['clone_path'] ?? ''),
        ]));
        $where = [];
        foreach (self::importable_tables() as $base) {
            $table = $wpdb->prefix.'wwcnew_'.$base;
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
            if ($exists !== $table) {
                continue;
            }
            $columns = $wpdb->get_results('SHOW COLUMNS FROM '.self::ident($table), ARRAY_A);
            $text = [];
            foreach ($columns ?: [] as $column) {
                $type = strtolower((string) ($column['Type'] ?? ''));
                if (preg_match('/char|text|json|blob/', $type)) {
                    $text[] = (string) $column['Field'];
                }
            }
            if ($text === [] || $needles === []) {
                continue;
            }
            $likes = [];
            $args = [];
            foreach ($text as $column) {
                foreach ($needles as $needle) {
                    if ($needle === '') {
                        continue;
                    }
                    $likes[] = self::ident($column).' LIKE %s';
                    $args[] = '%'.$wpdb->esc_like($needle).'%';
                }
            }
            if ($likes === []) {
                continue;
            }
            $sql = 'SELECT COUNT(*) FROM '.self::ident($table).' WHERE '.implode(' OR ', $likes);
            $found = (int) $wpdb->get_var($wpdb->prepare($sql, ...$args));
            if ($found > 0) {
                $where[] = $table.':'.$found;
            }
        }
        $staging = WP_CONTENT_DIR.'/.wwc-staging';
        if (is_dir($staging)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($staging, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (! $file->isFile() || ! preg_match('/\.(css|js|php|json)$/i', $file->getFilename())) {
                    continue;
                }
                $sample = (string) @file_get_contents($file->getPathname(), false, null, 0, 2000000);
                foreach ($needles as $needle) {
                    if ($needle !== '' && str_contains($sample, $needle)) {
                        $where[] = str_replace(WP_CONTENT_DIR, 'wp-content', $file->getPathname());
                        break;
                    }
                }
            }
        }

        return ['remnants' => count($where), 'where' => array_slice($where, 0, 20), 'tables' => count(self::importable_tables())];
    }

    /**
     * @return array<string, mixed>
     */
    public static function swap(): array
    {
        global $wpdb;
        $marker = WP_CONTENT_DIR.'/.wwc-old/SWAPPED';
        if (is_file($marker)) {
            return ['ok' => true, 'repeat' => true];
        }
        $tables = self::importable_tables();
        foreach ($tables as $base) {
            $old = $wpdb->prefix.'wwcold_'.$base;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $old)) === $old) {
                return ['ok' => false, 'error' => 'Alte Tabellen aus einem früheren Tausch liegen noch.'];
            }
        }
        $renames = [];
        foreach ($tables as $base) {
            $live = $wpdb->prefix.$base;
            $staged = $wpdb->prefix.'wwcnew_'.$base;
            $old = $wpdb->prefix.'wwcold_'.$base;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $staged)) !== $staged) {
                continue;
            }
            $renames[] = self::ident($live).' TO '.self::ident($old).', '.self::ident($staged).' TO '.self::ident($live);
        }
        if ($renames !== []) {
            $sql = 'RENAME TABLE '.implode(', ', $renames);
            $ok = $wpdb->query($sql);
            if ($ok === false) {
                self::copy_swap($tables);
            }
        }
        $folders = ['themes', 'plugins', 'uploads', 'mu-plugins', 'languages'];
        $moved = [];
        wp_mkdir_p(WP_CONTENT_DIR.'/.wwc-old');
        try {
            foreach ($folders as $folder) {
                $live = WP_CONTENT_DIR.'/'.$folder;
                $old = WP_CONTENT_DIR.'/.wwc-old/'.$folder;
                $staged = WP_CONTENT_DIR.'/.wwc-staging/'.$folder;
                if (! is_dir($staged)) {
                    continue;
                }
                if (is_dir($old)) {
                    throw new RuntimeException('Alter Ordner existiert schon: '.$folder);
                }
                if (is_dir($live) && ! @rename($live, $old)) {
                    throw new RuntimeException('Ordner ließ sich nicht beiseitelegen: '.$folder);
                }
                $moved[] = $folder;
                if (! @rename($staged, $live)) {
                    throw new RuntimeException('Ordner ließ sich nicht einsetzen: '.$folder);
                }
            }
        } catch (Throwable $e) {
            foreach (array_reverse($moved) as $folder) {
                $live = WP_CONTENT_DIR.'/'.$folder;
                $old = WP_CONTENT_DIR.'/.wwc-old/'.$folder;
                if (is_dir($live) && ! is_dir(WP_CONTENT_DIR.'/.wwc-staging/'.$folder)) {
                    @rename($live, WP_CONTENT_DIR.'/.wwc-staging/'.$folder);
                }
                if (is_dir($old) && ! is_dir($live)) {
                    @rename($old, $live);
                }
            }
            if ($renames !== []) {
                self::rollback(true);
            }

            return ['ok' => false, 'error' => $e->getMessage()];
        }
        wp_mkdir_p(dirname($marker));
        file_put_contents($marker, gmdate('c'));
        WWC_Agent_Migration::save_state([
            'status' => 'switched',
            'switched_at' => time(),
            'admin_user_id' => self::first_admin_id(),
        ]);
        WWC_Agent_Migration::local_audit('switched', 'wp-admin', 'Getauscht');

        return ['ok' => true];
    }

    /**
     * @return array<string, mixed>
     */
    public static function test_and_finish(bool $fromAdmin): array
    {
        if (! is_file(WP_CONTENT_DIR.'/.wwc-old/SWAPPED')) {
            return ['ok' => false, 'error' => 'Es gibt keinen abgeschlossenen Tausch.'];
        }
        WWC_Agent_Migration::lift_maintenance('tests');
        $tests = self::run_tests();
        if ($tests['failed'] !== []) {
            $rolled = self::rollback(true);
            WWC_Agent_Migration::portal('/migrations/auto-rollback', [
                'migration_id' => (string) (WWC_Agent_Migration::runtime()['id'] ?? ''),
                'failed_tests' => $tests['failed'],
                'rolled_back' => ! empty($rolled['ok']),
            ]);

            return ['ok' => false, 'status' => 'failed', 'rolled_back' => ! empty($rolled['ok']), 'failed_tests' => $tests['failed'], 'migration_id' => (string) (WWC_Agent_Migration::runtime()['id'] ?? '')];
        }
        $finish = self::finish();

        return ['ok' => ! empty($finish['ok']), 'status' => 'completed', 'finished' => true, 'tests' => $tests['passed'], 'migration_id' => (string) (WWC_Agent_Migration::runtime()['id'] ?? ''), 'from_admin' => $fromAdmin];
    }

    /**
     * @return array<string, mixed>
     */
    public static function finish(): array
    {
        global $wpdb;
        update_option('blog_public', '1');
        $file = ABSPATH.'.maintenance';
        if (is_file($file)) {
            @unlink($file);
        }
        WWC_Agent_Migration::save_state([
            'status' => 'completed',
            'maintenance' => false,
            'cleanup_after' => time() + (max(1, (int) (WWC_Agent_Migration::runtime()['settings']['rollback_days'] ?? 14)) * DAY_IN_SECONDS),
        ]);
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
        $like = $wpdb->esc_like('_transient_').'%';
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $like, $wpdb->esc_like('_site_transient_').'%'));
        WWC_Agent_Migration::signed_post('unfreeze', []);
        WWC_Agent_Migration::local_audit('completed', 'agent', 'Wartung beendet');
        $result = WWC_Agent_Migration::portal('/migrations/tested', [
            'migration_id' => (string) (WWC_Agent_Migration::runtime()['id'] ?? ''),
            'summary' => ['finished' => true],
        ]);

        return ['ok' => ! is_wp_error($result), 'status' => 'completed'];
    }

    /**
     * @return array<string, mixed>
     */
    public static function rollback(bool $emergency): array
    {
        global $wpdb;
        $tables = self::importable_tables();
        $hasOld = false;
        foreach ($tables as $base) {
            $old = $wpdb->prefix.'wwcold_'.$base;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $old)) === $old) {
                $hasOld = true;
                break;
            }
        }
        foreach (['themes', 'plugins', 'uploads', 'mu-plugins', 'languages'] as $folder) {
            if (is_dir(WP_CONTENT_DIR.'/.wwc-old/'.$folder)) {
                $hasOld = true;
            }
        }
        if (! $hasOld) {
            return ['ok' => true, 'repeat' => true];
        }
        $clauses = [];
        foreach ($tables as $base) {
            $live = $wpdb->prefix.$base;
            $old = $wpdb->prefix.'wwcold_'.$base;
            $staged = $wpdb->prefix.'wwcnew_'.$base;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $old)) !== $old) {
                continue;
            }
            $clauses[] = self::ident($live).' TO '.self::ident($staged).', '.self::ident($old).' TO '.self::ident($live);
        }
        if ($clauses !== [] && $wpdb->query('RENAME TABLE '.implode(', ', $clauses)) === false) {
            return ['ok' => false, 'error' => 'Tabellen ließen sich nicht zurückbenennen.'];
        }
        foreach (['themes', 'plugins', 'uploads', 'mu-plugins', 'languages'] as $folder) {
            $live = WP_CONTENT_DIR.'/'.$folder;
            $old = WP_CONTENT_DIR.'/.wwc-old/'.$folder;
            $staged = WP_CONTENT_DIR.'/.wwc-staging/'.$folder;
            if (! is_dir($old)) {
                continue;
            }
            if (is_dir($live)) {
                wp_mkdir_p(WP_CONTENT_DIR.'/.wwc-staging');
                @rename($live, $staged);
            }
            @rename($old, $live);
        }
        $marker = WP_CONTENT_DIR.'/.wwc-old/SWAPPED';
        if (is_file($marker)) {
            @unlink($marker);
        }
        WWC_Agent_Migration::save_state(['status' => 'failed', 'maintenance' => false]);
        WWC_Agent_Migration::local_audit('rolled_back', $emergency ? 'emergency' : 'wp-admin', 'Zurückgesetzt');

        return ['ok' => true];
    }

    /**
     * @return array<string, mixed>
     */
    public static function abort(): array
    {
        $state = WWC_Agent_Migration::state();
        if (! WWC_Migration_Rules::beforeSwitch((string) ($state['status'] ?? 'paired'))) {
            return ['ok' => false, 'error' => 'Nach dem Wechsel bitte die Rücknahme verwenden.'];
        }
        self::fail_before_switch('Abgebrochen');

        return ['ok' => true, 'status' => 'failed', 'outcome' => 'aborted', 'migration_id' => (string) (WWC_Agent_Migration::runtime()['id'] ?? ''), 'steps' => []];
    }

    public static function cleanup_old(): void
    {
        global $wpdb;
        foreach (self::importable_tables() as $base) {
            $old = $wpdb->prefix.'wwcold_'.$base;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $old)) === $old) {
                $wpdb->query('DROP TABLE '.self::ident($old));
            }
        }
        self::rrmdir(WP_CONTENT_DIR.'/.wwc-old');
        self::rrmdir(WP_CONTENT_DIR.'/.wwc-staging');
    }

    /**
     * @return array{passed:list<string>,failed:list<string>}
     */
    public static function run_tests(): array
    {
        $passed = [];
        $failed = [];
        $check = static function (string $name, bool $ok) use (&$passed, &$failed): void {
            if ($ok) {
                $passed[] = $name;
            } else {
                $failed[] = $name;
            }
        };
        $home = home_url('/');
        $site = get_option('siteurl');
        $check('siteurl', is_string($site) && str_starts_with(rtrim((string) $site, '/'), rtrim((string) (WWC_Agent_Migration::runtime()['target_url'] ?? $home), '/')));
        $check('home', rtrim((string) get_option('home'), '/') === rtrim((string) get_option('siteurl'), '/'));
        $check('blog_public', (string) get_option('blog_public') === '1');
        $adminId = (int) (WWC_Agent_Migration::state()['admin_user_id'] ?? 0);
        $check('admin', $adminId > 0 && get_userdata($adminId) instanceof WP_User);
        $front = wp_remote_get($home, ['timeout' => 20, 'redirection' => 3]);
        $check('homepage', ! is_wp_error($front) && (int) wp_remote_retrieve_response_code($front) === 200);
        $body = is_wp_error($front) ? '' : (string) wp_remote_retrieve_body($front);
        $clone = rtrim((string) (WWC_Agent_Migration::runtime()['clone_url'] ?? ''), '/');
        $path = (string) (WWC_Agent_Migration::runtime()['clone_path'] ?? '');
        $check('no_clone_url', $clone === '' || ! str_contains($body, $clone));
        $check('no_clone_path', $path === '' || $path === '/' || ! str_contains($body, $path));
        $login = wp_remote_get(wp_login_url(), ['timeout' => 15]);
        $check('login', ! is_wp_error($login) && (int) wp_remote_retrieve_response_code($login) < 500);
        $check('agent', WWC_Agent_Config::is_paired());

        return ['passed' => $passed, 'failed' => $failed];
    }

    /**
     * @return array{changes:int}
     */
    public static function changes_since_switch(): array
    {
        global $wpdb;
        $started = (int) (WWC_Agent_Migration::state()['switched_at'] ?? 0);
        if ($started <= 0) {
            return ['changes' => 0];
        }
        $stamp = gmdate('Y-m-d H:i:s', $started);
        $posts = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_modified_gmt > %s", $stamp));

        return ['changes' => $posts];
    }

    private static function fail_before_switch(string $error): void
    {
        global $wpdb;
        foreach (self::importable_tables() as $base) {
            foreach (['wwcnew_', 'wwcchk_'] as $marker) {
                $table = $wpdb->prefix.$marker.$base;
                if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
                    $wpdb->query('DROP TABLE '.self::ident($table));
                }
            }
        }
        self::rrmdir(WP_CONTENT_DIR.'/.wwc-staging');
        WWC_Agent_Migration::lift_maintenance('abort');
        WWC_Agent_Migration::signed_post('unfreeze', []);
        WWC_Agent_Migration::save_state(['status' => 'failed', 'maintenance' => false]);
        WWC_Agent_Migration::local_audit('failed', 'agent', $error);
    }

    private static function verify_dump(string $dump, int $expectedTables): bool
    {
        global $wpdb;
        $handle = fopen($dump, 'rb');
        if ($handle === false) {
            return false;
        }
        $created = 0;
        $table = '';
        while (($line = fgets($handle)) !== false) {
            if (str_starts_with($line, '-- TABLE ')) {
                $table = trim(substr($line, 9));
                continue;
            }
            if (str_starts_with($line, '-- CREATE ') && $table !== '') {
                $sql = base64_decode(trim(substr($line, 10)), true);
                if (! is_string($sql)) {
                    fclose($handle);

                    return false;
                }
                $target = $wpdb->prefix.'wwcchk_'.(str_starts_with($table, $wpdb->prefix) ? substr($table, strlen($wpdb->prefix)) : $table);
                $rewritten = preg_replace('/^CREATE TABLE `[^`]+`/', 'CREATE TABLE '.self::ident($target), $sql, 1);
                $wpdb->query('DROP TABLE IF EXISTS '.self::ident($target));
                if ($wpdb->query((string) $rewritten) === false) {
                    fclose($handle);

                    return false;
                }
                $created++;
                $table = '';
            }
        }
        fclose($handle);
        foreach (self::all_tables() as $existing) {
            if (str_contains($existing, 'wwcchk_')) {
                $wpdb->query('DROP TABLE '.self::ident($existing));
            }
        }

        return $created === $expectedTables && hash_file('sha256', $dump) !== false;
    }

    private static function archive_content(string $target): void
    {
        @set_time_limit(0);
        if (function_exists('exec')) {
            $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
            if (! in_array('exec', $disabled, true)) {
                $root = dirname(WP_CONTENT_DIR);
                $tar = $target.'.tar';
                $cmd = 'tar -cf '.escapeshellarg($tar)
                    .' -C '.escapeshellarg($root)
                    .' --exclude=wp-content/cache --exclude=wp-content/wwc-staging --exclude=wp-content/wwc-backups --exclude=wp-content/upgrade'
                    .' wp-content/themes wp-content/plugins wp-content/uploads wp-content/mu-plugins wp-content/languages';
                $code = 1;
                @exec($cmd, $unused, $code);
                if ($code === 0 && is_file($tar) && (int) filesize($tar) > 0) {
                    return;
                }
            }
        }
        if (! class_exists(ZipArchive::class)) {
            file_put_contents($target.'.manifest', 'zip-missing');

            return;
        }
        $zip = new ZipArchive;
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return;
        }
        $root = WP_CONTENT_DIR;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->isLink()) {
                continue;
            }
            $relative = 'wp-content/'.ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');
            if (WWC_Migration_Rules::safeRelative($relative) === null || str_contains($relative, '/.wwc-')) {
                continue;
            }
            if (preg_match('#/wwc-(staging|backups)(/|$)#', $relative) || WWC_Migration_Rules::excludedRelative($relative)) {
                continue;
            }
            $zip->addFile($file->getPathname(), $relative);
        }
        $zip->close();
    }

    private static function write_recovery(string $dir): void
    {
        global $wpdb;
        $template = dirname(__DIR__).'/recovery/wwc-migration-recover.php';
        if (is_file($template)) {
            @copy($template, $dir.'/wwc-migration-recover.php');
        }
        $tables = [];
        foreach (self::importable_tables() as $base) {
            $tables[] = $base;
        }
        file_put_contents($dir.'/state.json', (string) wp_json_encode([
            'prefix' => $wpdb->prefix,
            'tables' => $tables,
            'folders' => ['themes', 'plugins', 'uploads', 'mu-plugins', 'languages'],
            'content_dir' => WP_CONTENT_DIR,
            'wp_config' => ABSPATH.'wp-config.php',
        ]));
    }

    /**
     * @param  list<int>  $knownUsers
     * @return list<int>
     */
    private static function import_slice(string $path, string $bytes, array $knownUsers, int $adminId): array
    {
        global $wpdb;
        if (! preg_match('#wp-content/\\.wwc-db/([a-z0-9_]+)#', $path, $match)) {
            throw new RuntimeException('Datenbankteil ohne Tabelle.');
        }
        $base = $match[1];
        if (! WWC_Migration_Rules::importTable($base)) {
            throw new RuntimeException('Tabelle ist nicht für den Umzug freigegeben.');
        }
        $lines = preg_split("/\n/", $bytes) ?: [];
        if (($lines[0] ?? '') !== 'WWCDB1') {
            throw new RuntimeException('Datenbankteil ungültig.');
        }
        $target = $wpdb->prefix.'wwcnew_'.$base;
        $create = base64_decode((string) ($lines[1] ?? ''), true);
        if (is_string($create) && $create !== '' && str_starts_with($create, 'CREATE')) {
            $sql = preg_replace('/^CREATE TABLE `[^`]+`/', 'CREATE TABLE '.self::ident($target), $create, 1);
            $wpdb->query('DROP TABLE IF EXISTS '.self::ident($target));
            if ($wpdb->query((string) $sql) === false) {
                throw new RuntimeException('Zieltabelle ließ sich nicht anlegen.');
            }
        }
        $mapped = [];
        foreach (array_slice($lines, 2) as $line) {
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (! is_array($row)) {
                continue;
            }
            if ($base === 'posts' && isset($row['post_author']) && ! in_array((int) $row['post_author'], $knownUsers, true)) {
                $mapped[] = (int) $row['post_author'];
                $row['post_author'] = $adminId;
            }
            $wpdb->insert($target, $row);
        }

        return $mapped;
    }

    /**
     * @param  list<string>  $preserve
     */
    private static function apply_preserved(array $preserve): void
    {
        global $wpdb;
        $keys = array_values(array_unique(array_merge(WWC_Migration_Rules::defaultPreservedKeys(), $preserve)));
        $target = $wpdb->prefix.'wwcnew_options';
        foreach ($keys as $key) {
            if (! preg_match('/^[A-Za-z0-9_]+$/', $key)) {
                continue;
            }
            $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key));
            if ($value === null) {
                continue;
            }
            $exists = $wpdb->get_var($wpdb->prepare('SELECT option_id FROM '.self::ident($target).' WHERE option_name = %s', $key));
            if ($exists) {
                $wpdb->update($target, ['option_value' => $value], ['option_name' => $key]);
            } else {
                $wpdb->insert($target, ['option_name' => $key, 'option_value' => $value, 'autoload' => 'yes']);
            }
        }
    }

    private static function rewrite_staged(string $staging): void
    {
        global $wpdb;
        $runtime = WWC_Agent_Migration::runtime();
        $map = [
            'clone_url' => (string) ($runtime['clone_url'] ?? ''),
            'live_url' => (string) ($runtime['target_url'] ?? home_url()),
            'clone_path' => (string) ($runtime['clone_path'] ?? ''),
            'live_path' => (string) (wp_parse_url(home_url(), PHP_URL_PATH) ?: ''),
        ];
        foreach (self::importable_tables() as $base) {
            $table = $wpdb->prefix.'wwcnew_'.$base;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
                continue;
            }
            $columns = $wpdb->get_results('SHOW COLUMNS FROM '.self::ident($table), ARRAY_A);
            $text = [];
            $primary = '';
            foreach ($columns ?: [] as $column) {
                $field = (string) ($column['Field'] ?? '');
                if (($column['Key'] ?? '') === 'PRI' && $primary === '') {
                    $primary = $field;
                }
                if (preg_match('/char|text|json/', strtolower((string) ($column['Type'] ?? '')))) {
                    $text[] = $field;
                }
            }
            if ($primary === '' || $text === []) {
                continue;
            }
            $offset = 0;
            do {
                $select = array_merge([$primary], $text);
                $sql = 'SELECT '.implode(', ', array_map([self::class, 'ident'], $select)).' FROM '.self::ident($table).' LIMIT 100 OFFSET '.$offset;
                $rows = $wpdb->get_results($sql, ARRAY_A);
                if (! is_array($rows) || $rows === []) {
                    break;
                }
                foreach ($rows as $row) {
                    $changed = [];
                    foreach ($text as $column) {
                        $current = (string) ($row[$column] ?? '');
                        $next = WWC_Migration_Rewrite::rewrite($current, $map);
                        if ($next !== $current) {
                            $changed[$column] = $next;
                        }
                    }
                    if ($changed !== []) {
                        $wpdb->update($table, $changed, [$primary => $row[$primary]]);
                    }
                }
                $offset += count($rows);
            } while (count($rows) === 100);
        }
        if (! is_dir($staging)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($staging, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file->isFile() || is_link($file->getPathname())) {
                continue;
            }
            $name = str_replace('\\', '/', $file->getPathname());
            $relevant = str_contains($name, '/themes/') || str_contains($name, '/plugins/') || str_ends_with($name, '/uploads/js_composer/custom.css');
            if (! $relevant || ! preg_match('/\.(css|js)$/i', $name)) {
                continue;
            }
            $raw = (string) file_get_contents($name);
            $next = WWC_Migration_Rewrite::rewritePlain($raw, WWC_Migration_Rewrite::pairs($map));
            if ($next !== $raw) {
                file_put_contents($name, $next);
            }
        }
    }

    /**
     * @param  list<string>  $tables
     */
    private static function copy_swap(array $tables): void
    {
        global $wpdb;
        foreach ($tables as $base) {
            $live = $wpdb->prefix.$base;
            $staged = $wpdb->prefix.'wwcnew_'.$base;
            $old = $wpdb->prefix.'wwcold_'.$base;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $staged)) !== $staged) {
                continue;
            }
            $wpdb->query('CREATE TABLE '.self::ident($old).' LIKE '.self::ident($live));
            $wpdb->query('INSERT INTO '.self::ident($old).' SELECT * FROM '.self::ident($live));
            $wpdb->query('DROP TABLE '.self::ident($live));
            $wpdb->query('CREATE TABLE '.self::ident($live).' LIKE '.self::ident($staged));
            $wpdb->query('INSERT INTO '.self::ident($live).' SELECT * FROM '.self::ident($staged));
            $wpdb->query('DROP TABLE '.self::ident($staged));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function store_db_part(string $dir, string $base, int $sliceIndex, string $slice, int $index): array
    {
        $safe = WWC_Migration_Rules::safeRelative('wp-content/.wwc-db/'.$base.'-'.$sliceIndex.'.jsonl');
        if ($safe === null) {
            throw new RuntimeException('Datenbankpfad ungültig.');
        }
        $blob = WWC_Migration_Plan::encodePart([['path' => $safe, 'bytes' => $slice]]);
        $name = 'db-'.$index.'.part';
        file_put_contents($dir.'/'.$name, $blob);

        return self::part_descriptor($name, $blob);
    }

    /**
     * @return array{name:string,sha256:string,bytes:int,url:string}
     */
    private static function part_descriptor(string $name, string $blob): array
    {
        $runtime = WWC_Agent_Migration::runtime();
        $expires = time() + 900;
        $signature = WWC_Migration_Plan::signPart((string) ($runtime['id'] ?? ''), $name, $expires, (string) ($runtime['secret'] ?? ''));
        $url = rtrim((string) ($runtime['clone_url'] ?? home_url()), '/').'/wp-json/wwc/v1/migration/part?migration='.rawurlencode((string) ($runtime['id'] ?? '')).'&part='.rawurlencode($name).'&expires='.$expires.'&signature='.$signature;

        return [
            'name' => $name,
            'sha256' => hash('sha256', $blob),
            'bytes' => strlen($blob),
            'url' => $url,
        ];
    }

    private static function download(string $url): string
    {
        if (! str_starts_with($url, 'https://')) {
            throw new RuntimeException('Paket ohne HTTPS.');
        }
        $response = wp_remote_get($url, ['timeout' => 90]);
        if (is_wp_error($response)) {
            throw new RuntimeException($response->get_error_message());
        }
        if ((int) wp_remote_retrieve_response_code($response) !== 200) {
            throw new RuntimeException('Paket nicht ladbar.');
        }

        return (string) wp_remote_retrieve_body($response);
    }

    private static function live_path(string $relative): ?string
    {
        $safe = WWC_Migration_Rules::safeRelative($relative);
        if ($safe === null) {
            return null;
        }

        return WP_CONTENT_DIR.'/'.substr($safe, strlen('wp-content/'));
    }

    /**
     * @return list<string>
     */
    /**
     * @return list<string>
     */
    private static function backup_tables(): array
    {
        global $wpdb;
        $tables = [];
        foreach (self::all_tables() as $table) {
            if (! str_starts_with($table, $wpdb->prefix)) {
                continue;
            }
            $base = substr($table, strlen($wpdb->prefix));
            if (str_starts_with($base, 'wwcnew_') || str_starts_with($base, 'wwcold_') || str_starts_with($base, 'wwcchk_')) {
                continue;
            }
            if (preg_match('/^(wf|wordfence|actionscheduler|aiowps|litespeed|wc_session|statistics)/i', $base)
                || preg_match('/(_log|_logs|_sessions)$/i', $base)) {
                continue;
            }
            $tables[] = $table;
        }

        return $tables;
    }

    /**
     * @return list<string>
     */
    private static function all_tables(): array
    {
        global $wpdb;
        $rows = $wpdb->get_col('SHOW TABLES');
        $tables = [];
        foreach ($rows ?: [] as $row) {
            $name = (string) $row;
            if (preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                $tables[] = $name;
            }
        }

        return $tables;
    }

    /**
     * @return list<string>
     */
    private static function importable_tables(): array
    {
        global $wpdb;
        $tables = [];
        foreach (self::all_tables() as $table) {
            if (! str_starts_with($table, $wpdb->prefix)) {
                continue;
            }
            $base = substr($table, strlen($wpdb->prefix));
            if (str_starts_with($base, 'wwcnew_') || str_starts_with($base, 'wwcold_') || str_starts_with($base, 'wwcchk_')) {
                continue;
            }
            if (WWC_Migration_Rules::importTable($base)) {
                $tables[] = $base;
            }
        }

        return $tables;
    }

    private static function ident(string $name): string
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new RuntimeException('Ungültiger Bezeichner.');
        }

        return '`'.$name.'`';
    }

    private static function first_admin_id(): int
    {
        $users = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
        $first = $users[0] ?? 0;

        return (int) $first;
    }

    private static function rrmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($dir);
    }
}
