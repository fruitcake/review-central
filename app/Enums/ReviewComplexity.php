<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How much a pull request asks of its review: a simple or normal one runs at the
 * team's effort and model for one, a complex one at those for a complex one.
 */
enum ReviewComplexity: string
{
    case Simple = 'simple';
    case Normal = 'normal';
    case Complex = 'complex';

    public function text(): string
    {
        return match ($this) {
            self::Simple => __('Simple'),
            self::Normal => __('Normal'),
            self::Complex => __('Complex'),
        };
    }
}
