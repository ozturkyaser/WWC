<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class MigrationRulesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $dir = dirname(__DIR__, 4).'/packages/wp-agent/includes/migration';
        require_once $dir.'/class-migration-rewrite.php';
        require_once $dir.'/class-migration-rules.php';
        require_once $dir.'/class-migration-plan.php';
    }

    /**
     * @return array{clone_url:string,live_url:string,clone_path:string,live_path:string}
     */
    private function map(): array
    {
        return [
            'clone_url' => 'https://wwc.example/clone/9272',
            'live_url' => 'https://cuno.example',
            'clone_path' => '/clone/9272',
            'live_path' => '',
        ];
    }

    public function test_rewrite_keeps_characters_and_is_idempotent(): void
    {
        $raw = "a > b & c \" d \\ e 😀";
        $inner = serialize(['u' => 'https://wwc.example/clone/9272/a']);
        $outer = serialize([
            'html' => $raw,
            'wrapped' => $inner,
            'json' => '{"u":"https:\/\/wwc.example\/clone\/9272\/a"}',
            'css' => 'body{background:url(/clone/9272/a.png)}',
        ]);

        $once = \WWC_Migration_Rewrite::rewrite($outer, $this->map());
        $twice = \WWC_Migration_Rewrite::rewrite($once, $this->map());
        $this->assertSame($once, $twice);

        $data = unserialize($once, ['allowed_classes' => false]);
        $this->assertSame($raw, $data['html']);
        $this->assertSame('https://cuno.example/a', unserialize($data['wrapped'], ['allowed_classes' => false])['u']);
        $this->assertStringContainsString('https:\/\/cuno.example\/a', $data['json']);
        $this->assertStringNotContainsString('wwc.example', $data['json']);
        $this->assertSame('body{background:url(/a.png)}', $data['css']);
    }

    public function test_vc_raw_html_roundtrip_is_stable(): void
    {
        $html = '<a href="https://wwc.example/clone/9272/x">T > &</a>';
        $block = '[vc_raw_html]'.base64_encode(rawurlencode($html)).'[/vc_raw_html]';
        $once = \WWC_Migration_Rewrite::rewrite($block, $this->map());
        $twice = \WWC_Migration_Rewrite::rewrite($once, $this->map());
        $this->assertSame($once, $twice);
        preg_match('/\[vc_raw_html]([A-Za-z0-9+\/=]+)\[\/vc_raw_html]/', $once, $match);
        $text = rawurldecode((string) base64_decode($match[1], true));
        $this->assertStringContainsString('https://cuno.example/x', $text);
        $this->assertStringNotContainsString('clone/9272', $text);
        $this->assertStringContainsString('T > &', $text);
    }

    public function test_unsafe_archive_paths_are_rejected(): void
    {
        $this->assertNull(\WWC_Migration_Rules::safeRelative('../wp-config.php'));
        $this->assertNull(\WWC_Migration_Rules::safeRelative('wp-content/../../wp-config.php'));
        $this->assertNull(\WWC_Migration_Rules::safeRelative('/etc/passwd'));
        $this->assertNull(\WWC_Migration_Rules::destination('/tmp/staging', 'wp-content/../evil.php'));

        $blob = "WWCMIG1\n1\n../evil.php\n4\n".hash('sha256', 'nope')."\nnope";
        $this->expectException(\InvalidArgumentException::class);
        \WWC_Migration_Plan::decodePart($blob);
    }

    public function test_part_roundtrip_and_short_lived_url(): void
    {
        $blob = \WWC_Migration_Plan::encodePart([
            ['path' => 'wp-content/themes/cuno/style.css', 'bytes' => 'body{}'],
        ]);
        $files = \WWC_Migration_Plan::decodePart($blob);
        $this->assertSame('body{}', $files[0]['bytes']);
        $expires = time() + 900;
        $signature = \WWC_Migration_Plan::signPart('mig', 'files-0', $expires, 'secret');
        $this->assertTrue(\WWC_Migration_Plan::partUrlValid('mig', 'files-0', $expires, 'secret', $signature, time()));
        $this->assertFalse(\WWC_Migration_Plan::partUrlValid('mig', 'files-0', time() - 1, 'secret', $signature, time()));
        $tooLong = time() + 901;
        $longSig = \WWC_Migration_Plan::signPart('mig', 'files-0', $tooLong, 'secret');
        $this->assertFalse(\WWC_Migration_Plan::partUrlValid('mig', 'files-0', $tooLong, 'secret', $longSig, time()));
    }

    public function test_transfer_plan_moves_only_the_difference(): void
    {
        $this->assertSame(15_000_000, \WWC_Migration_Plan::chunkBytes(1_000_000, 30));
        $this->assertSame(\WWC_Migration_Plan::CHUNK_MIN, \WWC_Migration_Plan::chunkBytes(100, 1));
        $this->assertSame(\WWC_Migration_Plan::CHUNK_MAX, \WWC_Migration_Plan::chunkBytes(50_000_000, 30));
        $this->assertSame('local', \WWC_Migration_Plan::method(['same_machine' => true]));
        $this->assertSame('rsync', \WWC_Migration_Plan::method(['ssh' => true, 'rsync' => true]));
        $this->assertSame('https', \WWC_Migration_Plan::method([]));

        $diff = \WWC_Migration_Plan::diff([
            ['path' => 'wp-content/uploads/a.jpg', 'size' => 10, 'mtime' => 1, 'type' => 'file'],
            ['path' => 'wp-content/uploads/b.jpg', 'size' => 10, 'mtime' => 2, 'sha256' => 'abc', 'type' => 'file'],
            ['path' => 'wp-content/uploads/c.jpg', 'size' => 4, 'mtime' => 3, 'type' => 'file'],
            ['path' => 'wp-content/uploads/d.png', 'size' => 10, 'mtime' => 4, 'type' => 'file'],
            ['path' => 'wp-content/mu-plugins/extra.css', 'size' => 8, 'mtime' => 4, 'type' => 'file'],
            ['path' => 'wp-content/themes/cuno', 'type' => 'package', 'version' => '1', 'sha256' => 'same'],
            ['path' => 'wp-content/themes/cuno/style.css', 'size' => 20, 'mtime' => 1, 'type' => 'file'],
            ['path' => 'wp-content/themes/cuno/style.css.ci-bak-20261208', 'size' => 9, 'mtime' => 1, 'type' => 'file'],
        ], [
            ['path' => 'wp-content/uploads/a.jpg', 'size' => 10, 'mtime' => 1, 'type' => 'file'],
            ['path' => 'wp-content/uploads/b.jpg', 'size' => 10, 'mtime' => 9, 'sha256' => 'abc', 'type' => 'file'],
            ['path' => 'wp-content/uploads/d.png', 'size' => 10, 'mtime' => 8, 'type' => 'file'],
            ['path' => 'wp-content/mu-plugins/extra.css', 'size' => 8, 'mtime' => 9, 'type' => 'file'],
            ['path' => 'wp-content/themes/cuno', 'type' => 'package', 'version' => '1', 'sha256' => 'same'],
            ['path' => 'wp-content/themes/cuno/style.css', 'size' => 99, 'mtime' => 9, 'type' => 'file'],
        ]);

        $pullPaths = array_column($diff['pull'], 'path');
        $this->assertEqualsCanonicalizing(['wp-content/uploads/c.jpg', 'wp-content/mu-plugins/extra.css'], $pullPaths);
        $this->assertSame(12, $diff['pull_bytes']);
        $this->assertGreaterThan(0, $diff['local_count']);
        $this->assertContains('wp-content/themes/cuno/style.css.ci-bak-20261208', $diff['excluded']);
    }

    public function test_switch_is_refused_for_the_four_forbidden_attempts(): void
    {
        $base = [
            'channel' => 'wp_admin',
            'can_manage_options' => true,
            'signature_valid' => true,
            'signature_expired' => false,
            'status' => 'verified',
            'approval' => 'pending',
            'approval_expired' => false,
            'typed_host' => 'cuno.example',
            'target_url' => 'https://cuno.example',
        ];
        $this->assertTrue(\WWC_Migration_Rules::switchAllowed($base));
        $this->assertFalse(\WWC_Migration_Rules::switchAllowed(['channel' => 'mcp'] + $base));
        $this->assertFalse(\WWC_Migration_Rules::switchAllowed(['signature_valid' => false] + $base));
        $this->assertFalse(\WWC_Migration_Rules::switchAllowed(['signature_expired' => true] + $base));
        $this->assertFalse(\WWC_Migration_Rules::switchAllowed(['typed_host' => 'evil.example'] + $base));
    }

    public function test_staging_requires_a_verified_backup(): void
    {
        $this->assertFalse(\WWC_Migration_Rules::canAdvance('backed_up', 'staged', ['backup_verified' => false]));
        $this->assertTrue(\WWC_Migration_Rules::canAdvance('backed_up', 'staged', ['backup_verified' => true]));
        $this->assertTrue(\WWC_Migration_Rules::maintenanceShouldLift('frozen', time() - 120, time(), 60));
        $this->assertFalse(\WWC_Migration_Rules::maintenanceShouldLift('switched', time() - 120, time(), 60));
    }

    public function test_preflight_blocks_low_php_disk_and_missing_create(): void
    {
        $clone = ['agent_version' => '0.7.0', 'php_required' => '8.3.0', 'php' => ['version' => '8.3.0'], 'wp' => []];
        $live = [
            'agent_version' => '0.7.0',
            'php' => ['version' => '8.2.0', 'max_execution_time' => 30],
            'db' => ['can_create' => false, 'can_rename' => false],
            'disk' => ['writable' => true, 'outside_web_root' => false],
            'network' => [],
            'tools' => [],
            'wp' => [],
        ];
        $result = \WWC_Migration_Rules::evaluate($clone, $live, [
            'free_bytes' => 100,
            'backup_bytes' => 80,
            'staging_bytes' => 80,
        ]);
        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['blockers']);
        $text = implode(' ', $result['blockers']);
        $this->assertStringContainsString('PHP', $text);
        $this->assertStringContainsString('CREATE', $text);
        $this->assertStringContainsString('Speicher', $text);
        $this->assertNotEmpty($result['warnings']);
    }

    public function test_secrets_are_removed_from_reports(): void
    {
        $clean = \WWC_Migration_Rules::redact([
            'secret' => 'topsecret',
            'note' => 'https://clone.example/part?signature=abc&expires=1',
            'nested' => ['signed_url' => 'https://example.test/x'],
        ]);
        $this->assertSame('[redacted]', $clean['secret']);
        $this->assertSame('[redacted-url]', $clean['note']);
        $this->assertSame('[redacted]', $clean['nested']['signed_url']);
        $this->assertStringNotContainsString('topsecret', json_encode($clean));
    }
}
