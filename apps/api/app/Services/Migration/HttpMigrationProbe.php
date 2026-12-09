<?php

namespace App\Services\Migration;

use App\Models\Site;
use App\Services\AgentClient;
use App\Services\HmacSigner;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final class HttpMigrationProbe implements MigrationProbe
{
    public function __construct(private AgentClient $client) {}

    public function live(Site $site, string $command, array $payload = []): array
    {
        $response = $this->client->executeSync($site, $command, $payload);
        $result = is_array($response['result'] ?? null) ? $response['result'] : $response;
        if (($result['ok'] ?? true) === false) {
            throw new RuntimeException((string) ($result['error'] ?? 'Der Live-Agent hat den Schritt abgelehnt.'));
        }

        return $result;
    }

    public function clone(string $cloneUrl, string $secret, string $migrationId, string $command, array $payload = []): array
    {
        if ($secret === '' || ! preg_match('#^https://#i', $cloneUrl)) {
            throw new RuntimeException('Der Klon ist nicht über HTTPS erreichbar.');
        }
        $command = preg_replace('/[^a-z_]/', '', $command) ?: 'profile';
        $body = json_encode(['migration_id' => $migrationId] + $payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $publicPath = rtrim((string) (parse_url($cloneUrl, PHP_URL_PATH) ?: ''), '/');
        $targets = [[
            'url' => rtrim($cloneUrl, '/').'/wp-json/wwc/v1/migration/'.$command,
            'path' => $publicPath.'/wp-json/wwc/v1/migration/'.$command,
        ]];
        if (preg_match('#/clone/(\d+)$#', $publicPath, $match)) {
            array_unshift($targets, [
                'url' => 'http://127.0.0.1:'.$match[1].'/wp-json/wwc/v1/migration/'.$command,
                'path' => '/wp-json/wwc/v1/migration/'.$command,
            ]);
        }

        $response = null;
        $status = 0;
        foreach ($targets as $target) {
            $timestamp = (string) time();
            $nonce = Str::random(32);
            $signature = HmacSigner::sign('POST', $target['path'], $timestamp, $nonce, $body, $secret);
            try {
                $response = Http::withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'X-WWC-Timestamp' => $timestamp,
                    'X-WWC-Nonce' => $nonce,
                    'X-WWC-Signature' => $signature,
                ])->withBody($body, 'application/json')->timeout(90)->post($target['url']);
            } catch (\Throwable) {
                continue;
            }
            $status = $response->status();
            if ($response->successful()) {
                break;
            }
        }

        if ($response === null || ! $response->successful()) {
            throw new RuntimeException('Der Klon-Agent antwortet nicht (HTTP '.($status ?: 502).').');
        }
        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('Der Klon-Agent hat keine lesbare Antwort geliefert.');
        }
        if (($json['ok'] ?? true) === false) {
            throw new RuntimeException((string) ($json['error'] ?? 'Der Klon-Agent hat den Schritt abgelehnt.'));
        }

        return $json;
    }
}
