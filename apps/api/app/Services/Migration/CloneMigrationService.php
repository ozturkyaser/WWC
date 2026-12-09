<?php

namespace App\Services\Migration;

use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteMigration;
use App\Models\User;
use App\Services\AgentDispatcher;
use App\Services\AuditLogger;
use App\Services\DevCloneService;
use RuntimeException;

/**
 * Steuert den Klon→Live-Tausch. Der Server bewegt keine Daten:
 * der Live-Agent zieht, und der Tabellentausch startet nur nach der
 * wp-admin-Freigabe auf der Live-Site.
 */
final class CloneMigrationService
{
    public function __construct(
        private AgentDispatcher $dispatcher,
        private MigrationProbe $probe,
        private MigrationSourceInstaller $installer,
        private DevCloneService $clones,
    ) {
        MigrationLibrary::load();
    }

    /**
     * @return list<array{name:string,description:string,input:array<string,string>}>
     */
    public function catalog(): array
    {
        $guard = \WWC_Migration_Rules::AI_GUARD;

        return [
            [
                'name' => 'wwc_migration_status',
                'description' => 'Zustand des Umzugs, Ergebnis des letzten Schritts und offene Freigabe. '.$guard,
                'input' => ['site_id' => 'uuid'],
            ],
            [
                'name' => 'wwc_migration_pair',
                'description' => 'Erzeugt einen einmaligen Code. Die Kopplung endet erst, wenn der Code im wp-admin der Live-Site eingegeben wird. '.$guard,
                'input' => ['site_id' => 'uuid'],
            ],
            [
                'name' => 'wwc_migration_preflight',
                'description' => 'Vorprüfung ohne Schreibzugriff: Profile, Differenz, Transferplan. '.$guard,
                'input' => ['site_id' => 'uuid'],
            ],
            [
                'name' => 'wwc_migration_prepare',
                'description' => 'Führt Einfrieren, Sicherung, Vorbereitung und Prüfung nacheinander aus. Live-Inhalte bleiben bis zur Freigabe unangetastet. '.$guard,
                'input' => ['site_id' => 'uuid'],
            ],
            [
                'name' => 'wwc_migration_request_switch',
                'description' => 'Legt nur die Freigabe an und liefert die Adresse des wp-admin-Dialogs. Der Wechsel selbst ist hier nicht auslösbar. '.$guard,
                'input' => ['site_id' => 'uuid'],
            ],
            [
                'name' => 'wwc_migration_abort',
                'description' => 'Bricht vor dem Wechsel ab, räumt die Vorbereitung ab und beendet den Wartungsmodus. '.$guard,
                'input' => ['site_id' => 'uuid'],
            ],
            [
                'name' => 'wwc_migration_rollback',
                'description' => 'Fordert die Rücknahme an. Außer bei einem fehlgeschlagenen automatischen Test braucht es die Bestätigung im wp-admin. '.$guard,
                'input' => ['site_id' => 'uuid'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function status(Site $site): array
    {
        $migration = $this->latest($site);
        if (! $migration) {
            return ['status' => 'none', 'message' => 'Kein Umzug angelegt.'];
        }
        $this->expireApproval($migration);

        return $this->shortStatus($migration->fresh() ?? $migration);
    }

    /**
     * @return array<string, mixed>
     */
    public function portal(Site $site): array
    {
        $migration = $this->latest($site);
        if (! $migration) {
            return ['status' => 'none', 'preserve' => \WWC_Migration_Rules::defaultPreservedKeys()];
        }
        $this->expireApproval($migration);
        $migration = $migration->fresh() ?? $migration;
        $short = $this->shortStatus($migration);
        $report = \WWC_Migration_Rules::redact(is_array($migration->report) ? $migration->report : []);

        return $short + [
            'preserve' => $migration->preserve ?? \WWC_Migration_Rules::defaultPreservedKeys(),
            'settings' => $this->settings($migration),
            'report' => $report,
            'target_url' => $migration->target_url,
            'source_url' => $migration->source_url,
            'audit' => $migration->audit ?? [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function pair(Site $site, ?User $user = null): array
    {
        if (! $site->getHmacSecret()) {
            throw new RuntimeException('Live-Site ist nicht gekoppelt. Zuerst den WWC-Agenten verbinden.');
        }
        if (! $this->clones->isReady($site)) {
            throw new RuntimeException('Die isolierte Kopie ist nicht bereit.');
        }
        $version = (string) ($site->agent_version ?: '0.0.0');
        if (version_compare($version, \WWC_Migration_Rules::MIN_AGENT, '<')) {
            throw new RuntimeException('Der Live-Agent muss mindestens Version '.\WWC_Migration_Rules::MIN_AGENT.' sein.');
        }
        $pending = SiteMigration::query()
            ->where('site_id', $site->id)
            ->where(function ($query): void {
                $query->where('status', 'pairing')
                    ->orWhere(function ($inner): void {
                        $inner->where('status', 'paired')->whereNotNull('error');
                    });
            })
            ->latest()
            ->first();
        if (! $pending && $this->locking($site)) {
            throw new RuntimeException('Für diese Site läuft bereits ein Umzug oder die Rücknahmefrist ist noch offen.');
        }

        $source = rtrim((string) (($site->dev_clone['url'] ?? '')), '/');
        $target = rtrim((string) $site->url, '/');
        if (! preg_match('#^https://#i', $source) || ! preg_match('#^https://#i', $target)) {
            throw new RuntimeException('Klon und Live-Site brauchen eine HTTPS-Adresse.');
        }

        $code = $this->makeCode();
        $attributes = [
            'organization_id' => $site->organization_id,
            'site_id' => $site->id,
            'status' => 'pairing',
            'approval_status' => 'none',
            'source_url' => $source,
            'source_path' => (string) (parse_url($source, PHP_URL_PATH) ?: ''),
            'target_url' => $target,
            'preserve' => \WWC_Migration_Rules::defaultPreservedKeys(),
            'settings' => ['rollback_days' => 14, 'maintenance_minutes' => 60],
            'pair_code_hash' => hash('sha256', $this->normalizeCode($code)),
            'pair_code_expires_at' => now()->addMinutes(10),
            'pair_secret_encrypted' => null,
            'error' => null,
        ];
        $migration = $pending ?? new SiteMigration;
        $migration->fill($attributes);
        $migration->save();
        $this->audit($migration, 'pairing', $this->actor($user), 'Code erzeugt');

        return [
            'migration_id' => $migration->id,
            'status' => 'pairing',
            'code' => $code,
            'expires_at' => $migration->pair_code_expires_at?->toIso8601String(),
            'source_url' => $source,
            'message' => 'Code im wp-admin der Live-Site unter Einstellungen → WWC Umzug eintragen. Er gilt 10 Minuten.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function completePair(Site $site, string $code): array
    {
        $normalized = $this->normalizeCode($code);
        $typed = strtoupper(trim($code));
        $migration = SiteMigration::query()
            ->where('site_id', $site->id)
            ->whereIn('status', ['pairing', 'failed'])
            ->whereIn('pair_code_hash', array_values(array_unique([
                hash('sha256', $normalized),
                hash('sha256', $typed),
            ])))
            ->latest()
            ->first();
        if (! $migration || ! $migration->pair_code_expires_at || $migration->pair_code_expires_at->isPast()) {
            throw new RuntimeException('Der Code ist ungültig oder abgelaufen.');
        }
        if ($migration->status === 'failed') {
            $migration->status = 'pairing';
            $migration->outcome = null;
            $migration->error = null;
            $migration->pair_code_expires_at = now()->addMinutes(20);
            $migration->save();
        }

        $secret = bin2hex(random_bytes(32));
        $runtime = [
            'id' => $migration->id,
            'site_id' => $site->id,
            'role' => 'source',
            'secret' => $secret,
            'clone_url' => $migration->source_url,
            'clone_path' => $migration->source_path,
            'target_url' => $migration->target_url,
        ];
        try {
            $this->installer->install($site, $runtime);
        } catch (\Throwable $e) {
            $detail = mb_substr(trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? ''), 0, 220);
            $migration->status = 'pairing';
            $migration->pair_secret_encrypted = null;
            $migration->error = 'Klon konnte nicht als Quelle eingerichtet werden. '.$detail;
            $migration->save();
            throw new RuntimeException($migration->error, 0, $e);
        }

        $migration->setPairSecret($secret);
        $migration->pair_code_hash = null;
        $migration->pair_code_expires_at = null;
        $migration->status = 'paired';
        $migration->error = null;
        $migration->save();

        $this->audit($migration, 'paired', 'live-admin', 'Beide Seiten gekoppelt');

        return [
            'ok' => true,
            'migration_id' => $migration->id,
            'status' => 'paired',
            'secret' => $secret,
            'clone_url' => $migration->source_url,
            'clone_path' => $migration->source_path,
            'target_url' => $migration->target_url,
            'preserve' => $migration->preserve ?? [],
            'settings' => $this->settings($migration),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function preflight(Site $site, ?User $user = null): array
    {
        $migration = $this->requireStatus($site, ['paired', 'preflight_ok']);
        $secret = $migration->pairSecret();
        if (! $secret || ! $migration->source_url) {
            throw new RuntimeException('Die Kopplung ist unvollständig.');
        }

        $since = (string) (($site->dev_clone['built_at'] ?? '') ?: '');
        $live = $this->probe->live($site, 'migration_profile', ['since' => $since]);
        $liveFiles = $this->probe->live($site, 'migration_inventory');
        $clone = $this->probe->clone($migration->source_url, $secret, $migration->id, 'profile');
        $cloneFiles = $this->probe->clone($migration->source_url, $secret, $migration->id, 'inventory');

        $diff = \WWC_Migration_Plan::diff(
            $this->filesOf($cloneFiles),
            $this->filesOf($liveFiles)
        );
        $authors = $this->authorDrift(
            is_array($clone['authors'] ?? null) ? $clone['authors'] : [],
            is_array($live['authors'] ?? null) ? $live['authors'] : []
        );
        $disk = [
            'free_bytes' => (int) ($live['disk']['free_bytes'] ?? 0),
            'backup_bytes' => (int) ($live['db_bytes'] ?? 0) + (int) ($live['content_bytes'] ?? 0),
            'staging_bytes' => (int) $diff['pull_bytes'] + (int) $diff['local_bytes'] + (int) ($clone['db_bytes'] ?? 0),
            'pull_bytes' => (int) $diff['pull_bytes'],
            'local_bytes' => (int) $diff['local_bytes'],
        ];
        $evaluation = \WWC_Migration_Rules::evaluate($clone, $live, $disk, [
            'authors' => $authors,
            'changed_posts' => is_array($live['changed_since'] ?? null) ? array_slice($live['changed_since'], 0, 50) : [],
        ]);
        $evaluation['diff'] = [
            'pull_count' => $diff['pull_count'],
            'pull_bytes' => $diff['pull_bytes'],
            'local_count' => $diff['local_count'],
            'local_bytes' => $diff['local_bytes'],
            'skipped_count' => $diff['skipped_count'],
            'excluded_count' => $diff['excluded_count'],
            'live_only_count' => $diff['live_only_count'],
        ];
        $evaluation['preserve'] = $migration->preserve ?? \WWC_Migration_Rules::defaultPreservedKeys();

        $previousWarnings = json_encode($migration->report['warnings'] ?? []);
        $migration->report = \WWC_Migration_Rules::redact($evaluation);
        if (json_encode($evaluation['warnings']) !== $previousWarnings) {
            $migration->warnings_acknowledged_at = null;
        }
        if ($evaluation['blockers'] !== []) {
            $migration->status = 'paired';
            $migration->error = (string) $evaluation['blockers'][0];
        } elseif ($evaluation['warnings'] === [] || $migration->warnings_acknowledged_at) {
            $migration->status = 'preflight_ok';
            $migration->error = null;
        } else {
            $migration->status = 'paired';
            $migration->error = null;
        }
        $migration->save();
        $this->audit($migration, 'preflight', $this->actor($user), $migration->status === 'preflight_ok' ? 'ohne Sperre' : 'Sperre oder Warnung', [
            'pull_count' => $diff['pull_count'],
            'blockers' => count($evaluation['blockers']),
        ]);

        return $this->shortStatus($migration);
    }

    /**
     * @return array<string, mixed>
     */
    public function acknowledge(Site $site, ?User $user = null): array
    {
        $migration = $this->requireStatus($site, ['paired', 'preflight_ok']);
        $blockers = $migration->report['blockers'] ?? [];
        if (is_array($blockers) && $blockers !== []) {
            throw new RuntimeException('Sperrende Befunde müssen zuerst behoben werden.');
        }
        $migration->warnings_acknowledged_at = now();
        $migration->status = 'preflight_ok';
        $migration->error = null;
        $migration->save();
        $this->audit($migration, 'preflight_ok', $this->actor($user), 'Warnungen bestätigt');

        return $this->shortStatus($migration);
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public function updatePreserve(Site $site, array $keys, ?User $user = null): array
    {
        $migration = $this->requireStatus($site, ['pairing', 'paired', 'preflight_ok']);
        $clean = [];
        foreach ($keys as $key) {
            $key = trim((string) $key);
            if ($key !== '' && preg_match('/^[A-Za-z0-9_]+$/', $key)) {
                $clean[] = $key;
            }
        }
        $clean = array_values(array_unique(array_merge(\WWC_Migration_Rules::defaultPreservedKeys(), $clean)));
        $migration->preserve = $clean;
        $migration->save();
        $this->audit($migration, 'preserve', $this->actor($user), count($clean).' Schlüssel');

        return $this->portal($site);
    }

    /**
     * @param  array{rollback_days?:int,maintenance_minutes?:int}  $settings
     * @return array<string, mixed>
     */
    public function updateSettings(Site $site, array $settings, ?User $user = null): array
    {
        $migration = $this->requireStatus($site, ['pairing', 'paired', 'preflight_ok']);
        $current = $this->settings($migration);
        if (isset($settings['rollback_days'])) {
            $current['rollback_days'] = max(1, min(90, (int) $settings['rollback_days']));
        }
        if (isset($settings['maintenance_minutes'])) {
            $current['maintenance_minutes'] = max(5, min(240, (int) $settings['maintenance_minutes']));
        }
        $migration->settings = $current;
        $migration->save();
        $this->audit($migration, 'settings', $this->actor($user), 'Fristen gespeichert');

        return $this->portal($site);
    }

    /**
     * @return array<string, mixed>
     */
    public function prepare(Site $site, ?User $user = null): array
    {
        $this->reopenFailedBackup($site);
        $migration = $this->requireStatus($site, ['preflight_ok', 'frozen', 'backed_up', 'staged', 'verified']);
        if ($migration->status === 'verified') {
            return $this->shortStatus($migration);
        }
        $warnings = $migration->report['warnings'] ?? [];
        if (is_array($warnings) && $warnings !== [] && ! $migration->warnings_acknowledged_at) {
            throw new RuntimeException('Warnungen müssen zuerst bestätigt werden.');
        }
        if ($migration->status === 'preflight_ok' && ! \WWC_Migration_Rules::canAdvance('preflight_ok', 'frozen', [
            'warnings' => $warnings,
            'warnings_acknowledged' => (bool) $migration->warnings_acknowledged_at,
        ])) {
            throw new RuntimeException('Die Vorbereitung darf so noch nicht starten.');
        }
        if ($this->jobRunning($site)) {
            return $this->shortStatus($migration);
        }

        $this->dispatcher->dispatch($site, 'migration_prepare', [
            'migration_id' => $migration->id,
            'plan' => $migration->report['plan'] ?? [],
            'preserve' => $migration->preserve ?? [],
            'maintenance_minutes' => $this->settings($migration)['maintenance_minutes'],
        ], $user);
        $this->audit($migration, 'prepare', $this->actor($user), 'Auftrag gesendet');

        return $this->shortStatus($migration->fresh() ?? $migration);
    }

    /**
     * @return array<string, mixed>
     */
    public function requestSwitch(Site $site, ?User $user = null): array
    {
        $migration = $this->requireStatus($site, ['verified']);
        $migration->approval_status = 'pending';
        $migration->approval_expires_at = now()->addHours(24);
        $migration->switch_authorized_at = null;
        $migration->save();
        $this->audit($migration, 'approval', $this->actor($user), 'Freigabe wartet auf die Live-Site');
        $status = $this->shortStatus($migration);
        $status['approval_url'] = $this->approvalUrl($migration);
        $status['message'] = 'Der Wechsel startet erst, wenn ein Administrator die Live-Domain im wp-admin eintippt.';

        return $status;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function authorizeSwitch(Site $site, array $report): array
    {
        $migration = $this->requireStatus($site, ['verified']);
        $this->expireApproval($migration);
        $migration = $migration->fresh() ?? $migration;
        $ctx = $this->switchContext($migration, $report, true, false);
        if (! \WWC_Migration_Rules::switchAllowed($ctx)) {
            $this->audit($migration, 'switch_rejected', 'live-admin', 'Freigabe abgelehnt');
            throw new RuntimeException('Wechsel abgelehnt. Domain, Berechtigung oder Freigabefrist passen nicht.');
        }
        $migration->switch_authorized_at = now();
        $migration->save();
        $this->audit($migration, 'switch_authorized', 'live-admin', 'Darf lokal tauschen');

        return ['ok' => true, 'migration_id' => $migration->id];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function markSwitched(Site $site, array $report): array
    {
        $migration = $this->requireStatus($site, ['verified']);
        if (! $migration->switch_authorized_at || $migration->switch_authorized_at->lt(now()->subMinutes(30))) {
            throw new RuntimeException('Der Wechsel wurde nicht frisch freigegeben.');
        }
        $ctx = $this->switchContext($migration, $report, true, false);
        if (! \WWC_Migration_Rules::switchAllowed($ctx)) {
            throw new RuntimeException('Wechsel abgelehnt.');
        }
        $migration->status = 'switched';
        $migration->approval_status = 'consumed';
        $migration->switched_at = now();
        $days = (int) $this->settings($migration)['rollback_days'];
        $migration->cleanup_after = now()->addDays($days);
        $migration->error = null;
        $migration->save();
        $this->audit($migration, 'switched', 'live-admin', 'Tabellen und Ordner getauscht');

        return $this->shortStatus($migration);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function applyJobResult(Site $site, string $command, string $jobStatus, array $result, ?string $error = null): void
    {
        $migration = $this->latest($site);
        if (! $migration || in_array($migration->status, ['completed', 'failed'], true)) {
            return;
        }
        if (($result['migration_id'] ?? $migration->id) !== $migration->id) {
            return;
        }

        $steps = is_array($result['steps'] ?? null) ? $result['steps'] : [];
        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }
            $this->applyOneStep($migration, $step);
            $migration = $migration->fresh() ?? $migration;
        }

        $reported = (string) ($result['status'] ?? '');
        if ($reported === 'failed' || ! empty($result['rolled_back'])) {
            if (\WWC_Migration_Rules::beforeSwitch($migration->status) || ! empty($result['rolled_back'])) {
                $this->markFailed($migration, (string) ($result['outcome'] ?? 'failed'), (string) ($error ?: ($result['error'] ?? 'Schritt fehlgeschlagen')));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $step
     */
    public function applyOneStep(SiteMigration $migration, array $step): void
    {
        $to = (string) ($step['status'] ?? '');
        if ($to === '' || $to === $migration->status) {
            return;
        }
        $summary = \WWC_Migration_Rules::redact(is_array($step['summary'] ?? null) ? $step['summary'] : []);
        $backupVerified = (bool) ($step['backup_verified'] ?? ($migration->backup['verified'] ?? false));
        if ($to === 'backed_up') {
            $backupVerified = (bool) ($step['backup_verified'] ?? false);
        }
        $ctx = [
            'backup_verified' => $to === 'staged' ? $backupVerified || (bool) ($migration->backup['verified'] ?? false) : $backupVerified,
            'warnings' => $migration->report['warnings'] ?? [],
            'warnings_acknowledged' => (bool) $migration->warnings_acknowledged_at,
        ];
        if (! \WWC_Migration_Rules::canAdvance($migration->status, $to, $ctx)) {
            $migration->error = 'Schritt '.$to.' ist in dieser Reihenfolge nicht zulässig.';
            $migration->save();

            return;
        }
        if ($to === 'backed_up' && ! $backupVerified) {
            $this->markFailed($migration, 'backup_failed', 'Sicherung fehlt oder ließ sich nicht prüfen.');

            return;
        }
        if ($to === 'backed_up') {
            $migration->backup = [
                'verified' => $backupVerified,
                'bytes' => (int) ($summary['bytes'] ?? 0),
                'created_at' => (string) ($summary['created_at'] ?? now()->toIso8601String()),
                'location' => (string) ($summary['location'] ?? ''),
            ];
        }
        if ($to === 'frozen') {
            $migration->maintenance_started_at = $migration->maintenance_started_at ?: now();
        }
        if ($to === 'staged') {
            $report = $migration->report ?? [];
            $report['stage'] = $summary;
            $migration->report = $report;
        }
        $migration->status = $to;
        $migration->error = null;
        $migration->save();
        $this->audit($migration, $to, 'live-agent', 'erreicht', $summary);
    }

    /**
     * @return array<string, mixed>
     */
    public function abort(Site $site, ?User $user = null): array
    {
        $migration = $this->latestOpen($site);
        if (! $migration || ! \WWC_Migration_Rules::beforeSwitch($migration->status)) {
            throw new RuntimeException('Abbruch ist nur vor dem Wechsel möglich.');
        }
        if (in_array($migration->status, ['pairing', 'paired', 'preflight_ok'], true)) {
            $this->markFailed($migration, 'aborted', 'Abgebrochen, bevor die Live-Site beschrieben wurde.');

            return $this->shortStatus($migration->fresh() ?? $migration);
        }
        if (! $this->jobRunning($site)) {
            $this->dispatcher->dispatch($site, 'migration_abort', [
                'migration_id' => $migration->id,
            ], $user);
        }
        $this->audit($migration, 'abort', $this->actor($user), 'Abbruch angefordert');

        return $this->shortStatus($migration);
    }

    /**
     * @return array<string, mixed>
     */
    public function requestRollback(Site $site, ?User $user = null): array
    {
        $migration = $this->requireStatus($site, ['switched', 'tested', 'completed']);
        if ($migration->cleanup_after && $migration->cleanup_after->isPast()) {
            throw new RuntimeException('Die Rücknahmefrist ist abgelaufen.');
        }
        $migration->approval_status = 'rollback_pending';
        $migration->approval_expires_at = now()->addHours(24);
        $migration->save();
        $this->audit($migration, 'rollback_requested', $this->actor($user), 'Wartet auf wp-admin');
        $status = $this->shortStatus($migration);
        $status['approval_url'] = $this->approvalUrl($migration);

        return $status;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function confirmRollback(Site $site, array $report): array
    {
        $migration = $this->requireStatus($site, ['switched', 'tested', 'completed']);
        if ($migration->approval_status !== 'rollback_pending') {
            throw new RuntimeException('Keine offene Rücknahme.');
        }
        if (! \WWC_Migration_Rules::hostMatches((string) ($report['typed_host'] ?? ''), (string) $migration->target_url)) {
            throw new RuntimeException('Die Domain stimmt nicht.');
        }
        $changes = (int) ($report['change_count'] ?? 0);
        if ($changes > 0 && empty($report['changes_confirmed'])) {
            throw new RuntimeException('Seit dem Wechsel gab es Änderungen. Die zusätzliche Bestätigung fehlt.');
        }
        if (empty($report['performed'])) {
            return ['ok' => true, 'authorized' => true, 'migration_id' => $migration->id];
        }
        $migration->status = 'failed';
        $migration->outcome = 'rolled_back';
        $migration->approval_status = 'consumed';
        $migration->error = null;
        $migration->save();
        $this->audit($migration, 'rolled_back', 'live-admin', 'Manuelle Rücknahme', ['change_count' => $changes]);

        return $this->shortStatus($migration);
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function markAutoRollback(Site $site, array $report): array
    {
        $migration = $this->requireStatus($site, ['switched', 'tested']);
        $failed = is_array($report['failed_tests'] ?? null) ? $report['failed_tests'] : [];
        if ($failed === []) {
            throw new RuntimeException('Automatische Rücknahme nur nach einem fehlgeschlagenen Test.');
        }
        $migration->status = 'failed';
        $migration->outcome = 'auto_rollback';
        $migration->error = 'Test fehlgeschlagen: '.(string) ($failed[0] ?? '');
        $migration->save();
        $reportStore = $migration->report ?? [];
        $reportStore['tests'] = \WWC_Migration_Rules::redact($report);
        $migration->report = $reportStore;
        $migration->save();
        $this->audit($migration, 'auto_rollback', 'live-agent', 'Tests fehlgeschlagen', ['failed' => count($failed)]);

        return $this->shortStatus($migration);
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    public function markTested(Site $site, array $summary): array
    {
        $migration = $this->requireStatus($site, ['switched', 'tested']);
        if ($migration->status === 'switched') {
            $this->applyOneStep($migration, ['status' => 'tested', 'summary' => $summary]);
            $migration = $migration->fresh() ?? $migration;
        }
        if (($summary['finished'] ?? false) && $migration->status === 'tested') {
            $this->applyOneStep($migration, ['status' => 'completed', 'summary' => $summary]);
            $migration = $migration->fresh() ?? $migration;
        }

        return $this->shortStatus($migration);
    }

    /**
     * @return array<string, mixed>
     */
    private function shortStatus(SiteMigration $migration): array
    {
        $report = is_array($migration->report) ? $migration->report : [];
        $lines = [];
        foreach (['blockers', 'warnings', 'manual'] as $key) {
            foreach ($report[$key] ?? [] as $line) {
                if (is_string($line)) {
                    $lines[] = $line;
                }
            }
        }
        $backup = is_array($migration->backup) ? $migration->backup : [];
        $host = (string) (parse_url((string) $migration->target_url, PHP_URL_HOST) ?: '');

        return [
            'migration_id' => $migration->id,
            'status' => $migration->status,
            'outcome' => $migration->outcome,
            'approval' => $this->approvalLabel($migration),
            'approval_url' => in_array($migration->approval_status, ['pending', 'rollback_pending'], true) ? $this->approvalUrl($migration) : null,
            'host' => $host,
            'error' => $migration->error,
            'backup' => [
                'verified' => (bool) ($backup['verified'] ?? false),
                'bytes' => (int) ($backup['bytes'] ?? 0),
                'created_at' => $backup['created_at'] ?? null,
                'location' => $backup['location'] ?? null,
            ],
            'counts' => $report['diff'] ?? ($report['stage'] ?? []),
            'findings' => array_slice($lines, 0, 20),
            'findings_truncated' => count($lines) > 20,
            'report_path' => '/api/sites/'.$migration->site_id.'/migration',
            'rollback_days_left' => $migration->cleanup_after && $migration->cleanup_after->isFuture()
                ? (int) now()->diffInDays($migration->cleanup_after)
                : ($migration->cleanup_after ? 0 : null),
            'message' => $this->messageFor($migration),
        ];
    }

    private function messageFor(SiteMigration $migration): string
    {
        return match ($migration->status) {
            'pairing' => 'Code im wp-admin der Live-Site eintragen.',
            'paired' => 'Gekoppelt. Als Nächstes im Portal auf Vorprüfung klicken. Auf dem Klon gibt es kein Code-Feld.',
            'preflight_ok' => 'Vorprüfung in Ordnung. Als Nächstes Sicherung und Vorbereitung.',
            'frozen' => 'Live-Site ist im Wartungsmodus. Sicherung läuft oder steht aus.',
            'backed_up' => 'Sicherung geprüft. Vorbereitung läuft oder steht aus.',
            'staged' => 'Klon-Daten liegen in der Vorbereitung. Prüfung steht aus oder hat Reste gefunden.',
            'verified' => 'Vorbereitung geprüft. Der Wechsel wartet auf die Domain-Eingabe im wp-admin.',
            'switched' => 'Getauscht. Automatische Tests laufen oder stehen aus.',
            'tested' => 'Tests bestanden. Abschluss steht aus.',
            'completed' => 'Umzug abgeschlossen. Rücknahme bleibt bis zum genannten Tag möglich.',
            'failed' => $migration->outcome === 'aborted' ? 'Abgebrochen. Live-Inhalte wurden nicht getauscht.' : (string) ($migration->error ?: 'Fehlgeschlagen.'),
            default => '',
        };
    }

    private function approvalLabel(SiteMigration $migration): string
    {
        if ($migration->approval_status === 'pending' && $migration->approval_expires_at?->isPast()) {
            return 'expired';
        }

        return (string) ($migration->approval_status ?: 'none');
    }

    private function approvalUrl(SiteMigration $migration): string
    {
        return rtrim((string) $migration->target_url, '/').'/wp-admin/options-general.php?page=wwc-migration';
    }

    private function expireApproval(SiteMigration $migration): void
    {
        if ($migration->approval_status === 'pending' && $migration->approval_expires_at?->isPast() && \WWC_Migration_Rules::beforeSwitch($migration->status)) {
            $migration->approval_status = 'expired';
            $migration->save();
            $this->audit($migration, 'approval', 'system', 'Frist abgelaufen, Vorbereitung bleibt liegen');
        }
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function switchContext(SiteMigration $migration, array $report, bool $signatureValid, bool $signatureExpired): array
    {
        return [
            'channel' => 'wp_admin',
            'can_manage_options' => ! empty($report['can_manage_options']),
            'signature_valid' => $signatureValid,
            'signature_expired' => $signatureExpired,
            'status' => $migration->status,
            'approval' => $migration->approval_status === 'pending' && $migration->approval_expires_at?->isPast() ? 'expired' : $migration->approval_status,
            'approval_expired' => (bool) ($migration->approval_expires_at?->isPast() && $migration->approval_status === 'pending'),
            'typed_host' => (string) ($report['typed_host'] ?? ''),
            'target_url' => (string) $migration->target_url,
        ];
    }

    /**
     * @param  list<string>  $allowed
     */
    private function requireStatus(Site $site, array $allowed): SiteMigration
    {
        $migration = $this->latest($site);
        if (! $migration || ! in_array($migration->status, $allowed, true)) {
            throw new RuntimeException('Dieser Schritt passt nicht zum aktuellen Umzug.');
        }

        return $migration;
    }

    private function latest(Site $site): ?SiteMigration
    {
        return SiteMigration::query()->where('site_id', $site->id)->latest()->first();
    }

    private function latestOpen(Site $site): ?SiteMigration
    {
        return SiteMigration::query()
            ->where('site_id', $site->id)
            ->whereNotIn('status', ['completed', 'failed'])
            ->latest()
            ->first();
    }

    private function locking(Site $site): bool
    {
        return SiteMigration::query()
            ->where('site_id', $site->id)
            ->where(function ($query): void {
                $query->whereNotIn('status', ['completed', 'failed'])
                    ->orWhere(function ($inner): void {
                        $inner->where('status', 'completed')->where('cleanup_after', '>', now());
                    });
            })
            ->exists();
    }

    private function reopenFailedBackup(Site $site): void
    {
        $migration = $this->latest($site);
        if (! $migration || $migration->status !== 'failed' || $migration->switched_at) {
            return;
        }
        $migration->status = 'preflight_ok';
        $migration->outcome = null;
        $migration->error = null;
        $migration->approval_status = 'none';
        $migration->save();
        $this->audit($migration, 'preflight_ok', 'system', 'Fehlgeschlagene Sicherung wird erneut versucht');
    }

    private function jobRunning(Site $site): bool
    {
        return AgentJob::query()
            ->where('site_id', $site->id)
            ->whereIn('command', ['migration_prepare', 'migration_abort', 'migration_test', 'migration_finish'])
            ->whereIn('status', ['pending', 'running'])
            ->exists();
    }

    private function markFailed(SiteMigration $migration, string $outcome, string $error): void
    {
        if (in_array($migration->status, ['completed', 'failed'], true)) {
            return;
        }
        $migration->status = 'failed';
        $migration->outcome = $outcome;
        $migration->error = $error;
        $migration->approval_status = 'none';
        $migration->save();
        $this->audit($migration, 'failed', 'system', $outcome);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function filesOf(array $payload): array
    {
        $files = is_array($payload['files'] ?? null) ? $payload['files'] : [];
        $packages = is_array($payload['packages'] ?? null) ? $payload['packages'] : [];

        return array_values(array_filter(array_merge($packages, $files), 'is_array'));
    }

    /**
     * @param  list<array<string, mixed>>  $cloneAuthors
     * @param  list<array<string, mixed>>  $liveAuthors
     * @return list<array<string, mixed>>
     */
    private function authorDrift(array $cloneAuthors, array $liveAuthors): array
    {
        $liveIds = [];
        foreach ($liveAuthors as $author) {
            $liveIds[] = (string) ($author['id'] ?? '');
        }
        $only = [];
        foreach ($cloneAuthors as $author) {
            if (! in_array((string) ($author['id'] ?? ''), $liveIds, true)) {
                $only[] = $author;
            }
        }

        return $only;
    }

    /**
     * @return array{rollback_days:int,maintenance_minutes:int}
     */
    private function settings(SiteMigration $migration): array
    {
        $settings = is_array($migration->settings) ? $migration->settings : [];

        return [
            'rollback_days' => (int) ($settings['rollback_days'] ?? 14),
            'maintenance_minutes' => (int) ($settings['maintenance_minutes'] ?? 60),
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function audit(SiteMigration $migration, string $step, string $actor, string $result, array $extra = []): void
    {
        $row = [
            'step' => $step,
            'actor' => $actor,
            'at' => now()->toIso8601String(),
            'result' => $result,
        ];
        $audit = $migration->audit ?? [];
        $last = $audit === [] ? null : $audit[array_key_last($audit)];
        if (! is_array($last) || ($last['step'] ?? '') !== $step || ($last['result'] ?? '') !== $result) {
            $audit[] = $row;
            $migration->audit = $audit;
            $migration->save();
        }
        $meta = \WWC_Migration_Rules::redact($row + $extra);
        unset($meta['secret'], $meta['pair_secret'], $meta['signature']);
        AuditLogger::log('migration.'.$step, $migration->organization_id, null, $migration->site_id, $meta);
    }

    private function actor(?User $user): string
    {
        return $user ? 'user:'.$user->id : 'operator';
    }

    private function makeCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $raw = '';
        for ($i = 0; $i < 8; $i++) {
            $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return substr($raw, 0, 4).'-'.substr($raw, 4);
    }

    private function normalizeCode(string $code): string
    {
        $code = strtoupper(trim($code));

        return preg_replace('/[^A-Z0-9]/', '', $code) ?? '';
    }
}
