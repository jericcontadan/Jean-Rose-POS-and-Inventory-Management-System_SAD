<?php

namespace App\Http\Requests;

use App\Services\AuditService;
use App\Services\SaleService;
use App\Support\Period;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Checks a PDF download (GET /reports/{report}/pdf). OWNER only.
// The period (Today, Yesterday, This week, This month, Custom range) plus the optional filters:
//   Sales Records PDF: q, status, discount, cashier (the filter bar of Sales Records)
//   Audit log PDF:     user, action (the filters of the Audit Log page)
// Errors go into the "pdf" error bag, so the page the owner came from shows them.
class ReportRequest extends FormRequest
{
    protected $errorBag = 'pdf';

    public function authorize(): bool
    {
        // The route is already in the can:owner group; this is a second check on the server.
        return $this->user()?->can('owner') ?? false;
    }

    public function rules(): array
    {
        return Period::rules($this->all()) + [
            'q' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', Rule::in(SaleService::STATUS_FILTERS)],
            'discount' => ['nullable', Rule::in(SaleService::DISCOUNT_FILTERS)],
            'cashier' => ['nullable', 'integer', 'min:1'],
            'user' => ['nullable', 'integer', 'exists:user_account,user_id'],
            'action' => ['nullable', Rule::in(AuditService::ACTIONS)],
        ];
    }

    public function messages(): array
    {
        return Period::messages();
    }

    // The Sales Records filters that were filled in (empty ones left out).
    public function salesFilters(): array
    {
        return array_filter(
            $this->safe()->only(['q', 'status', 'discount', 'cashier']),
            fn ($value) => $value !== null && $value !== '',
        );
    }
}
