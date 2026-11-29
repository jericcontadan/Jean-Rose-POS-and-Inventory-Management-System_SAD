<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Read-only record of who did what (table audit_log).
// Only AuditService::log() writes rows (see docs/08-architecture.md).
class AuditLog extends Model
{
    protected $table = 'audit_log';
    protected $primaryKey = 'audit_log_id';
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    // Module shown on the Audit Log page and in the Audit Log PDF.
    // A login or logout is about the account, not about sales, so it shows "Account".
    // Display only: the stored value (module ENUM 'SALES' / 'INVENTORY') is never changed.
    public function moduleLabel(): string
    {
        return in_array($this->action_type, ['LOGIN', 'LOGOUT'], true) ? 'Account' : (string) $this->module;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(UserAccount::class, 'user_id', 'user_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_id', 'sale_id');
    }
}
