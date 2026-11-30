<?php

declare(strict_types=1);

namespace App\SourceControl;

use App\Models\Repository;
use Filament\Forms\Components\TextInput;

/**
 * Who a commit this application pushes is by: the pull request with a
 * repository's security updates. The address is the connection's, since a host
 * shows a commit under the account whose address it carries, and each token has
 * an account of its own; the installation's is used where the connection names none.
 */
final class CommitAuthor
{
    /** The connection's setting that holds the address. */
    public const SETTING = 'commit_email';

    /**
     * The field a connection names it with, for the hosts this application can push to.
     */
    public static function field(): TextInput
    {
        return TextInput::make(self::SETTING)
            ->label(__('Commit email'))
            ->email()
            ->maxLength(255)
            ->helperText(__('The address on the commits pushed with this connection, which are the pull requests with security updates. Use the address of the token\'s own account, so the host shows them under it: for a Bitbucket access token the address ending in @bots.bitbucket.org that its page shows, for GitHub the account\'s noreply address. Left empty, the installation\'s address is used.'));
    }

    public static function name(): string
    {
        return (string) config('review.security_updates.author');
    }

    public static function email(Repository $repository): string
    {
        return $repository->integration?->setting(self::SETTING) ?? (string) config('review.security_updates.email');
    }
}
