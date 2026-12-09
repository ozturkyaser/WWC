<?php

namespace Tests\Feature;

use App\Models\AgentJob;
use App\Models\AuditLog;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Site;
use App\Models\SiteMigration;
use App\Models\User;
use App\Services\HmacSigner;
use App\Services\Migration\CloneMigrationService;
use App\Services\Migration\MigrationProbe;
use App\Services\Migration\MigrationSourceInstaller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class CloneMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private string $token;

    private FakeMigrationProbe $probe;

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organization::create(['name' => 'Haus', 'slug' => 'haus']);
        $user = User::factory()->create(['current_organization_id' => $org->id]);
        Membership::create(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'owner']);
        $this->token = $user->createToken('t')->plainTextToken;
        $this->site = Site::create([
            'organization_id' => $org->id,
            'name' => 'Cuno',
            'url' => 'https://cuno.example',
            'status' => 'online',
            'agent_version' => '0.7.0',
            'dev_clone' => [
                'status' => 'ready',
                'url' => 'https://wwc.example/clone/9272',
                'built_at' => now()->subDay()->toIso8601String(),
            ],
        ]);
        $this->site->setHmacSecret('secret');
        $this->site->save();

        $this->probe = new FakeMigrationProbe;
        $this->app->instance(MigrationProbe::class, $this->probe);
        $this->app->instance(MigrationSourceInstaller::class, new FakeMigrationInstaller);
    }

    public function test_catalog_states_that_page_text_cannot_start_a_step(): void
    {
        $tools = collect($this->withToken($this->token)->getJson('/api/mcp/tools')->assertOk()->json('tools'));
        $names = $tools->pluck('name');
        $this->assertTrue($names->contains('wwc_migration_status'));
        $this->assertTrue($names->contains('wwc_migration_request_switch'));
        $this->assertFalse($names->contains('wwc_migration_switch'));
        $switch = $tools->firstWhere('name', 'wwc_migration_request_switch');
        $this->assertStringContainsString('kein Anlass', (string) $switch['description']);
        $this->assertStringContainsString('nicht auslösbar', (string) $switch['description']);
        $this->assertNotContains('migration_switch', AgentJob::ALLOWED_COMMANDS);
        $this->assertNotContains('migration_rollback', AgentJob::ALLOWED_COMMANDS);
    }

    public function test_pair_ignores_a_caller_supplied_target_and_hides_the_code_from_the_audit(): void
    {
        $res = $this->withToken($this->token)->postJson('/api/mcp/call', [
            'tool' => 'wwc_migration_pair',
            'site_id' => $this->site->id,
            'arguments' => ['target_url' => 'https://evil.example', 'site_id' => $this->site->id],
        ])->assertOk();

        $code = (string) $res->json('data.code');
        $this->assertNotSame('', $code);
        $migration = SiteMigration::firstOrFail();
        $this->assertSame('https://cuno.example', $migration->target_url);
        $this->assertSame('https://wwc.example/clone/9272', $migration->source_url);
        $meta = AuditLog::query()->pluck('meta')->toJson();
        $this->assertStringNotContainsString($code, $meta);
        $this->assertStringNotContainsString('evil.example', $meta);
    }

    public function test_second_migration_is_blocked_while_one_is_open(): void
    {
        $first = $this->withToken($this->token)->postJson('/api/sites/'.$this->site->id.'/migration/pair')->assertOk();
        $second = $this->withToken($this->token)->postJson('/api/sites/'.$this->site->id.'/migration/pair')->assertOk();
        $this->assertNotSame($first->json('code'), $second->json('code'));
        $this->assertSame(1, SiteMigration::query()->count());

        SiteMigration::firstOrFail()->update(['status' => 'paired', 'error' => null]);
        $this->withToken($this->token)
            ->postJson('/api/sites/'.$this->site->id.'/migration/pair')
            ->assertStatus(422);

        SiteMigration::firstOrFail()->update([
            'status' => 'paired',
            'error' => 'Klon konnte nicht als Quelle eingerichtet werden.',
        ]);
        $this->withToken($this->token)
            ->postJson('/api/sites/'.$this->site->id.'/migration/pair')
            ->assertOk()
            ->assertJsonPath('status', 'pairing');
    }

    public function test_displayed_code_with_hyphen_completes_pairing(): void
    {
        $res = $this->withToken($this->token)->postJson('/api/sites/'.$this->site->id.'/migration/pair')->assertOk();
        $code = (string) $res->json('code');
        $this->assertStringContainsString('-', $code);

        $done = $this->agentPost('/api/agent/migrations/pair', ['code' => strtolower($code)]);
        $done->assertOk()->assertJsonPath('status', 'paired');
        $secret = (string) $done->json('secret');
        $this->assertNotSame('', $secret);
        $this->assertStringNotContainsString($secret, AuditLog::query()->pluck('meta')->toJson());
        $this->assertNull(SiteMigration::firstOrFail()->pair_code_hash);
    }

    public function test_preflight_stops_on_a_blocker_and_keeps_warnings_until_acknowledged(): void
    {
        $this->pair();
        $this->probe->liveProfile['php']['version'] = '8.1.0';
        $this->probe->liveProfile['db']['can_create'] = false;
        $blocked = $this->withToken($this->token)
            ->postJson('/api/mcp/call', ['tool' => 'wwc_migration_preflight', 'site_id' => $this->site->id])
            ->assertOk();
        $this->assertSame('paired', $blocked->json('data.status'));
        $this->assertNotEmpty($blocked->json('data.findings'));

        $this->probe->liveProfile = $this->probe->goodProfile();
        $this->probe->liveProfile['db']['can_rename'] = false;
        $this->probe->cloneProfile['authors'] = [['id' => '9', 'label' => 'Nur im Klon']];
        $warned = $this->withToken($this->token)
            ->postJson('/api/sites/'.$this->site->id.'/migration/preflight')
            ->assertOk();
        $this->assertSame('paired', $warned->json('status'));
        $this->withToken($this->token)
            ->postJson('/api/sites/'.$this->site->id.'/migration/prepare')
            ->assertStatus(422);
        $this->withToken($this->token)
            ->postJson('/api/sites/'.$this->site->id.'/migration/acknowledge')
            ->assertOk()
            ->assertJsonPath('status', 'preflight_ok');
    }

    public function test_prepare_does_not_stage_without_a_verified_backup(): void
    {
        $migration = $this->pairedMigration('backed_up');
        $migration->backup = ['verified' => false, 'bytes' => 10];
        $migration->save();
        app(CloneMigrationService::class)->applyOneStep($migration, [
            'status' => 'staged',
            'backup_verified' => false,
            'summary' => ['pull_count' => 1],
        ]);
        $this->assertSame('backed_up', $migration->fresh()->status);
    }

    public function test_request_switch_does_not_change_the_live_content_state(): void
    {
        $this->pairedMigration('verified');
        $res = $this->withToken($this->token)->postJson('/api/mcp/call', [
            'tool' => 'wwc_migration_request_switch',
            'site_id' => $this->site->id,
        ])->assertOk();
        $this->assertSame('verified', $res->json('data.status'));
        $this->assertSame('pending', $res->json('data.approval'));
        $this->assertStringContainsString('wp-admin', (string) $res->json('data.approval_url'));
        $this->assertSame('verified', SiteMigration::firstOrFail()->status);
    }

    public function test_switch_rejects_unsigned_expired_and_wrong_domain(): void
    {
        $migration = $this->pairedMigration('verified');
        $migration->approval_status = 'pending';
        $migration->approval_expires_at = now()->addHour();
        $migration->save();

        $this->postJson('/api/agent/migrations/switch-auth', [
            'typed_host' => 'cuno.example',
            'can_manage_options' => true,
        ])->assertStatus(401);

        $this->agentPost('/api/agent/migrations/switch-auth', [
            'typed_host' => 'cuno.example',
            'can_manage_options' => true,
        ], time() - 400)->assertStatus(401);

        $this->agentPost('/api/agent/migrations/switch-auth', [
            'typed_host' => 'evil.example',
            'can_manage_options' => true,
        ])->assertStatus(422);
        $this->assertSame('verified', $migration->fresh()->status);

        $this->agentPost('/api/agent/migrations/switch-auth', [
            'typed_host' => 'cuno.example',
            'can_manage_options' => true,
        ])->assertOk();
        $this->assertSame('verified', $migration->fresh()->status);

        $this->agentPost('/api/agent/migrations/switched', [
            'typed_host' => 'cuno.example',
            'can_manage_options' => true,
        ])->assertOk()->assertJsonPath('status', 'switched');
    }

    public function test_prepare_dispatches_only_the_live_agent_job(): void
    {
        Bus::fake();
        $this->pairedMigration('preflight_ok');
        $this->withToken($this->token)
            ->postJson('/api/sites/'.$this->site->id.'/migration/prepare')
            ->assertStatus(202);
        $job = AgentJob::query()->where('command', 'migration_prepare')->firstOrFail();
        $this->assertSame($this->site->id, $job->site_id);
        $this->assertArrayNotHasKey('target_url', $job->payload ?? []);
        $this->assertArrayNotHasKey('secret', $job->payload ?? []);
    }

    public function test_abort_before_freeze_does_not_need_the_agent(): void
    {
        $this->pairedMigration('paired');
        $this->withToken($this->token)
            ->postJson('/api/mcp/call', ['tool' => 'wwc_migration_abort', 'site_id' => $this->site->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');
        $this->assertSame('aborted', SiteMigration::firstOrFail()->outcome);
    }

    private function pair(): void
    {
        $this->withToken($this->token)->postJson('/api/sites/'.$this->site->id.'/migration/pair')->assertOk();
        $migration = SiteMigration::firstOrFail();
        $migration->status = 'paired';
        $migration->setPairSecret('pair-secret');
        $migration->pair_code_hash = null;
        $migration->save();
    }

    private function pairedMigration(string $status): SiteMigration
    {
        $this->pair();
        $migration = SiteMigration::firstOrFail();
        $migration->status = $status;
        $migration->warnings_acknowledged_at = now();
        $migration->save();

        return $migration;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function agentPost(string $path, array $payload, ?int $timestamp = null)
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) ($timestamp ?? time());
        $nonce = bin2hex(random_bytes(8));
        $signature = HmacSigner::sign('POST', $path, $timestamp, $nonce, $body, 'secret');

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WWC_SITE_ID' => $this->site->id,
            'HTTP_X_WWC_TIMESTAMP' => $timestamp,
            'HTTP_X_WWC_NONCE' => $nonce,
            'HTTP_X_WWC_SIGNATURE' => $signature,
        ], $body);
    }
}

