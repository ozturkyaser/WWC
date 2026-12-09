<?php

namespace App\Services\Migration;

use App\Models\Site;

interface MigrationSourceInstaller
{
    /**
     * @param  array<string, mixed>  $runtime
     */
    public function install(Site $site, array $runtime): void;
}
