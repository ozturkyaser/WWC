<?php

namespace App\Services\Migration;

use App\Models\Site;
use App\Services\DevCloneService;

final class CloneSourceInstaller implements MigrationSourceInstaller
{
    public function __construct(private DevCloneService $clones) {}

    public function install(Site $site, array $runtime): void
    {
        $this->clones->configureMigrationSource($site, $runtime);
    }
}