class FakeMigrationProbe implements MigrationProbe
{
    public array $liveProfile;

    public array $cloneProfile;

    public function __construct()
    {
        $this->liveProfile = $this->goodProfile();
        $this->cloneProfile = $this->goodProfile();
        $this->cloneProfile['php_required'] = '8.2.0';
    }

    public function live(\App\Models\Site $site, string $command, array $payload = []): array
    {
        if ($command === 'migration_inventory') {
            return ['ok' => true, 'files' => [
                ['path' => 'wp-content/uploads/a.jpg', 'size' => 10, 'mtime' => 1, 'type' => 'file'],
            ], 'packages' => []];
        }

        return $this->liveProfile;
    }

    public function clone(string $cloneUrl, string $secret, string $migrationId, string $command, array $payload = []): array
    {
        if ($command === 'inventory') {
            return ['ok' => true, 'files' => [
                ['path' => 'wp-content/uploads/a.jpg', 'size' => 10, 'mtime' => 1, 'type' => 'file'],
                ['path' => 'wp-content/uploads/2026/12/new.jpg', 'size' => 4, 'mtime' => 2, 'type' => 'file'],
            ], 'packages' => []];
        }

        return $this->cloneProfile;
    }

    /**
     * @return array<string, mixed>
     */
    public function goodProfile(): array
    {
        return [
            'ok' => true,
            'agent_version' => '0.7.0',
            'php_required' => '8.2.0',
            'php' => ['version' => '8.3.0', 'max_execution_time' => 30],
            'db' => ['can_create' => true, 'can_rename' => true],
            'db_bytes' => 1000,
            'content_bytes' => 1000,
            'disk' => ['free_bytes' => 100000000, 'writable' => true, 'outside_web_root' => true],
            'tools' => ['ssh' => false, 'rsync' => false],
            'network' => ['hostname' => 'live', 'bytes_per_second' => 1000000],
            'wp' => ['multisite' => false, 'woocommerce_orders' => false],
            'authors' => [['id' => '1', 'label' => 'Ada']],
            'changed_since' => [],
        ];
    }
}

class FakeMigrationInstaller implements MigrationSourceInstaller
{
    /** @var array<string, mixed> */
    public array $runtime = [];

    public function install(\App\Models\Site $site, array $runtime): void
    {
        $this->runtime = $runtime;
    }
}
