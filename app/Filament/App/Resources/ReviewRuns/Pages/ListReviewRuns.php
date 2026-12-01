<?php

namespace App\Filament\App\Resources\ReviewRuns\Pages;

use App\Exceptions\ReviewTrialRefused;
use App\Filament\App\Resources\ReviewRuns\ReviewRunResource;
use App\Filament\Concerns\HasMyRepositoriesTab;
use App\Filament\Concerns\HasWideContent;
use App\Filament\Concerns\RefreshesOnBroadcast;
use App\Filament\CurrentTenant;
use App\Models\OpenPullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Runners\Runners;
use App\Runners\Security\SecurityReview;
use App\Services\RepositoryAccess;
use App\Services\ReviewRequest;
use App\Services\ReviewTrial;
use App\Services\TenantOverview;
use App\SourceControl\PullRequestLink;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class ListReviewRuns extends ListRecords
{
    use HasMyRepositoriesTab, HasWideContent;
    use RefreshesOnBroadcast;

    protected static string $resource = ReviewRunResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('Reviews');
    }

    public function getSubheading(): string|Htmlable|null
    {
        $runs = CurrentTenant::get()->reviewRuns()->whereIn('status', TenantOverview::REVIEWS);
        $recent = (clone $runs)->where('started_at', '>=', now()->subDays(30))->count();
        $running = (clone $runs)->where('status', ReviewRun::STATUS_RUNNING)->count();
        $queued = CurrentTenant::get()->reviewRuns()->where('status', ReviewRun::STATUS_QUEUED)->count();

        return collect([
            $recent === 1 ? __(':count review in the last 30 days', ['count' => $recent]) : __(':count reviews in the last 30 days', ['count' => $recent]),
            __(':count running now', ['count' => $running]),
            $queued === 0 ? null : __(':count queued', ['count' => $queued]),
        ])->filter()->implode(' · ');
    }

    /**
     * The views of the list someone opens it for: what is waiting for them, what
     * is busy, and what went wrong.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $count = fn (callable $scope): int => $scope(CurrentTenant::get()->reviewRuns()->getQuery())->count();

        $views = [
            'all' => [__('All'), fn (Builder $query): Builder => $query->whereIn('status', [...TenantOverview::REVIEWS, ReviewRun::STATUS_QUEUED])],
            self::MY_REPOSITORIES => [__('My repositories'), fn (Builder $query): Builder => $this->inMyRepositories()($query)->whereIn('status', [...TenantOverview::REVIEWS, ReviewRun::STATUS_QUEUED])],
            'action' => [__('Needs action'), fn (Builder $query): Builder => $query->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->whereIn('status', [ReviewRun::STATUS_FAILED, ReviewRun::STATUS_TIMEOUT])->whereNull('dismissed_at'))
                ->orWhere(fn (Builder $query) => $query->where('status', ReviewRun::STATUS_FINISHED)->where('result', 'FAILED')))],
            'running' => [__('Queued or running'), fn (Builder $query): Builder => $query->whereIn('status', [ReviewRun::STATUS_QUEUED, ReviewRun::STATUS_RUNNING])],
            // What someone set aside is still under All.
            'failed' => [__('Did not finish'), fn (Builder $query): Builder => $query->whereIn('status', [ReviewRun::STATUS_FAILED, ReviewRun::STATUS_TIMEOUT])->whereNull('dismissed_at')],
            'other' => [__('Skipped or waiting'), fn (Builder $query): Builder => $query->whereNotIn('status', [...TenantOverview::REVIEWS, ReviewRun::STATUS_QUEUED])->where('custom', false)],
            // Kept off the pull request, so they are nowhere else.
            'trials' => [__('Trials'), fn (Builder $query): Builder => $query->where('custom', true)->where('kind', '!=', SecurityReview::KIND)],
            'security' => [__('Security'), fn (Builder $query): Builder => $query->where('kind', SecurityReview::KIND)],
        ];

        return array_map(fn (array $view): Tab => Tab::make($view[0])
            ->badge($count($view[1]))
            ->modifyQueryUsing($view[1]), $views);
    }

    /**
     * Fills in the repository and branch from what was pasted, and says what it found.
     */
    protected static function detect(Get $get, Set $set): void
    {
        $input = trim((string) $get('detect'));
        $found = $input === '' ? null : self::pullRequestFrom($input, $get('repository_id'));

        if ($found === null) {
            // What an earlier detection filled in is not this one's, nor the empty
            // field's: cleared, unless someone changed it by hand since.
            if (filled($get('detected_branch')) && $get('branch') === $get('detected_branch')) {
                $set('branch', null);
                $set('repository_id', null);
            }

            $set('detected_branch', null);
            $set('detected', match (true) {
                $input === '' => null,
                preg_match('/^#?\\d+$/', $input) === 1 && blank($get('repository_id')) => __('Pick the repository below first, then detect again.'),
                default => __('Nothing found for ":input": no open pull request of this team\'s repositories, or its repository is on more than one connection. Pick the repository below and detect again, or fill in the branch.', ['input' => $input]),
            });

            return;
        }

        $set('repository_id', $found['repository_id']);
        $set('branch', $found['branch']);
        $set('detected_branch', $found['branch']);
        $set('detected', __('Found: :branch.', ['branch' => $found['branch']]));
    }

    /**
     * The repository and branch of the pull request what was typed names: its link,
     * its number in the chosen repository, or a ticket key such as VZ-959 that one
     * open pull request's title or branch carries. Null for anything else, which is
     * then a branch.
     *
     * @return array{repository_id: int, branch: string}|null
     */
    protected static function pullRequestFrom(string $input, mixed $repositoryId): ?array
    {
        $input = trim($input);
        $repositories = CurrentTenant::get()->repositories()->with('integration');

        if (($link = PullRequestLink::parse($input)) !== null) {
            $matches = (clone $repositories)
                ->whereRaw('lower(workspace) = ?', [mb_strtolower($link->workspace)])
                ->whereRaw('lower(slug) = ?', [mb_strtolower($link->slug)])
                ->get()
                ->filter(fn (Repository $repository): bool => in_array($repository->integration->driver, RepositoryAccess::drivers($link->host === PullRequestLink::GITHUB ? 'github.com' : 'bitbucket.org') ?? [], true));

            // On two connections, such as a token and the GitHub App: the one chosen,
            // or none until one is.
            $repository = $matches->firstWhere('id', (int) $repositoryId) ?? ($matches->count() === 1 ? $matches->first() : null);

            return $repository === null ? null : self::branchOf($repository, $link->id);
        }

        if (preg_match('/^#?(\d+)$/', $input, $number) === 1) {
            $repository = filled($repositoryId) ? (clone $repositories)->whereKey($repositoryId)->first() : null;

            return $repository === null ? null : self::branchOf($repository, (int) $number[1]);
        }

        if (preg_match('/^[A-Za-z][A-Za-z0-9]+-\d+$/', $input) === 1) {
            $key = mb_strtolower($input);
            // The key whole: VZ-959 is not VZ-9590, nor XVZ-959.
            $whole = '/(?<![a-z0-9])'.preg_quote($key, '/').'(?!\\d)/i';
            $found = OpenPullRequest::query()
                ->whereIn('repository_id', (clone $repositories)->when(filled($repositoryId), fn ($query) => $query->whereKey($repositoryId))->select('id'))
                ->where(fn ($query) => $query->whereRaw('lower(title) like ?', ["%{$key}%"])->orWhereRaw('lower(branch) like ?', ["%{$key}%"]))
                ->whereNotNull('branch')
                ->get()
                ->filter(fn (OpenPullRequest $record): bool => preg_match($whole, (string) $record->title) === 1 || preg_match($whole, (string) $record->branch) === 1);

            // Two that carry it are not one to pick.
            return $found->count() === 1 ? ['repository_id' => (int) $found->first()->repository_id, 'branch' => (string) $found->first()->branch] : null;
        }

        return null;
    }

    /**
     * @return array{repository_id: int, branch: string}|null
     */
    protected static function branchOf(Repository $repository, int $pullRequestId): ?array
    {
        $branch = rescue(fn () => $repository->sourceControl()->getPullRequest((string) $pullRequestId)['source']['branch']['name'] ?? null, null, false);

        return is_string($branch) && $branch !== '' ? ['repository_id' => (int) $repository->getKey(), 'branch' => $branch] : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('review')
                ->label(__('Review a pull request'))
                ->icon(Heroicon::OutlinedPlay)
                ->modalDescription(__('Starts a review of the open pull request on a branch, as a /review comment on it would. The review is posted on the pull request, and costs what a review costs.'))
                ->schema([
                    TextInput::make('detect')
                        ->label(__('Find it'))
                        ->placeholder(__('Paste a link, a number or a ticket key'))
                        ->dehydrated(false)
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn (Get $get, Set $set) => self::detect($get, $set))
                        ->suffixAction(Action::make('detectNow')->label(__('Detect'))->icon(Heroicon::OutlinedMagnifyingGlass)->action(fn (Get $get, Set $set) => self::detect($get, $set)))
                        ->helperText(fn (Get $get): string => $get('detected') ?? __('Its link (https://bitbucket.org/acme/shop/pull-requests/39), its number in the repository below (39), or a ticket key its title or branch carries (VZ-959). It fills in the repository and the branch.')),
                    Hidden::make('detected')->dehydrated(false),
                    Hidden::make('detected_branch')->dehydrated(false),
                    Select::make('repository_id')
                        ->label(__('Repository'))
                        ->options(fn (): array => CurrentTenant::get()->repositories()->get()->mapWithKeys(fn (Repository $repository): array => [$repository->getKey() => $repository->fullName()])->all())
                        ->searchable()
                        ->required(),
                    TextInput::make('branch')
                        ->label(__('Branch'))
                        ->required()
                        ->maxLength(255)
                        ->rule('not_regex:~://~')
                        ->validationMessages(['not_regex' => __('A link goes in the field above, which finds its branch.')])
                        ->helperText(__('The branch the pull request comes from. For one from a fork on GitHub: pull/<number>/head.')),
                ])
                ->action(function (array $data, ReviewRequest $reviews): void {
                    $repository = CurrentTenant::get()->repositories()->whereKey($data['repository_id'])->firstOrFail();

                    try {
                        ReviewRunResource::started(
                            $reviews->start($repository, $data['branch'], strict: true),
                            __(':repository · :branch. It is in the list as queued until a worker begins it.', ['repository' => $repository->slug, 'branch' => $data['branch']]),
                        );
                    } catch (Throwable $exception) {
                        Notification::make()->title(__('The review could not be started'))->body($exception->getMessage())->danger()->send();
                    }
                }),
            Action::make('security')
                ->label(__('Security review'))
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color('gray')
                ->visible(fn (Runners $runners): bool => $runners->containerFor()->available())
                ->modalDescription(__('Reviews a whole branch for security problems, as it stands: no pull request, and nothing is posted. The report appears here, under Security. It reads far more than a pull request\'s review, so it takes longer and costs more.'))
                ->schema([
                    Select::make('repository_id')
                        ->label(__('Repository'))
                        ->options(fn (): array => CurrentTenant::get()->repositories()->get()->mapWithKeys(fn (Repository $repository): array => [$repository->getKey() => $repository->fullName()])->all())
                        ->searchable()
                        ->required(),
                    TextInput::make('branch')->label(__('Branch'))->required()->maxLength(255)->regex('/^[\\w.\\/-]+$/')->placeholder('main')->helperText(__('The branch to review, such as the default branch.')),
                ])
                ->action(function (array $data, Runners $runners): void {
                    $repository = CurrentTenant::get()->repositories()->whereKey($data['repository_id'])->firstOrFail();

                    // Where the repository's reviewers run, or the platform's for one that reviews from the diff.
                    $runners->containerFor($repository->runnerName())->startSecurityReview($repository, $data['branch']);

                    Notification::make()->title(__('The security review is started'))->body(__(':repository · :branch. It shows under Security once a worker has cloned the branch.', ['repository' => $repository->slug, 'branch' => $data['branch']]))->success()->send();
                }),
            Action::make('try')
                ->label(__('Try without posting'))
                ->icon(Heroicon::OutlinedBeaker)
                ->color('gray')
                ->modalDescription(__('Reviews a pull request without posting anything on it, to compare reviewers, models or instructions on the same work. It may be merged already, and its repository need not be set up here. The result appears under Trials.'))
                ->schema([
                    TextInput::make('url')
                        ->label(__('Pull request'))
                        ->url()
                        ->required()
                        ->maxLength(500)
                        ->placeholder('https://bitbucket.org/workspace/repository/pull-requests/12'),
                    TextInput::make('commit')
                        ->label(__('Commit'))
                        ->maxLength(40)
                        ->regex('/^[0-9a-fA-F]{7,40}$/')
                        ->placeholder(__('The head of the pull request'))
                        ->helperText(__('An earlier commit of the open pull request to review, by its hash. It is reviewed as though nobody had, and not from the diff alone.')),
                    ...ReviewRunResource::trialFields(),
                ])
                ->action(function (array $data, ReviewTrial $trials): void {
                    try {
                        $repository = $trials->start(CurrentTenant::get(), $data['url'], ReviewRunResource::trialOptions($data));

                        Notification::make()->title(__('The trial is started'))->body(__(':repository. It shows under Trials once the reviewer has begun.', ['repository' => $repository->fullName()]))->success()->send();
                    } catch (ReviewTrialRefused $exception) {
                        Notification::make()->title(__('This pull request cannot be tried'))->body($exception->getMessage())->danger()->persistent()->send();
                    }
                }),
        ];
    }
}
