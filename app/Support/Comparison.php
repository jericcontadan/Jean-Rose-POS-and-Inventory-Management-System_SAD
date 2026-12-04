<?php

namespace App\Support;

/**
 * The small line under a summary card on Sales Records: "▲ 12% vs yesterday" (Today), "▲ 12% vs day before" (a past day)
 * or "▲ 12% vs previous period" (longer periods).
 *
 * The colour depends on what the number MEANS (docs/04-business-rules.md, "Comparison colours"):
 *  - 'up'      more is good  (Total sales, Paid transactions): up = green, down = red
 *  - 'down'    less is good  (Cancelled, Refunded):            down = green, up = red
 *  - 'neutral' just a number (Discounts given):                always grey
 * Previous period 0 and now more than 0: "New" (no percentage, no division by zero). Both 0: "—".
 * More than 999% up or down: "▲ over 999% vs ..." (keeps the card short).
 */
final class Comparison
{
    /**
     * $versus: the words after the percentage, from Period::versusText() ("vs yesterday", "vs day before" or "vs previous period").
     *
     * @return array{0: string, 1: string} [text, CSS class is-good / is-bad / is-neutral]
     */
    public static function make(
        float|int|string $now,
        float|int|string $before,
        string $goodWhen = 'up',
        string $versus = 'vs previous period',
    ): array {
        $now = round((float) $now, 2);
        $before = round((float) $before, 2);

        if ($before == 0.0) {
            return $now == 0.0 ? ['—', 'is-neutral'] : ['New', self::colour('up', $goodWhen)];
        }

        $percent = (int) round(($now - $before) / $before * 100);

        if ($percent === 0) {
            return ['0% '.$versus, 'is-neutral'];
        }

        $direction = $percent > 0 ? 'up' : 'down';
        $arrow = $percent > 0 ? '▲' : '▼';

        // A very big jump (for example ₱10 yesterday, ₱5,000 today) would show a long number: cap the text.
        $amount = abs($percent) > 999 ? 'over 999%' : abs($percent).'%';

        return [$arrow.' '.$amount.' '.$versus, self::colour($direction, $goodWhen)];
    }

    // Green when the number moved the good way, red when it moved the bad way, grey for a neutral number.
    private static function colour(string $direction, string $goodWhen): string
    {
        if ($goodWhen === 'neutral') {
            return 'is-neutral';
        }

        return $direction === $goodWhen ? 'is-good' : 'is-bad';
    }
}
