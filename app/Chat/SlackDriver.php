<?php

declare(strict_types=1);

namespace App\Chat;

use App\Connections\ExplainsSetup;
use App\Connections\Fields\Secret;
use App\Connections\NotificationDriver;
use App\Enums\Language;
use App\Exceptions\ConnectionFailed;
use App\Models\Connection;
use App\Support\SetupGuide;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A Slack channel, posted in by the team's own Slack app with its bot token.
 */
class SlackDriver implements ExplainsSetup, NotificationDriver
{
    /** Slack's method that posts a message, as the app's bot. */
    public const POST_MESSAGE = 'https://slack.com/api/chat.postMessage';

    /** Slack's method that says whose a token is: what "Test" asks. */
    public const AUTH_TEST = 'https://slack.com/api/auth.test';

    public function label(): string
    {
        return 'Slack';
    }

    public function credentialFields(): array
    {
        return [
            Secret::make('bot_token')
                ->label(__('Bot token'))
                ->helperText(__('The Bot User OAuth Token of a Slack app with the chat:write scope, which starts with xoxb-. "How to get this" walks through making that app.'))
                ->regex('/^xoxb-[A-Za-z0-9-]+$/')
                ->validationMessages(['regex' => __('A bot token starts with xoxb-. A user token (xoxp-) or an app-level token (xapp-) cannot post as the app.')])
                ->maxLength(255),
        ];
    }

    public function settingFields(): array
    {
        return [
            TextInput::make('channel')
                ->label(__('Channel'))
                ->helperText(__('The channel\'s ID, under the channel\'s name → About, at the bottom, such as C0123456789; or a public channel\'s name, such as #security. Invite the app to it first: type /invite @ followed by its name in the channel.'))
                ->placeholder('C0123456789')
                ->regex('/^#?[A-Za-z0-9._-]{1,80}$/')
                ->validationMessages(['regex' => __('A channel ID such as C0123456789, or a channel name such as #security, without spaces.')])
                ->required(),
            Select::make('language')
                ->label(__('Language of the messages'))
                ->options(Language::options())
                ->placeholder(__('English')),
            Toggle::make('security_digest')
                ->label(__('Daily security overview'))
                ->default(true)
                ->helperText(__('Every morning at nine, in this team\'s time zone: what the night\'s audit of the Composer packages found, the advisories that are new and those that were resolved since the day before, what stands open per repository, and what needs someone. Nothing is posted on a morning with nothing to tell. The audit itself is turned on per source control connection.')),
        ];
    }

    public function test(Connection $connection): void
    {
        // Without a body: an empty JSON one is [], which Slack refuses as not an object.
        $this->refuses(Http::timeout(15)
            ->withToken((string) $connection->credential('bot_token'))
            ->asForm()
            ->post(self::AUTH_TEST)
            ->throw());
    }

    public function post(Connection $connection, string $text, array $blocks): void
    {
        $this->refuses($this->call($connection, self::POST_MESSAGE, [
            'channel' => ltrim(trim((string) $connection->setting('channel')), '#'),
            'text' => $text,
            'blocks' => $blocks,
            'unfurl_links' => false,
            'unfurl_media' => false,
        ]));
    }

    public function language(Connection $connection): ?string
    {
        return $connection->setting('language');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function call(Connection $connection, string $method, array $data): Response
    {
        return Http::timeout(15)
            ->withToken((string) $connection->credential('bot_token'))
            ->post($method, $data)
            ->throw();
    }

    /**
     * Slack answers 200 also when it refuses, with ok false and why.
     *
     * @throws ConnectionFailed
     */
    protected function refuses(Response $response): void
    {
        if ($response->json('ok') !== true) {
            throw new ConnectionFailed(self::explain((string) $response->json('error', 'unknown_error')));
        }
    }

    /**
     * What Slack's refusal means, and what to do about it.
     */
    public static function explain(string $error): string
    {
        return match ($error) {
            'not_in_channel' => __('The app is not in the channel. In Slack, open the channel and type /invite @ followed by the app\'s name.'),
            'channel_not_found' => __('Slack knows no such channel. Use the channel\'s ID, found under the channel\'s name → About, or invite the app to it first when it is private.'),
            'is_archived' => __('The channel is archived. Choose another one.'),
            'invalid_auth', 'not_authed', 'token_revoked', 'account_inactive' => __('Slack does not take the bot token. Copy it again from the app\'s OAuth & Permissions page; it starts with xoxb-.'),
            'missing_scope' => __('The app may not post. Add the chat:write scope under OAuth & Permissions, reinstall the app, and paste the new token.'),
            default => __('Slack refused the message: :error.', ['error' => $error]),
        };
    }

    /**
     * How to make the Slack app whose bot posts in the channel.
     */
    public function setupGuide(): SetupGuide
    {
        return new SetupGuide(
            title: __('A Slack app for the notifications'),
            url: 'https://api.slack.com/apps?new_app=1',
            linkLabel: __('Slack\'s app page'),
            steps: [
                __('Open Slack\'s app page, choose **Create New App** → **From scratch**, name it (for instance *Review Central*) and pick your workspace.'),
                __('Under **OAuth & Permissions** → **Scopes** → **Bot Token Scopes**, add `chat:write`.'),
                __('At the top of that page, choose **Install to Workspace** and allow it.'),
                __('Copy the **Bot User OAuth Token**, which starts with `xoxb-`, and paste it here.'),
                __('In Slack, open the channel the messages should go to and type `/invite @` followed by the app\'s name. A private channel needs this; for a public one it is the surest way too.'),
                __('Fill in the channel: its ID is under the channel\'s name → **About**, at the bottom, and starts with `C`. A public channel\'s name, such as `#security`, works too, but breaks when it is renamed.'),
                __('Save, and use **Post the security overview now** to see it arrive.'),
            ],
            permissions: [
                '`chat:write`' => __('to post in the channels the app was invited to. It reads nothing.'),
            ],
            notes: [
                __('The token is kept encrypted, and only used to post here.'),
            ],
        );
    }
}
