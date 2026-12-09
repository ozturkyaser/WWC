<?php

namespace App\Services\Migration;

use App\Models\Site;

interface MigrationProbe
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function live(Site $site, string $command, array $payload = []): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function clone(string $cloneUrl, string $secret, string $migrationId, string $command, array $payload = []): array;
}
