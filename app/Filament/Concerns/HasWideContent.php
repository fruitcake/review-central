<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use Filament\Support\Enums\Width;

/**
 * A list takes the whole width of the screen, where a form or a page to read
 * keeps the panel's narrower measure: a table's columns have use for the room.
 */
trait HasWideContent
{
    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }
}
