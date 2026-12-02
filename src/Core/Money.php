<?php

declare(strict_types=1);

namespace App\Core;

/** Amounts are kept in paisa (rupees × 100). */
final class Money
{
    /** 245000 → "Rs 2,450"; paisa are shown only when there are some ("Rs 2,450.50"). */
    public static function format(int $paisa): string
    {
        $sign = $paisa < 0 ? '-' : '';
        $paisa = abs($paisa);

        return $sign . 'Rs ' . number_format($paisa / 100, $paisa % 100 === 0 ? 0 : 2);
    }
}
