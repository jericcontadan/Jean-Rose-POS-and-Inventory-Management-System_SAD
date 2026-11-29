<?php

namespace App\Http\Controllers;

use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

// Audit Log (screen 13, FR-09). OWNER only (route group can:owner).
// READ ONLY: this controller only has index(). There is no edit or delete, on purpose (T18).
// Download PDF on this page: the Audit log PDF with the same dates and filters (ReportController).
class AuditLogController extends Controller
{
    public function __construct(private AuditService $audit)
    {
    }

    // GET /audit-log?from=2026-11-01&to=2026-11-12&user=3&action=SALE
    // All filters are optional and work together. No dates = today in Asia/Manila.
    // Live search asks for audit._live (only the parts that change), see Controller::pageOrLive().
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            // To may not be before From (only checked when From is filled).
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'user' => ['nullable', 'integer', 'exists:user_account,user_id'],
            'action' => ['nullable', 'in:'.implode(',', AuditService::ACTIONS)],
        ]);

        // Only one date filled: use the same day for the other one.
        $fromText = $filters['from'] ?? $filters['to'] ?? null;
        $toText = $filters['to'] ?? $filters['from'] ?? null;

        $from = $fromText ? Carbon::createFromFormat('Y-m-d', $fromText)->startOfDay() : Carbon::today();
        $to = $toText ? Carbon::createFromFormat('Y-m-d', $toText)->startOfDay() : Carbon::today();

        $userId = isset($filters['user']) ? (int) $filters['user'] : null;
        $action = $filters['action'] ?? null;

        return $this->pageOrLive($request, 'audit.index', 'audit._live', [
            'from' => $from,
            'to' => $to,
            'userId' => $userId,
            'action' => $action,
            'actions' => AuditService::ACTIONS,
            'users' => $this->audit->usersForFilter(),
            'rows' => $this->audit->search($from, $to, $userId, $action),
        ]);
    }
}
