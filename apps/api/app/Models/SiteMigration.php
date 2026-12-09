<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

class SiteMigration extends Model
{
    use HasUuids;

    protected $fillable = [
        'organization_id', 'site_id', 'status', 'outcome', 'approval_status',
        'approval_expires_at', 'switch_authorized_at', 'pair_code_hash', 'pair_code_expires_at',
        'pair_secret_encrypted', 'source_url', 'source_path', 'target_url',
        'preserve', 'settings', 'report', 'backup', 'audit', 'stage_attempts',
        'warnings_acknowledged_at', 'maintenance_started_at', 'switched_at', 'cleanup_after', 'error',
    ];

    protected $hidden = [
        'pair_secret_encrypted',
        'pair_code_hash',
    ];

    protected function casts(): array
    {
        return [
            'preserve' => 'array',
            'settings' => 'array',
            'report' => 'array',
            'backup' => 'array',
            'audit' => 'array',
            'approval_expires_at' => 'datetime',
            'switch_authorized_at' => 'datetime',
            'pair_code_expires_at' => 'datetime',
            'warnings_acknowledged_at' => 'datetime',
            'maintenance_started_at' => 'datetime',
            'switched_at' => 'datetime',
            'cleanup_after' => 'datetime',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function setPairSecret(string $secret): void
    {
        $this->pair_secret_encrypted = Crypt::encryptString($secret);
    }

    public function pairSecret(): ?string
    {
        if (! $this->pair_secret_encrypted) {
            return null;
        }

        return Crypt::decryptString($this->pair_secret_encrypted);
    }
}
