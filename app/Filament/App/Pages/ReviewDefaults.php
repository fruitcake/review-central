<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Enums\Language;
use App\Enums\ReviewCommandAccess;
use App\Exceptions\ConnectionFailed;
use App\Filament\Components\ReviewSettingsForm;
use App\Filament\Components\SetupGuideAction;
use App\Filament\CurrentTenant;
use App\Filament\TenantRole;
use App\Services\ReviewSettings;
use App\Services\SecurityDigest;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Throwable;

/**
 * The tenant's review settings: which reviewer runs, at what model and effort, for
 * every repository that does not set its own; and who may start a review by
 * commenting `/review`, which holds for all its repositories.
 *
 * @property-read Schema $form
 */
class ReviewDefaults extends Page
{
    /** The tenant's review settings are its admins' to change. */
    public static function canAccess(): bool
    {
        return TenantRole::isAdmin();
    }

    protected static ?string $slug = 'review-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static ?int $navigationSort = 35;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $tenant = CurrentTenant::get();

        $this->form->fill(ReviewSettingsForm::state(ReviewSettings::defaults($tenant)) + [
            'review_command' => $tenant->review_command->value,
            'review_command_accounts' => $tenant->review_command_accounts ?? [],
            'review_forks' => $tenant->review_forks,
            'slack_enabled' => $tenant->slack_enabled,
            'slack_bot_token' => $tenant->slack_bot_token,
            'slack_channel' => $tenant->slack_channel,
            'slack_language' => $tenant->slack_language,
        ]);
    }

    public function getTitle(): string|Htmlable
    {
        return __('Review defaults');
    }

    public static function getNavigationLabel(): string
    {
        return __('Review defaults');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('For every repository of :team that does not set its own: which reviewer runs, and at which model and effort. The AI providers hold only the keys.', ['team' => CurrentTenant::get()->name]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Who reviews'))->schema(ReviewSettingsForm::fields()),
                Section::make(__('Trusted accounts'))
                    ->description(__('For every repository of this team. The accounts whose pull requests a repository that reviews only theirs reviews by itself, and who may comment /review when only they may. The others\' pull requests wait under Pull requests for someone here to start them.'))
                    ->schema([
                        TagsInput::make('review_command_accounts')
                            ->label(__('Accounts'))
                            ->helperText(__('Bitbucket nicknames or GitHub user names, as in the address of their profile, or account IDs. A display name is not enough: anyone can take any.'))
                            ->placeholder(__('Add an account'))
                            ->required(fn (Get $get): bool => $get('review_command') === ReviewCommandAccess::Listed->value),
                    ]),
                Section::make(__('Starting a review by comment'))
                    ->description(__('For every repository of this team. Commenting /review on a pull request starts a review of it. On a repository outside contributors can comment on, that is anyone spending this team\'s budget. On a repository that reviews only the trusted accounts\' pull requests, only they can. A review still starts on every push, and from this panel, whatever this says.'))
                    ->schema([
                        Select::make('review_command')
                            ->label(__('Who may comment /review'))
                            ->options(ReviewCommandAccess::options())
                            ->required()
                            ->live(),
                    ]),
                Section::make(__('Pull requests from forks'))
                    ->description(__('For every repository of this team. A pull request from a fork is anyone\'s code: reviewed, it runs in the sandbox with this team\'s AI key and on its budget. Off, such a pull request is reviewed only when someone here starts it from this panel. Only GitHub keeps a fork\'s head in the repository itself; on Bitbucket a fork\'s pull request can be reviewed from the diff alone, as a trial.'))
                    ->schema([
                        Toggle::make('review_forks')
                            ->label(__('Review pull requests from forks by themselves, on a push and on a comment')),
                    ]),
                Section::make(__('Security overview in Slack'))
                    ->description(__('Every morning at nine, in this team\'s time zone, your own Slack app posts what the night\'s audit of the Composer packages found in a channel you choose: the advisories that are new and those that were resolved since the day before, what stands open per repository, and what needs someone. Nothing is posted on a morning with nothing to tell. The audit itself is turned on per source control connection.'))
                    ->schema([
                        Toggle::make('slack_enabled')
                            ->label(__('Post the security overview to Slack'))
                            ->live(),
                        TextInput::make('slack_bot_token')
                            ->label(__('Bot token'))
                            ->helperText(__('The Bot User OAuth Token of a Slack app with the chat:write scope, which starts with xoxb-. "How to get this" walks through making that app.'))
                            ->hintAction(SetupGuideAction::make(SecurityDigest::setupGuide(), 'slackSetupGuide'))
                            ->placeholder('xoxb-…')
                            ->password()
                            ->revealable()
                            ->regex('/^xoxb-[A-Za-z0-9-]+$/')
                            ->validationMessages(['regex' => __('A bot token starts with xoxb-. A user token (xoxp-) or an app-level token (xapp-) cannot post as the app.')])
                            ->maxLength(255)
                            ->required(fn (Get $get): bool => (bool) $get('slack_enabled')),
                        TextInput::make('slack_channel')
                            ->label(__('Channel'))
                            ->helperText(__('The channel\'s ID, under the channel\'s name → About, at the bottom, such as C0123456789; or a public channel\'s name, such as #security. Invite the app to it first: type /invite @ followed by its name in the channel.'))
                            ->placeholder('C0123456789')
                            ->regex('/^#?[A-Za-z0-9._-]{1,80}$/')
                            ->validationMessages(['regex' => __('A channel ID such as C0123456789, or a channel name such as #security, without spaces.')])
                            ->required(fn (Get $get): bool => (bool) $get('slack_enabled')),
                        Select::make('slack_language')
                            ->label(__('Language of the overview'))
                            ->options(Language::options())
                            ->placeholder(__('English')),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label(__('Save'))->submit('save')->keyBindings(['mod+s']),
                        Action::make('sendSecurityDigest')
                            ->label(__('Post the security overview now'))
                            ->color('gray')
                            ->visible(fn (): bool => SecurityDigest::enabled(CurrentTenant::get()))
                            ->action(fn () => $this->sendSecurityDigest()),
                    ])->key('form-actions'),
                ]),
        ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $tenant = CurrentTenant::get();

        ReviewSettings::saveDefaults($tenant, $state);

        $tenant->update([
            'review_command' => $state['review_command'],
            'review_command_accounts' => array_values(array_filter(array_map(trim(...), $state['review_command_accounts'] ?? []))) ?: null,
            'review_forks' => (bool) ($state['review_forks'] ?? false),
            'slack_enabled' => (bool) ($state['slack_enabled'] ?? false),
            'slack_bot_token' => filled($state['slack_bot_token'] ?? null) ? trim($state['slack_bot_token']) : null,
            'slack_channel' => filled($state['slack_channel'] ?? null) ? trim($state['slack_channel']) : null,
            'slack_language' => $state['slack_language'] ?? null,
        ]);

        Notification::make()->title(__('Saved'))->success()->send();
    }

    /**
     * Posts the overview as it stands, also with nothing new in it: to see that the
     * app and the channel work, and what tomorrow's will look like. The next one tells what
     * changed since this one.
     */
    public function sendSecurityDigest(): void
    {
        try {
            app(SecurityDigest::class)->send(CurrentTenant::get(), always: true);
        } catch (ConnectionFailed $exception) {
            Notification::make()->title(__('Slack did not take the overview'))->body($exception->getMessage())->danger()->persistent()->send();

            return;
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title(__('Slack did not take the overview'))->body(__('Slack did not answer. Try again in a moment.'))->danger()->send();

            return;
        }

        Notification::make()->title(__('The overview was posted'))->success()->send();
    }
}
