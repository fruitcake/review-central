<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Who may review a pull request by hand, in their own setup, and have the review
 * posted as the pull request's own. What comes back is posted as the review, and
 * can approve: the tenant says whom it trusts with that.
 */
enum ManualReviewAccess: string
{
    /** Only the tenant's admins. */
    case Admins = 'admins';

    /** The admins, and whoever works on the repository, as My work counts it. */
    case Contributors = 'contributors';

    /** Everyone in the tenant. */
    case Members = 'members';

    public function label(): string
    {
        return match ($this) {
            self::Admins => __('Only the admins'),
            self::Contributors => __('The admins, and who works on the repository'),
            self::Members => __('Everyone in this team'),
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $case): array => [$case->value => $case->label()])->all();
    }
}
