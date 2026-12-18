<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Repositories\Pages;

use App\Exceptions\ActionRefused;
use App\Filament\App\Pages\Overview;
use App\Filament\App\Resources\OpenFindings\OpenFindingResource;
use App\Filament\App\Resources\Repositories\RepositoryResource;
use App\Filament\App\Resources\ReviewRules\ReviewRuleResource;
use App\Filament\App\Resources\ReviewRuns\ReviewRunResource;
use App\Filament\Concerns\RefreshesOnBroadcast;
use App\Filament\TenantRole;
use App\Models\Repository;
use App\Models\RepositoryVulnerability;
use App\Runners\Security\SecurityUpdate;
use App\Services\DependencyAudit;
use App\Services\RepositoryOverview;
use App\Services\RepositorySetup;
use App\Services\SecurityRules;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;
use Throwable;

/**
 * One repository at a glance: how its reviews went over a period, its open pull
 * requests and the findings left open on merged ones, and the rules its review
 * reads.
 *
 * @property Repository $record
 */
class ViewRepository extends ViewRecord
{
    use RefreshesOnBroadcast;

    protected static string $resource = RepositoryResource::class;

    protected string $view = 'filament.app.repository';

    #[Url]
    public int $days = 30;

    /** The severity the advisories on the page are narrowed to; all of them when none. */
    #[Url]
    public ?string $severity = null;

    /** The severities an advisory is listed under, the worst first; one that names none is unknown. */
    public const SEVERITIES = ['critical', 'high', 'medium', 'low', 'unknown'];

    public function getTitle(): string|Htmlable
    {
        return $this->record->fullName();
    }

    public function getSubheading(): string|Htmlable|null
    {
        return implode(' · ', array_filter([
            $this->record->name,
            $this->record->runner()->label(),
            collect($this->record->review_stack ?? [])->map(fn (string $stack): string => ucfirst($stack))->implode(', ') ?: null,
            $this->record->reviewsByThemselves() ? null : __('Not reviewed by itself'),
            __('last :days days', ['days' => $this->period()]),
        ]));
    }

    protected function getHeaderActions(): array
    {
        $periods = array_map(fn (int $days): Action => Action::make("period{$days}")
            ->label("{$days}d")
            ->color($this->period() === $days ? 'primary' : 'gray')
            ->outlined($this->period() !== $days)
            ->action(fn () => $this->days = $days), Overview::PERIODS);

        return [
            ...$periods,
            Action::make('addRule')
                ->label(__('Add a rule'))
                ->icon(Heroicon::OutlinedScale)
                ->color('gray')
                ->visible(fn (): bool => TenantRole::isAdmin())
                ->fillForm(fn (): array => ['kind' => 'check', 'repository_id' => $this->record->getKey(), 'enabled' => true])
                ->schema(ReviewRuleResource::fields())
                ->action(function (array $data): void {
                    $this->record->tenant->reviewRules()->create($data);

                    Notification::make()->title(__('The rule is saved'))->body(__('The next review reads it.'))->success()->send();
                }),
            RepositoryResource::hostAction(),
            ActionGroup::make([
                RepositoryResource::fetchPullRequestsAction(),
                RepositoryResource::readinessAction()->label(__('Can it be reviewed?')),
                RepositoryResource::auditAction(),
                RepositoryResource::reviewSettingsAction(),
                EditAction::make()
                    ->using(fn (Repository $record, array $data, RepositorySetup $setup): Repository => $setup->update($record, $data)),
            ]),
        ];
    }

    /**
     * The button on the advisories that asks for the pull request with the updates.
     */
    public function securityUpdateAction(): Action
    {
        return RepositoryResource::securityUpdateAction()->record($this->record);
    }

