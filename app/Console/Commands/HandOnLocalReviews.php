<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Runners\Local\LocalReviews;
use App\Runners\Local\ManualReviews;
use Illuminate\Console\Command;

class HandOnLocalReviews extends Command
{
    protected $signature = 'review:hand-on-local';

    protected $description = 'Hand the reviews no local runner took in time, or stopped answering on, to the fallback runner, and end the reviews by hand nobody sent back';

    /**
     * A machine of someone's own is not always there: a laptop is closed, or goes
     * to sleep halfway a review. Nothing tells this server, so it looks.
     */
    public function handle(LocalReviews $reviews, ManualReviews $manual): int
    {
        // Also while the runner is turned off: what was queued or running when it
        // was still has to reach another runner.
        $handed = $reviews->sweep();

        if ($handed > 0) {
            $this->info("Handed {$handed} review(s) on to another runner.");
        }

        // A review by hand whose hold ran out: what waited for its lock starts now.
        $ended = $manual->sweep();

        if ($ended > 0) {
            $this->info("Ended {$ended} review(s) by hand that nobody sent back.");
        }

        return self::SUCCESS;
    }
}
