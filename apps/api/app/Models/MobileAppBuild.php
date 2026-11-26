<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MobileAppBuild extends Model
{
    protected $fillable = [
        'tenant_id',
        'requested_by',
        'platform',
        'build_type',
        'status',
        'artifact_path',
        'artifact_name',
        'artifact_size',
        'error',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'artifact_size' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function requester(): BelongsTo { return $this->belongsTo(User::class, 'requested_by'); }
}