    /**
     * The button on the security rules that opens a pull request setting them.
     */
    public function securityRulesAction(): Action
    {
        return Action::make('securityRules')
            ->label(__('Create pull request'))
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('gray')
            ->size('sm')
            ->visible(fn (): bool => TenantRole::isAdmin() && $this->record->security_rule_violations !== null && SecurityRules::current($this->record))
            ->requiresConfirmation()
            ->modalHeading(__('Create a pull request that sets the security rules?'))
            ->modalDescription(__('composer.json on the main branch is changed to set what this team\'s security rules ask for, under config.policy and config.platform.php, and nothing else; composer.lock gets the new content-hash where it can. The pull request is reviewed as any other.'))
            ->modalSubmitActionLabel(__('Create pull request'))
            ->action(function (SecurityRules $rules): void {
                try {
                    $opened = $rules->openPullRequest($this->record);
                } catch (Throwable $exception) {
                    if (! $exception instanceof ActionRefused) {
                        report($exception);
                    }

                    Notification::make()->title(__('No pull request was opened'))->body($exception->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title(__('Pull request #:number is open', ['number' => $opened['id']]))->success()->send();
            });
    }

    /**
     * The button that checks composer.json against the rules now.
     */
    public function checkSecurityRulesAction(): Action
    {
        return Action::make('checkSecurityRules')
            ->label(__('Check now'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->size('sm')
            ->visible(fn (): bool => TenantRole::isAdmin())
            ->action(function (SecurityRules $rules): void {
                $found = rescue(fn (): ?array => $rules->check($this->record), null);

                $found === null
                    ? Notification::make()->title(__('composer.json could not be read'))->body(__('The host would not show composer.json on the main branch.'))->danger()->send()
                    : Notification::make()->title($found === [] ? __('Every security rule is met') : __('Not every security rule is met'))->success()->send();
            });
    }

    /**
     * What composer.json does not set of the team's security rules, once checked.
     *
     * @return array{current: bool, violations: list<string>, url: string|null}|null
     */
    protected function securityRules(): ?array
    {
        $repository = $this->record;

        if (! SecurityRules::any($repository->tenant)) {
            return null;
        }

        $pullRequest = $repository->security_rules_pull_request;

        return [
            // Found for other rules than the team has now: checked again soon.
            'current' => SecurityRules::current($repository),
            'violations' => array_map(fn (array $violation): string => SecurityRules::describe($violation, $repository->tenant), $repository->security_rule_violations ?? []),
            'url' => $pullRequest === null ? null : rescue(fn (): string => $repository->sourceControl()->pullRequestUrl($pullRequest), null, false),
        ];
    }

    /**
     * A period typed into the address counts only when it is one of the three.
     */
    protected function period(): int
    {
        return in_array($this->days, Overview::PERIODS, true) ? $this->days : 30;
    }

    /**
     * What the audit of the Composer packages found, for a connection that has it
     * done, once the lock file was audited or something came of the updates: the
     * advisories by where they are, the worst first, narrowed to the severity
     * that was picked, with how many there are of each.
     *
     * @return array<string, mixed>|null
     */
    protected function dependencies(): ?array
    {
        $repository = $this->record;

        if (DependencyAudit::mode($repository) === null || ($repository->audited_at === null && $repository->security_update_status === null)) {
            return null;
        }

        $rank = array_flip(self::SEVERITIES);
        $severity = fn (RepositoryVulnerability $found): string => isset($rank[$found->severity]) ? (string) $found->severity : 'unknown';

        // Production's only where the page tells them apart from the main branch's.
        $found = $repository->vulnerabilities()->get()
            ->filter(fn (RepositoryVulnerability $found): bool => $found->target === RepositoryVulnerability::MAIN || $repository->listsProduction())
            ->sortBy(fn (RepositoryVulnerability $found): array => [$rank[$severity($found)], $found->package, $found->advisory_id])
            ->values();

        $picked = in_array($this->severity, self::SEVERITIES, true) ? $this->severity : null;

        return [
            'update' => SecurityUpdate::describe($repository),
            'counts' => array_filter(array_map(fn (string $name): int => $found->filter(fn (RepositoryVulnerability $one): bool => $severity($one) === $name)->count(), array_combine(self::SEVERITIES, self::SEVERITIES))),
            'total' => $found->count(),
            'picked' => $picked,
            'severity' => $severity,
            // What the main branch has, of every severity: whether an advisory on
            // production is resolved there must not hang on what is shown.
            'onMain' => $found->where('target', RepositoryVulnerability::MAIN)->pluck('advisory_id')->all(),
            'vulnerabilities' => $found
                ->filter(fn (RepositoryVulnerability $one): bool => $picked === null || $severity($one) === $picked)
                ->groupBy('target'),
            'commitUrl' => $repository->production_commit === null ? null : rescue(fn (): string => $repository->sourceControl()->commitUrl($repository->production_commit), null, false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $id = $this->record->getKey();

        return [
            'repository' => $this->record,
            'overview' => app(RepositoryOverview::class)->forRepository($this->record, $this->period()),
            'isAdmin' => TenantRole::isAdmin(),
            'dependencies' => $this->dependencies(),
            'securityRules' => $this->securityRules(),
            'targets' => [
                'reviews' => ReviewRunResource::getUrl('index', ['filters' => ['repository_id' => ['value' => $id]]]),
                'pullRequests' => RepositoryResource::pullRequestsUrl($this->record),
                'openFindings' => OpenFindingResource::getUrl('index', ['filters' => ['repository' => ['value' => $id]]]),
                'rules' => ReviewRuleResource::getUrl('index', ['filters' => ['repository_id' => ['value' => $id]]]),
            ],
        ];
    }
}
