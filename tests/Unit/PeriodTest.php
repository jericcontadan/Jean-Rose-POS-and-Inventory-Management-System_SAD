<?php

namespace Tests\Unit;

use App\Support\Period;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

// The period rules (docs/04-business-rules.md, "Periods"): quick buttons, "previous period" and the date checks.
// Uses the Laravel TestCase only for the app timezone (Asia/Manila) and the Validator. No database.
class PeriodTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // [from, to] as text, to compare easily.
    private function days(Period $period): array
    {
        return [$period->from->format('Y-m-d'), $period->to->format('Y-m-d')];
    }

    private function custom(string $from, string $to): Period
    {
        return Period::fromInput(['period' => 'custom', 'from' => $from, 'to' => $to]);
    }

    public function test_quick_buttons(): void
    {
        Carbon::setTestNow('2026-11-25 10:00:00'); // Wednesday

        $this->assertSame(['2026-11-25', '2026-11-25'], $this->days(Period::fromInput([])));              // nothing = today
        $this->assertSame(['2026-11-25', '2026-11-25'], $this->days(Period::fromInput(['period' => 'today'])));
        $this->assertSame(['2026-11-24', '2026-11-24'], $this->days(Period::fromInput(['period' => 'yesterday'])));
        $this->assertSame(['2026-11-23', '2026-11-25'], $this->days(Period::fromInput(['period' => 'week'])));  // Monday to today
        $this->assertSame(['2026-11-01', '2026-11-25'], $this->days(Period::fromInput(['period' => 'month']))); // 1st to today
        $this->assertSame(['2026-11-10', '2026-11-10'], $this->days(Period::fromInput(['date' => '2026-11-10']))); // old ?date=
    }

    public function test_week_starts_on_monday_even_on_sunday(): void
    {
        Carbon::setTestNow('2026-11-29 18:00:00'); // Sunday

        $this->assertSame(['2026-11-23', '2026-11-29'], $this->days(Period::fromInput(['period' => 'week'])));
    }

    public function test_previous_period(): void
    {
        // This month so far -> the same days of last month.
        Carbon::setTestNow('2026-11-29 10:00:00');
        $this->assertSame(['2026-10-01', '2026-10-29'], $this->days(Period::fromInput(['period' => 'month'])->previous()));

        // Last month is shorter: stop at its last day.
        Carbon::setTestNow('2027-03-30 10:00:00');
        $this->assertSame(['2027-02-01', '2027-02-28'], $this->days(Period::fromInput(['period' => 'month'])->previous()));

        // The 1st of the month: the 1st of last month (month rule, not "the day before").
        Carbon::setTestNow('2026-11-01 10:00:00');
        $this->assertSame(['2026-10-01', '2026-10-01'], $this->days(Period::fromInput(['period' => 'month'])->previous()));

        // A full calendar month -> the full month before it.
        Carbon::setTestNow('2026-11-29 10:00:00');
        $this->assertSame(['2026-09-01', '2026-09-30'], $this->days($this->custom('2026-10-01', '2026-10-31')->previous()));

        // This week so far (Mon-Wed) -> the same days of last week.
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->assertSame(['2026-11-16', '2026-11-18'], $this->days(Period::fromInput(['period' => 'week'])->previous()));

        // One day -> the day before.
        $this->assertSame(['2026-11-24', '2026-11-24'], $this->days(Period::fromInput(['period' => 'today'])->previous()));
        $this->assertSame(['2026-11-09', '2026-11-09'], $this->days(Period::fromInput(['date' => '2026-11-10'])->previous()));

        // Any other custom range -> the same number of days just before it.
        $this->assertSame(['2026-11-05', '2026-11-09'], $this->days($this->custom('2026-11-10', '2026-11-14')->previous()));
    }

    // [first moment, last moment] of range(), as text.
    private function moments(Period $period): array
    {
        return array_map(fn ($moment) => $moment->format('Y-m-d H:i:s'), $period->range());
    }

    public function test_periods_with_today_compare_up_to_the_same_time_of_day(): void
    {
        Carbon::setTestNow('2026-11-25 12:58:30'); // Wednesday, 12:58 PM

        // Today until 12:58 PM -> yesterday until 12:58 PM.
        $this->assertSame(['2026-11-24 00:00:00', '2026-11-24 12:58:30'], $this->moments(Period::fromInput([])->previous()));
        $this->assertSame(['2026-11-24 00:00:00', '2026-11-24 12:58:30'], $this->moments(Period::fromInput(['date' => '2026-11-25'])->previous()));
        // This week (Mon to Wed 12:58 PM) -> last Monday to last Wednesday 12:58 PM.
        $this->assertSame(['2026-11-16 00:00:00', '2026-11-18 12:58:30'], $this->moments(Period::fromInput(['period' => 'week'])->previous()));
        // This month (Nov 1 to 25, 12:58 PM) -> Oct 1 to Oct 25 12:58 PM.
        $this->assertSame(['2026-10-01 00:00:00', '2026-10-25 12:58:30'], $this->moments(Period::fromInput(['period' => 'month'])->previous()));
        // A custom range ending today includes today too.
        $this->assertSame(['2026-11-14 00:00:00', '2026-11-19 12:58:30'], $this->moments($this->custom('2026-11-20', '2026-11-25')->previous()));

        // Periods that do NOT include today compare whole days.
        $this->assertSame(['2026-11-23 00:00:00', '2026-11-23 23:59:59'], $this->moments(Period::fromInput(['period' => 'yesterday'])->previous()));
        $this->assertSame(['2026-11-05 00:00:00', '2026-11-09 23:59:59'], $this->moments($this->custom('2026-11-10', '2026-11-14')->previous()));
        $this->assertSame(['2026-09-01 00:00:00', '2026-09-30 23:59:59'], $this->moments($this->custom('2026-10-01', '2026-10-31')->previous()));

        // The period itself always goes to the end of its last day (there are no sales after now anyway).
        $this->assertSame(['2026-11-25 00:00:00', '2026-11-25 23:59:59'], $this->moments(Period::fromInput([])));

        // Last month is shorter (Mar 30 -> Feb has no 30th): stop at Feb 28 and count that whole day.
        Carbon::setTestNow('2027-03-30 09:15:00');
        $this->assertSame(['2027-02-01 00:00:00', '2027-02-28 23:59:59'], $this->moments(Period::fromInput(['period' => 'month'])->previous()));
        // Feb 28 exists in January: Jan 1 to Jan 28 until the same time.
        Carbon::setTestNow('2027-02-28 09:15:00');
        $this->assertSame(['2027-01-01 00:00:00', '2027-01-28 09:15:00'], $this->moments(Period::fromInput(['period' => 'month'])->previous()));
    }

    public function test_today_says_vs_yesterday_a_past_day_says_vs_day_before(): void
    {
        Carbon::setTestNow('2026-11-25 12:58:30');

        // Today (button, nothing chosen, or ?date= of today): "vs yesterday".
        $this->assertSame('vs yesterday', Period::fromInput([])->versusText());
        $this->assertSame('vs yesterday', Period::fromInput(['period' => 'today'])->versusText());
        $this->assertSame('vs yesterday', Period::fromInput(['date' => '2026-11-25'])->versusText());
        // A past day (Yesterday button, ?date=, a custom range of one day): "vs day before".
        $this->assertSame('vs day before', Period::fromInput(['period' => 'yesterday'])->versusText());
        $this->assertSame('vs day before', Period::fromInput(['date' => '2026-11-10'])->versusText());
        $this->assertSame('vs day before', $this->custom('2026-11-10', '2026-11-10')->versusText());
        // Longer periods: "vs previous period".
        $this->assertSame('vs previous period', Period::fromInput(['period' => 'week'])->versusText());
        $this->assertSame('vs previous period', Period::fromInput(['period' => 'month'])->versusText());
        $this->assertSame('vs previous period', $this->custom('2026-11-10', '2026-11-14')->versusText());
    }

    public function test_labels_links_and_file_names(): void
    {
        Carbon::setTestNow('2026-11-25 10:00:00');

        $week = Period::fromInput(['period' => 'week']);
        $this->assertSame('This week · Nov 23 – Nov 25, 2026', $week->label());
        $this->assertSame('This week: 11/23/2026 to 11/25/2026', $week->pdfText());
        $this->assertSame('2026-11-23 to 2026-11-25', $week->text());
        $this->assertSame('2026-11-23_to_2026-11-25', $week->fileSuffix());
        $this->assertSame(['period' => 'week'], $week->query());
        $this->assertFalse($week->isSingleDay());
        $this->assertSame(3, $week->days());

        $this->assertSame('Today · Wednesday, November 25, 2026', Period::fromInput([])->label());
        $this->assertSame(['date' => '2026-11-10'], Period::fromInput(['date' => '2026-11-10'])->query());
        $this->assertSame('Dec 28, 2025 – Jan 3, 2026', $this->custom('2025-12-28', '2026-01-03')->label());
        $this->assertSame(['period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-15'], $this->custom('2026-11-01', '2026-11-15')->query());
    }

    public function test_matching_button_lights_up(): void
    {
        Carbon::setTestNow('2026-11-25 10:00:00');

        $this->assertTrue(Period::fromInput(['date' => '2026-11-25'])->matches('today')); // ?date=today -> Today
        $this->assertFalse(Period::fromInput(['date' => '2026-11-25'])->matches('custom'));
        $this->assertTrue($this->custom('2026-11-02', '2026-11-05')->matches('custom'));
        $this->assertTrue(Period::fromInput(['period' => 'month'])->matches('month'));
    }

    // Item 7: only the button that was tapped is pink, even when two buttons have the same days.
    public function test_only_one_button_lights_up_on_the_1st_and_on_mondays(): void
    {
        $lit = fn (Period $period) => array_values(array_filter(
            ['today', 'yesterday', 'week', 'month', 'custom'], fn ($key) => $period->matches($key)));

        Carbon::setTestNow('2026-12-01 10:00:00'); // the 1st (a Tuesday): Today and This month are the same day
        $this->assertSame(['today'], $lit(Period::fromInput(['period' => 'today'])));
        $this->assertSame(['month'], $lit(Period::fromInput(['period' => 'month'])));
        $this->assertSame(['today'], $lit(Period::fromInput([]))); // nothing chosen = Today

        Carbon::setTestNow('2026-11-23 10:00:00'); // a Monday: Today and This week are the same day
        $this->assertSame(['today'], $lit(Period::fromInput(['period' => 'today'])));
        $this->assertSame(['week'], $lit(Period::fromInput(['period' => 'week'])));
        // A custom range with exactly those days lights only ONE button (the first that matches).
        $this->assertSame(['today'], $lit($this->custom('2026-11-23', '2026-11-23')));
    }

    public function test_validation_rules(): void
    {
        Carbon::setTestNow('2026-11-25 10:00:00');
        $errors = fn (array $input) => Validator::make($input, Period::rules($input), Period::messages())->errors()->toArray();

        $this->assertSame([], $errors(['period' => 'week']));
        $this->assertSame([], $errors(['period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-25']));
        $this->assertArrayHasKey('period', $errors(['period' => 'fortnight']));
        $this->assertSame(['from', 'to'], array_keys($errors(['period' => 'custom'])));
        $this->assertSame(["The To date can't be before the From date."], $errors(['period' => 'custom', 'from' => '2026-11-10', 'to' => '2026-11-01'])['to']);
        $this->assertSame(["Dates can't be in the future."], $errors(['period' => 'custom', 'from' => '2026-11-10', 'to' => '2026-11-26'])['to']);
        $this->assertSame(['Choose a range of 366 days or less.'], $errors(['period' => 'custom', 'from' => '2025-11-24', 'to' => '2026-11-25'])['to']);
        $this->assertSame([], $errors(['period' => 'custom', 'from' => '2025-11-25', 'to' => '2026-11-25'])); // exactly 366 days
        $this->assertArrayHasKey('date', $errors(['date' => 'abc']));
    }
}
