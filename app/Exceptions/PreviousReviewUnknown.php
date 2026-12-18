<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The review before a run was not known when the run was published, so its
 * comment cannot say what changed since.
 */
class PreviousReviewUnknown extends RuntimeException {}
