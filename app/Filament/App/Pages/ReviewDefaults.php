<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Enums\ManualReviewAccess;
use App\Enums\ReviewCommandAccess;
use App\Filament\Components\ReviewSettingsForm;
use App\Filament\CurrentTenant;
use App\Filament\TenantRole;
use App\Jobs\CheckSecurityRules;
use App\Services\ReviewSettings;
use App\Services\SecurityRules;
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
            'reviews_on_push' => $tenant->reviews_on_push,
            'manual_review' => $tenant->manual_review->value,
            'security_rules' => SecurityRules::of($tenant),
            'security_update_agent' => $tenant->security_update_agent,
        ]);
    }

    /**
     * A page opened before the switch existed has no value for it, which the form
     * would show, and save, as off: on its next request, before anything renders
     * or saves, it gets the team's own.
     */
    public function hydrate(): void
    {
        if (! array_key_exists('reviews_on_push', $this->data ?? [])) {
            $this->data['reviews_on_push'] = CurrentTenant::get()->reviewsOnPush();
        }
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
                Section::make(__('Reviews on a push'))
                    ->description(__('For every repository of this team. Off, no push starts a review: someone starts each one, from Pull requests or by commenting /review where that is allowed below, and questions to the reviewer are still answered. Each repository\'s own Reviewed switch is kept, and counts again once this is on.'))
                    ->schema([
                        Toggle::make('reviews_on_push')
                            ->label(__('Start a review by itself on a push, on every repository whose reviews are on')),
                    ]),
                Section::make(__('Starting a review by comment'))
                    ->description(__('For every repository of this team. Commenting /review on a pull request starts a review of it. On a repository outside contributors can comment on, that is anyone spending this team\'s budget. On a repository that reviews only the trusted accounts\' pull requests, only they can. A review still starts from this panel whatever this says, and on a push where reviews start by themselves.'))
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
                Section::make(__('Reviews by hand'))
                    ->description(__('For every repository of this team. Someone can review a pull request by hand, with their own coding agent and login and without a sandbox, and have the result posted as the pull request\'s review, which can approve it. It is started from the MCP server for agents.'))
                    ->schema([
                        Select::make('manual_review')
                            ->label(__('Who may review by hand'))
                            ->options(ManualReviewAccess::options())
                            ->helperText(__('Who works on a repository is counted as under My work: who opened one of its pull requests or was asked to review one.'))
                            ->required(),
                    ]),
                Section::make(__('Security updates'))
                    ->description(__('For every repository of this team that does not set its own, under its Edit. Where the security updates of its Composer packages are on, and no version without the advisory fits composer.json.'))
                    ->schema([
                        Toggle::make('security_update_agent')
                            ->label(__('When Composer finds no update, ask Claude'))
                            ->helperText(__('Claude raises the constraints that hold the update back and changes the code where the new versions need it, with this team\'s Anthropic connection and at most $:budget a time. Its update is opened as a draft pull request to check, and it is asked once for the same advisories.', ['budget' => config('review.security_updates.agent_budget')])),
                    ]),
                Section::make(__('Security rules'))
                    ->description(__('For every repository of this team: what its composer.json has to set of Composer\'s settings. Every night composer.json on each main branch is checked, and a repository\'s page lists what it does not set, with a button that opens a pull request setting it. Nothing is changed by itself.'))
                    ->schema([
                        TextInput::make('security_rules.cooldown_days')
                            ->label(__('Cooldown in days'))
                            ->helperText(__('Composer installs a new version only once it is out this long (config.policy.cooldown, Composer 2.11 or later), so a hijacked release that is pulled again within that time never gets in. Empty for no rule.'))
                            ->integer()
                            ->minValue(1)
                            ->maxValue(90),
                        Toggle::make('security_rules.malware')
                            ->label(__('Malware blocking stays on'))
                            ->helperText(__('Composer keeps versions flagged as malware out by default; a repository may not turn that off.')),
                        Toggle::make('security_rules.advisories')
                            ->label(__('Advisory blocking stays on'))
                            ->helperText(__('Composer keeps versions with a security advisory out of an update by default; a repository may not turn that off.')),
                        Toggle::make('security_rules.platform_php')
                            ->label(__('The PHP version is set'))
                            ->helperText(__('composer.json names the PHP version Composer resolves for (config.platform.php), so an update picks the same packages whichever PHP runs it, also here for the security updates and the review. The pull request sets the lowest version that composer.json and every package in composer.lock accept.')),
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
                    Actions::make([Action::make('save')->label(__('Save'))->submit('save')->keyBindings(['mod+s'])])->key('form-actions'),
                ]),
        ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $tenant = CurrentTenant::get();

        ReviewSettings::saveDefaults($tenant, $state);

        $before = SecurityRules::of($tenant);
        $rules = [
            'cooldown_days' => filled($state['security_rules']['cooldown_days'] ?? null) ? (int) $state['security_rules']['cooldown_days'] : null,
            'malware' => (bool) ($state['security_rules']['malware'] ?? false),
            'advisories' => (bool) ($state['security_rules']['advisories'] ?? false),
            'platform_php' => (bool) ($state['security_rules']['platform_php'] ?? false),
        ];

        $tenant->update([
            'security_rules' => $rules['cooldown_days'] === null && ! $rules['malware'] && ! $rules['advisories'] && ! $rules['platform_php'] ? null : $rules,
            'review_command' => $state['review_command'],
            'review_command_accounts' => array_values(array_filter(array_map(trim(...), $state['review_command_accounts'] ?? []))) ?: null,
            'review_forks' => (bool) ($state['review_forks'] ?? false),
            'reviews_on_push' => (bool) ($state['reviews_on_push'] ?? false),
            'security_update_agent' => (bool) ($state['security_update_agent'] ?? false),
            'manual_review' => $state['manual_review'],
        ]);

        // Changed rules are checked now on every repository, not with tonight's audit.
        if (SecurityRules::of($tenant) !== $before) {
            $tenant->repositories()->pluck('id')->each(fn (int $id) => CheckSecurityRules::dispatch($id));
        }

        Notification::make()->title(__('Saved'))->success()->send();
    }
}
