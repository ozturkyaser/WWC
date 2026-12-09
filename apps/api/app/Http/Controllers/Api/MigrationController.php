<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\Migration\CloneMigrationService;
use Illuminate\Http\Request;

class MigrationController extends Controller
{
    public function show(Request $request, string $id, CloneMigrationService $migrations)
    {
        return response()->json(['data' => $migrations->portal($this->site($request, $id))]);
    }

    public function pair(Request $request, string $id, CloneMigrationService $migrations)
    {
        return $this->respond(fn () => $migrations->pair($this->site($request, $id), $request->user()));
    }

    public function preflight(Request $request, string $id, CloneMigrationService $migrations)
    {
        return $this->respond(fn () => $migrations->preflight($this->site($request, $id), $request->user()));
    }

    public function acknowledge(Request $request, string $id, CloneMigrationService $migrations)
    {
        return $this->respond(fn () => $migrations->acknowledge($this->site($request, $id), $request->user()));
    }

    public function preserve(Request $request, string $id, CloneMigrationService $migrations)
    {
        $data = $request->validate(['keys' => 'present|array', 'keys.*' => 'string|max:191']);

        return $this->respond(fn () => $migrations->updatePreserve($this->site($request, $id), $data['keys'], $request->user()));
    }

    public function settings(Request $request, string $id, CloneMigrationService $migrations)
    {
        $data = $request->validate([
            'rollback_days' => 'sometimes|integer|min:1|max:90',
            'maintenance_minutes' => 'sometimes|integer|min:5|max:240',
        ]);

        return $this->respond(fn () => $migrations->updateSettings($this->site($request, $id), $data, $request->user()));
    }

    public function prepare(Request $request, string $id, CloneMigrationService $migrations)
    {
        return $this->respond(fn () => $migrations->prepare($this->site($request, $id), $request->user()), 202);
    }

    public function requestSwitch(Request $request, string $id, CloneMigrationService $migrations)
    {
        return $this->respond(fn () => $migrations->requestSwitch($this->site($request, $id), $request->user()));
    }

    public function abort(Request $request, string $id, CloneMigrationService $migrations)
    {
        return $this->respond(fn () => $migrations->abort($this->site($request, $id), $request->user()));
    }

    public function requestRollback(Request $request, string $id, CloneMigrationService $migrations)
    {
        return $this->respond(fn () => $migrations->requestRollback($this->site($request, $id), $request->user()));
    }

    public function agentCurrent(Request $request, CloneMigrationService $migrations)
    {
        return response()->json($migrations->status($this->agentSite($request)));
    }

    public function agentPair(Request $request, CloneMigrationService $migrations)
    {
        $data = $request->validate(['code' => 'required|string|max:32']);

        return $this->respond(fn () => $migrations->completePair($this->agentSite($request), $data['code']));
    }

    public function agentStep(Request $request, CloneMigrationService $migrations)
    {
        $data = $request->validate([
            'migration_id' => 'required|uuid',
            'status' => 'required|string|max:32',
            'backup_verified' => 'sometimes|boolean',
            'summary' => 'sometimes|array',
        ]);
        $migration = \App\Models\SiteMigration::query()
            ->where('site_id', $this->agentSite($request)->id)
            ->where('id', $data['migration_id'])
            ->firstOrFail();
        $migrations->applyOneStep($migration, $data);

        return response()->json($migrations->status($this->agentSite($request)));
    }

    public function agentSwitchAuth(Request $request, CloneMigrationService $migrations)
    {
        $data = $request->validate([
            'typed_host' => 'required|string|max:255',
            'can_manage_options' => 'required|boolean',
        ]);

        return $this->respond(fn () => $migrations->authorizeSwitch($this->agentSite($request), $data));
    }

    public function agentSwitched(Request $request, CloneMigrationService $migrations)
    {
        $data = $request->validate([
            'typed_host' => 'required|string|max:255',
            'can_manage_options' => 'required|boolean',
        ]);

        return $this->respond(fn () => $migrations->markSwitched($this->agentSite($request), $data));
    }

    public function agentRollback(Request $request, CloneMigrationService $migrations)
    {
        $data = $request->validate([
            'typed_host' => 'required|string|max:255',
            'change_count' => 'sometimes|integer|min:0',
            'changes_confirmed' => 'sometimes|boolean',
            'performed' => 'sometimes|boolean',
        ]);

        return $this->respond(fn () => $migrations->confirmRollback($this->agentSite($request), $data));
    }

    public function agentAutoRollback(Request $request, CloneMigrationService $migrations)
    {
        $data = $request->validate([
            'failed_tests' => 'required|array|min:1',
            'failed_tests.*' => 'string|max:80',
            'rolled_back' => 'sometimes|boolean',
        ]);

        return $this->respond(fn () => $migrations->markAutoRollback($this->agentSite($request), $data));
    }

    public function agentTested(Request $request, CloneMigrationService $migrations)
    {
        $data = $request->validate([
            'summary' => 'sometimes|array',
        ]);

        return $this->respond(fn () => $migrations->markTested($this->agentSite($request), $data['summary'] ?? []));
    }

    private function site(Request $request, string $id): Site
    {
        return Site::query()
            ->where('organization_id', $request->attributes->get('organization_id'))
            ->findOrFail($id);
    }

    private function agentSite(Request $request): Site
    {
        $site = $request->attributes->get('agent_site');
        if (! $site instanceof Site) {
            abort(401);
        }

        return $site;
    }

    /**
     * @param  callable(): array<string, mixed>  $callback
     */
    private function respond(callable $callback, int $status = 200)
    {
        try {
            return response()->json($callback(), $status);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
