<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * A date period for the PDF reports and the Sales Records page (docs/04-business-rules.md, "Periods").
 *
 * Quick buttons: Today, Yesterday, This week (Monday to today), This month (the 1st to today) or a Custom range.
 * The old "?date=2026-11-29" link still works: it is a custom range of one day.
 * This class only works with dates (Asia/Manila, the app timezone). It never reads the database.
 */
final class Period
{
    // The values of ?period= (the quick buttons)
    public const KEYS = ['today', 'yesterday', 'week', 'month', 'custom'];

    // Longest custom range allowed (a PDF of more than a year would be too big and too slow).
    public const MAX_DAYS = 366;

    // Names shown before the dates ("This week · Nov 23 – Nov 29, 2026"). A custom range shows only its dates.
    private const NAMES = ['today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'This week', 'month' => 'This month'];

    private function __construct(
        public readonly string $key,  // today, yesterday, week, month or custom
        public readonly Carbon $from, // first day (00:00)
        public readonly Carbon $to,   // last day (00:00), the same as $from for one day
        // Only on a previous period: the last moment counted on the last day (null = the whole last day).
        public readonly ?Carbon $until = null,
    ) {
    }

    /**
     * Validation rules for ?period=, ?from=, ?to= and the old ?date=.
     * $input is the request input; it is needed to check the length of a custom range.
     */
    public static function rules(array $input): array
    {
        $from = $input['from'] ?? null;

        return [
            'period' => ['nullable', Rule::in(self::KEYS)],
            'from' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'before_or_equal:today',
                Rule::when(self::isDate($from), 'after_or_equal:from'),
                // At most MAX_DAYS days from From to To (both days counted).
                function (string $attribute, mixed $value, Closure $fail) use ($from) {
                    if (self::isDate($from) && self::isDate($value)
                        && self::day($from)->diffInDays(self::day($value)) + 1 > self::MAX_DAYS) {
                        $fail('Choose a range of '.self::MAX_DAYS.' days or less.');
                    }
                },
            ],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    // Friendly messages for rules().
    public static function messages(): array
    {
        return [
            'period.in' => 'Choose a period.',
            'from.required_if' => 'Enter the From date of the custom range.',
            'to.required_if' => 'Enter the To date of the custom range.',
            'from.date_format' => 'Enter a valid From date.',
            'to.date_format' => 'Enter a valid To date.',
            'from.before_or_equal' => "Dates can't be in the future.",
            'to.before_or_equal' => "Dates can't be in the future.",
            'to.after_or_equal' => "The To date can't be before the From date.",
            'date.date_format' => 'Enter a valid date.',
        ];
    }

    // Build the period from VALIDATED input. Nothing chosen = today.
    public static function fromInput(array $data): self
    {
        $today = Carbon::today();
        $key = $data['period'] ?? null;

        // Old links: ?date=2026-11-29 is one day.
        if ($key === null && ! empty($data['date'])) {
            $day = self::day($data['date']);

            return new self('custom', $day, $day->copy());
        }

        return match ($key) {
            'yesterday' => new self('yesterday', $today->copy()->subDay(), $today->copy()->subDay()),
            'week' => new self('week', $today->copy()->startOfWeek(Carbon::MONDAY), $today),
            'month' => new self('month', $today->copy()->startOfMonth(), $today),
            // Only one date filled: use it for both.
            'custom' => new self(
                'custom',
                self::day($data['from'] ?? $data['to'] ?? $today->format('Y-m-d')),
                self::day($data['to'] ?? $data['from'] ?? $today->format('Y-m-d')),
            ),
            default => new self('today', $today, $today->copy()),
        };
    }

    // true when the period is one day (the End-of-day summary is only shown then).
    public function isSingleDay(): bool
    {
        return $this->from->equalTo($this->to);
    }

    // true when the last day is today (Today, This week, This month, or a custom range ending today).
    // Such a period only has the sales made up to now.
    public function includesToday(): bool
    {
        return $this->to->isToday();
    }

    // The words after the percentage on the Sales Records cards:
    // "vs yesterday" for Today, "vs day before" for a past day (Yesterday, ?date=...), "vs previous period" for longer periods.
    public function versusText(): string
    {
        if (! $this->isSingleDay()) {
            return 'vs previous period';
        }

        return $this->includesToday() ? 'vs yesterday' : 'vs day before';
    }

    // Number of days, both ends counted (Nov 23 to Nov 29 = 7).
    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    // true when the button $key should be pink. Only ONE button is ever pink (see activeKey()).
    public function matches(string $key): bool
    {
        return $this->activeKey() === $key;
    }

    // The button that lights up for this period:
    //  - a quick button that was tapped: that button only. (On the 1st, Today and This month have the same days,
    //    and on a Monday Today and This week do; without this rule both buttons would be pink.)
    //  - a custom range or an old ?date= link: the first quick button with exactly the same days, else Custom range.
    public function activeKey(): string
    {
        $presets = ['today', 'yesterday', 'week', 'month'];

        if (in_array($this->key, $presets, true)) {
            return $this->key;
        }

        foreach ($presets as $preset) {
            $days = self::fromInput(['period' => $preset]);
            if ($this->from->equalTo($days->from) && $this->to->equalTo($days->to)) {
                return $preset;
            }
        }

        return 'custom';
    }

    /**
     * The period the summary cards compare with ("vs previous period"):
     *  - This week so far          -> the same days of last week (Mon-Wed -> last Mon-Wed)
     *  - This month so far         -> the same days of last month, never past its last day (Mar 1-30 -> Feb 1-28)
     *  - a full calendar month     -> the full month before it (Oct 1-31 -> Sep 1-30)
     *  - one day                   -> the day before
     *  - any other custom range    -> the same number of days just before it
     * When this period includes today, it only has the sales made up to now, so the previous period stops at the
     * SAME TIME OF DAY on its last day: Today until 12:58 PM -> yesterday until 12:58 PM; This week (Mon to Wed 12:58 PM)
     * -> last Monday to last Wednesday 12:58 PM. Exception: when last month is shorter (Mar 30 -> Feb has no 30th),
     * the previous period stops at its last day and that whole day counts.
     */
    public function previous(): self
    {
        if ($this->key === 'week') {
            return $this->previousUntilSameTime($this->from->copy()->subWeek(), $this->to->copy()->subWeek());
        }

        if ($this->key === 'month' || $this->isFullMonth()) {
            $start = $this->from->copy()->subMonthNoOverflow()->startOfMonth();
            $lastDay = $start->copy()->endOfMonth()->startOfDay();
            $end = $start->copy()->addDays($this->to->day - 1);

            if ($end->greaterThan($lastDay)) {
                return new self('custom', $start, $lastDay); // last month is shorter: its whole last day
            }

            return $this->previousUntilSameTime($start, $end);
        }

        if ($this->isSingleDay()) {
            $day = $this->from->copy()->subDay();

            return $this->previousUntilSameTime($day, $day->copy());
        }

        return $this->previousUntilSameTime($this->from->copy()->subDays($this->days()), $this->from->copy()->subDay());
    }

    // [start of the first day, end of the last day] for whereBetween('sale_datetime', ...).
    // A previous period of a period that includes today ends at the same time of day as now (see previous()).
    public function range(): array
    {
        return [$this->from->copy()->startOfDay(), $this->until?->copy() ?? $this->to->copy()->endOfDay()];
    }

    // Shown on the page: "Today · Sunday, November 29, 2026" or "This week · Nov 23 – Nov 29, 2026".
    public function label(): string
    {
        $dates = $this->isSingleDay() ? $this->from->format('l, F j, Y') : $this->shortRange();
        $name = self::NAMES[$this->key] ?? null;

        return $name ? $name.' · '.$dates : $dates;
    }

    // Shown in the PDF header (dates as m/d/Y, docs/04): "This week: 11/23/2026 to 11/29/2026".
    public function pdfText(): string
    {
        $dates = $this->isSingleDay()
            ? $this->from->format('m/d/Y')
            : $this->from->format('m/d/Y').' to '.$this->to->format('m/d/Y');
        $name = self::NAMES[$this->key] ?? null;

        return $name ? $name.': '.$dates : $dates;
    }

    // Used in the audit log details: "2026-11-23 to 2026-11-29".
    public function text(): string
    {
        return $this->from->format('Y-m-d').' to '.$this->to->format('Y-m-d');
    }

    // Used in the file name: "2026-11-23_to_2026-11-29".
    public function fileSuffix(): string
    {
        return $this->from->format('Y-m-d').'_to_'.$this->to->format('Y-m-d');
    }

    // The query string that brings this period back (page links, filters, Download PDF).
    public function query(): array
    {
        if ($this->key !== 'custom') {
            return ['period' => $this->key];
        }

        if ($this->isSingleDay()) {
            return ['date' => $this->from->format('Y-m-d')];
        }

        return ['period' => 'custom', 'from' => $this->from->format('Y-m-d'), 'to' => $this->to->format('Y-m-d')];
    }

    // The previous period from $start to $end. If this period includes today, the last day stops at the time of now.
    private function previousUntilSameTime(Carbon $start, Carbon $end): self
    {
        $until = $this->includesToday() ? $end->copy()->setTimeFrom(Carbon::now()) : null;

        return new self('custom', $start, $end, $until);
    }

    // true for the 1st to the last day of the same month.
    private function isFullMonth(): bool
    {
        return $this->from->day === 1 && $this->to->equalTo($this->from->copy()->endOfMonth()->startOfDay());
    }

    // "Nov 23 – Nov 29, 2026" (same year) or "Dec 28, 2025 – Jan 3, 2026".
    private function shortRange(): string
    {
        $start = $this->from->year === $this->to->year ? $this->from->format('M j') : $this->from->format('M j, Y');

        return $start.' – '.$this->to->format('M j, Y');
    }

    private static function day(string $value): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
    }

    private static function isDate(mixed $value): bool
    {
        return is_string($value) && Carbon::canBeCreatedFromFormat($value, 'Y-m-d');
    }
}
