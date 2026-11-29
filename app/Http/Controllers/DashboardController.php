<?php

namespace App\Http\Controllers;

use App\Services\AlertService;
use App\Services\InventoryService;
use App\Services\ReportService;
use App\Services\SaleService;
use App\Services\StockStatusService;
use App\Support\Period;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

// Dashboard: the owner's home page after login. OWNER only (route group can:owner).
// Thin controller: the numbers come from SaleService (same rules as Sales Records), AlertService and InventoryService (Insights).
class DashboardController extends Controller
{
    // The alert cards, in the order the owner should act on them.
    private const ALERT_TYPES = [StockStatusService::EXPIRED, StockStatusService::OUT, StockStatusService::NEAR, StockStatusService::LOW];

    // GET /dashboard
    public function index(SaleService $sales, AlertService $alerts, InventoryService $inventory, ReportService $reports): View
    {
        // Count the open alerts of each type (0 when a type has none).
        $groups = $alerts->openGrouped();
        $alertCounts = [];
        foreach (self::ALERT_TYPES as $type) {
            $alertCounts[$type] = isset($groups[$type]) ? $groups[$type]->count() : 0;
        }

        // The numbers the top cards compare with, the same way as the Sales Records cards (Period::previous()):
        // yesterday up to the same time of day, and last month up to the same day and time.
        $yesterday = Period::fromInput(['period' => 'today'])->previous();
        $lastMonth = Period::fromInput(['period' => 'month'])->previous();

        return view('dashboard.index', [
            'today' => Carbon::today(), // Asia/Manila (config/app.php)
            'dashboard' => $sales->dashboard(Carbon::today()),
            'previous' => [
                'today_total' => $sales->periodSummary($yesterday)['total_sales'],
                'month_total' => $sales->periodSummary($lastMonth)['total_sales'],
            ] + $sales->voidsAndDiscounts($yesterday->range()),
            'alertCounts' => $alertCounts,
            // Reorder soon and Slow movers from the last 30 days (read only, InventoryService::insights).
            'insights' => $inventory->insights(Carbon::today()),
            // Top 3 of this month: the same calculation as the Sales Summary PDF's Top 5 (ReportService::topProducts).
            'topSellers' => $reports->topProducts(Period::fromInput(['period' => 'month']), 3),
        ]);
    }
}
