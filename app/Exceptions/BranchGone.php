<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A sandbox that clones for itself did not find the branch it was to review on
 * the host: removed, such as with its pull request's merge, before it could read it.
 */
class BranchGone extends CheckoutFailed {}
