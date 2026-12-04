<?php

namespace Tests\Unit;

use App\Support\Comparison;
use PHPUnit\Framework\TestCase;

// Comparison colours by meaning (docs/04-business-rules.md): the line under each Sales Records card. No database.
class ComparisonTest extends TestCase
{
    public function test_more_is_good_for_total_sales_and_paid_transactions(): void
    {
        $this->assertSame(['▲ 50% vs previous period', 'is-good'], Comparison::make(300, 200, 'up'));
        $this->assertSame(['▼ 67% vs previous period', 'is-bad'], Comparison::make(100, 300, 'up'));
    }

    public function test_less_is_good_for_cancelled_and_refunded(): void
    {
        $this->assertSame(['▼ 50% vs previous period', 'is-good'], Comparison::make(1, 2, 'down'));
        $this->assertSame(['▲ 100% vs previous period', 'is-bad'], Comparison::make(4, 2, 'down'));
    }

    public function test_discounts_are_always_grey(): void
    {
        $this->assertSame(['▲ 25% vs previous period', 'is-neutral'], Comparison::make('125.00', '100.00', 'neutral'));
        $this->assertSame(['▼ 20% vs previous period', 'is-neutral'], Comparison::make(80, 100, 'neutral'));
        $this->assertSame(['New', 'is-neutral'], Comparison::make(10, 0, 'neutral'));
    }

    public function test_the_words_after_the_percentage_are_passed_in(): void
    {
        // The words come from Period::versusText(): "vs yesterday" (Today), "vs day before" (a past day).
        $this->assertSame(['▲ 50% vs yesterday', 'is-good'], Comparison::make(300, 200, 'up', 'vs yesterday'));
        $this->assertSame(['▼ 50% vs yesterday', 'is-good'], Comparison::make(1, 2, 'down', 'vs yesterday'));
        $this->assertSame(['0% vs yesterday', 'is-neutral'], Comparison::make(150, 150, 'up', 'vs yesterday'));
        $this->assertSame(['New', 'is-good'], Comparison::make(90, 0, 'up', 'vs yesterday'));
        $this->assertSame(['—', 'is-neutral'], Comparison::make(0, 0, 'up', 'vs yesterday'));
        $this->assertSame(['▼ 57% vs day before', 'is-bad'], Comparison::make(300, 700, 'up', 'vs day before'));
        $this->assertSame(['▲ 100% vs day before', 'is-bad'], Comparison::make(2, 1, 'down', 'vs day before'));
    }

    public function test_new_dash_and_no_change(): void
    {
        // Previous 0, now more than 0: "New" (coloured as an increase for that card).
        $this->assertSame(['New', 'is-good'], Comparison::make(90, 0, 'up'));
        $this->assertSame(['New', 'is-bad'], Comparison::make(2, 0, 'down'));
        // Both 0: "—".
        $this->assertSame(['—', 'is-neutral'], Comparison::make(0, 0, 'up'));
        $this->assertSame(['—', 'is-neutral'], Comparison::make('0.00', '0.00', 'down'));
        // Same number: 0%, grey.
        $this->assertSame(['0% vs previous period', 'is-neutral'], Comparison::make(150, 150, 'up'));
        // Now 0 after something: down 100%.
        $this->assertSame(['▼ 100% vs previous period', 'is-bad'], Comparison::make(0, 90, 'up'));
    }

    // Item 28: a very big jump says "over 999%" instead of a long number.
    public function test_more_than_999_percent_is_capped(): void
    {
        $this->assertSame(['▲ over 999% vs yesterday', 'is-good'], Comparison::make(5000, 10, 'up', 'vs yesterday'));
        $this->assertSame(['▲ over 999% vs previous period', 'is-bad'], Comparison::make(1222, 12, 'down'));
        $this->assertSame(['▲ 999% vs previous period', 'is-good'], Comparison::make(1099, 100, 'up')); // exactly 999% is still shown
    }
}
