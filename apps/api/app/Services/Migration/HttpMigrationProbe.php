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
        $base = rtrim((string) (parse_url($cloneUrl, PHP_URL_PATH) ?: ''), '/');
        $path = $base.'/wp-json/wwc/v1/migration/'.$command;
        $body = json_encode(['migration_id' => $migrationId] + $payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $nonce = Str::random(32);
        $signature = HmacSigner::sign('POST', $path, $timestamp, $nonce, $body, $secret);
        $url = rtrim($cloneUrl, '/').'/wp-json/wwc/v1/migration/'.$command;

        $response = Http::withHeaders([
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'X-WWC-Timestamp' => $timestamp,
            'X-WWC-Nonce' => $nonce,
            'X-WWC-Signature' => $signature,
        ])->withBody($body, 'application/json')->timeout(90)->post($url);

        if (! $response->successful()) {
            throw new RuntimeException('Der Klon-Agent antwortet nicht (HTTP '.$response->status().').');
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
