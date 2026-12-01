<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Runners\Local\LocalReviews;
use App\Runners\LocalRunner;
use Illuminate\Console\Command;

class HandOnLocalReviews extends Command
{
    protected $signature = 'review:hand-on-local';

    protected $description = 'Hand the reviews no local runner took in time, or stopped answering on, to the fallback runner';

    /**
     * A machine of someone's own is not always there: a laptop is closed, or goes
     * to sleep halfway a review. Nothing tells this server, so it looks.
     */
    public function handle(LocalRunner $runner, LocalReviews $reviews): int
    {
        if (! $runner->available()) {
            return self::SUCCESS;
        }

        $handed = $reviews->sweep();

        if ($handed > 0) {
            $this->info("Handed {$handed} review(s) on to another runner.");
        }

        return self::SUCCESS;
    }
}
