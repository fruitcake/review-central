@php
    use App\Enums\ReviewRuleKind;
    use App\Filament\App\Resources\ReviewRuns\ReviewRunResource;
    use App\Filament\RunPresenter;
    use App\Models\OpenFinding;
    use App\Services\Currency;
    use Illuminate\Support\Carbon;

    $severityLabel = fn (string $severity): string => match (strtolower($severity)) {
        'critical' => __('Critical'),
        'high' => __('High'),
        'medium' => __('Medium'),
        'low' => __('Low'),
        'unknown' => __('Unknown'),
        default => ucfirst(strtolower($severity)),
    };
@endphp

<x-filament-panels::page>
    <div class="rc-stack">
        <section class="rc-figures" aria-label="{{ __('Key figures') }}">
            @foreach ($overview['figures'] as $figure)
                <div class="rc-card rc-figure">
                    <span class="rc-muted">{{ $figure['label'] }}</span>
                    <span class="rc-figure-value">{{ $figure['value'] }}</span>
                    <span class="rc-figure-note rc-tone-{{ $figure['tone'] }}">{{ $figure['note'] }}</span>
                </div>
            @endforeach
        </section>

        <div class="rc-row">
            <section class="rc-card rc-pad rc-grow-2" aria-labelledby="rc-per-day">
                <div class="rc-card-head">
                    <div>
                        <h2 id="rc-per-day">{{ __('Reviews per day') }}</h2>
                        <span class="rc-muted">{{ __('Finished reviews, by how they ended') }}</span>
                    </div>
                    <div class="rc-legend">
                        <span><i class="rc-fill-primary"></i>{{ __('Approved') }}</span>
                        <span><i class="rc-fill-danger"></i>{{ __('Changes requested') }}</span>
                    </div>
                </div>
                <div class="rc-chart" role="img" aria-label="{{ __('Finished reviews per day over the period') }}">
                    @foreach ($overview['days']['bars'] as $bar)
                        <div class="rc-chart-day" title="{{ __(':date: :approved approved, :changes changes requested', ['date' => $bar['date'], 'approved' => $bar['approved'], 'changes' => $bar['changes']]) }}">
                            <div class="rc-fill-danger" style="height: {{ $bar['changes'] / $overview['days']['max'] * 100 }}%"></div>
                            <div class="rc-fill-primary" style="height: {{ $bar['approved'] / $overview['days']['max'] * 100 }}%"></div>
                        </div>
                    @endforeach
                </div>
                <div class="rc-chart-axis">
                    <span>{{ Carbon::parse($overview['days']['bars'][0]['date'])->translatedFormat('j M') }}</span>
                    <span>{{ Carbon::parse($overview['days']['bars'][intdiv(count($overview['days']['bars']), 2)]['date'])->translatedFormat('j M') }}</span>
                    <span>{{ Carbon::parse(last($overview['days']['bars'])['date'])->translatedFormat('j M') }}</span>
                </div>
            </section>

            <section class="rc-card rc-pad rc-grow-1" aria-labelledby="rc-categories">
                <div>
                    <h2 id="rc-categories">{{ __('Findings by category') }}</h2>
                    <span class="rc-muted">{{ __('How often the team accepts what the reviewer finds here') }}</span>
                </div>
                @foreach ($overview['categories'] as $category)
                    <div class="rc-category">
                        <div class="rc-category-head">
                            <strong>{{ $category['name'] }}</strong>
                            <span>
                                {{ $category['findings'] === 1 ? __(':count finding', ['count' => $category['findings']]) : __(':count findings', ['count' => $category['findings']]) }}
                                @if ($category['rated'] > 0)
                                    · <strong class="rc-tone-primary">{{ __(':percent% accepted', ['percent' => round($category['accepted'] / $category['rated'] * 100)]) }}</strong>
                                @endif
                            </span>
                        </div>
                        <div class="rc-bar rc-bar-tall">
                            @if ($category['rated'] > 0)
                                <div class="rc-fill-primary" style="width: {{ $category['accepted'] / $category['rated'] * 100 }}%"></div>
                                <div class="rc-fill-grey" style="width: {{ ($category['rated'] - $category['accepted']) / $category['rated'] * 100 }}%"></div>
                            @endif
                        </div>
                    </div>
                @endforeach
                <div class="rc-legend">
                    <span><i class="rc-fill-primary"></i>{{ __('Accepted') }}</span>
                    <span><i class="rc-fill-grey"></i>{{ __('Dismissed') }}</span>
                    <span class="rc-muted">{{ __('of the findings people rated') }}</span>
                </div>
                @include('filament.app.partials.finding-outcomes', ['outcomes' => $overview['outcomes']])
            </section>
        </div>

        <div class="rc-row">
            <section class="rc-card rc-grow-2" aria-labelledby="rc-pull-requests">
                <div class="rc-card-bar">
                    <h2 id="rc-pull-requests">{{ __('Open pull requests') }}</h2>
                    <a href="{{ $targets['pullRequests'] }}">{{ __('All pull requests') }} →</a>
                </div>
                <div class="rc-scroll">
                    <table class="rc-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Pull request') }}</th>
                                <th scope="col">{{ __('Author') }}</th>
                                <th scope="col">{{ __('Last review') }}</th>
                                <th scope="col" class="rc-num">{{ __('Still open') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($overview['pullRequests'] as $row)
                                @php($pullRequest = $row['pullRequest'])
                                @php($run = $row['run'])
                                <tr>
                                    <td>
                                        <strong>#{{ $pullRequest->pull_request_id }}</strong>
                                        <span>{{ $pullRequest->title }}</span>
                                        @if ($pullRequest->draft) <span class="rc-tag">{{ __('Draft') }}</span> @endif
                                        @if ($pullRequest->awaiting_approval) <span class="rc-tag">{{ __('Waiting to be started') }}</span> @endif
                                    </td>
                                    <td>{{ $pullRequest->author ?? '—' }}</td>
                                    <td>
                                        @if ($run !== null)
                                            @php($outcome = RunPresenter::outcome($run))
                                            <a href="{{ ReviewRunResource::getUrl('view', ['record' => $run]) }}"><span class="rc-chip rc-chip-{{ $outcome['tone'] }}">{{ $outcome['label'] }}</span></a>
                                        @else
                                            <span class="rc-muted">{{ __('Not reviewed yet') }}</span>
                                        @endif
                                    </td>
                                    <td class="rc-num rc-muted">{{ $pullRequest->opened_at?->diffForHumans(short: true) ?? '—' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="rc-muted">{{ __('No open pull requests.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="rc-card rc-grow-1" aria-labelledby="rc-activity">
                <div class="rc-card-bar">
                    <h2 id="rc-activity">{{ __('Latest reviews') }}</h2>
                    <a href="{{ $targets['reviews'] }}">{{ __('All') }} →</a>
                </div>
                <div class="rc-activity">
                    @forelse ($overview['activity'] as $run)
                        @php($outcome = RunPresenter::outcome($run))
                        <a href="{{ ReviewRunResource::getUrl('view', ['record' => $run]) }}">
                            <span class="rc-dot rc-dot-{{ $outcome['tone'] }}"></span>
                            <span>
                                <strong>@if ($run->pull_request_id)#{{ $run->pull_request_id }} · @endif{{ $outcome['label'] }}</strong>
                                <span class="rc-muted">
                                    {{ collect([RunPresenter::reviewer($run), RunPresenter::duration($run->duration_seconds), $run->cost === null ? null : Currency::show($run->cost), $run->started_at->diffForHumans()])->filter()->implode(' · ') }}
                                </span>
                            </span>
                        </a>
                    @empty
                        <span class="rc-muted rc-pad">{{ __('No reviews yet.') }}</span>
                    @endforelse
                </div>
            </section>
        </div>

        @if ($dependencies !== null)
            <div class="rc-row">
                <section class="rc-card rc-grow-1" aria-labelledby="rc-dependencies">
                    <div class="rc-card-bar">
                        <h2 id="rc-dependencies">{{ __('Composer packages with a security advisory') }}</h2>
                        <span class="rc-meta">
                            @if ($repository->audited_at !== null)
                                <span class="rc-muted">{{ __('Checked :when', ['when' => $repository->audited_at->diffForHumans()]) }}</span>
                            @endif
                            {{-- The pull request where one is open, else the button that asks for it. --}}
                            @if (($dependencies['update']['status'] ?? null) === 'open' && $dependencies['update']['url'] !== null)
                                <a href="{{ $dependencies['update']['url'] }}" target="_blank" rel="noopener">{{ __('Open pull request #:number', ['number' => $dependencies['update']['pull_request']]) }} →</a>
                            @else
                                {{ $this->securityUpdateAction }}
                            @endif
                        </span>
                    </div>
                    {{-- The log stays after the status is cleared, for why the last update ended as it did. --}}
                    @php($updateLog = app(\App\Runners\Container\RunLog::class)->securityUpdateTail((int) $repository->getKey()))
                    @if ($dependencies['update'] !== null || $updateLog !== null)
                        <div class="rc-pad rc-update">
                            @if ($dependencies['update'] !== null)
                            <strong class="rc-tone-{{ $dependencies['update']['tone'] }}">
                                {{ $dependencies['update']['label'] }}
                                @if ($dependencies['update']['url'] !== null)
                                    · <a href="{{ $dependencies['update']['url'] }}" target="_blank" rel="noopener">#{{ $dependencies['update']['pull_request'] }} →</a>
                                @endif
                            </strong>
                            @if (filled($dependencies['update']['note']))
                                <span class="rc-muted rc-update-note">{{ $dependencies['update']['note'] }}</span>
                            @endif
                            @endif
                            {{-- What the last update did: open and followed while it runs, as a review's log. --}}
                            @php($updating = ($dependencies['update']['status'] ?? null) === \App\Runners\Security\SecurityUpdate::QUEUED)
                            @if ($updating)
                                {{-- Added when an update is queued on the open page, which opens the log once; it stays as the viewer leaves it after. --}}
                                <div wire:poll.5s hidden x-data x-init="$dispatch('rc-update-queued')"></div>
                            @endif
                            @if ($updateLog !== null)
                                <details class="rc-question-log" wire:ignore.self @if ($updating) open @endif
                                    x-data="{ follow: true }"
                                    x-on:rc-update-queued.window="$el.open = true"
                                    x-on:toggle="if ($el.open) { follow = true; requestAnimationFrame(() => { $refs.log.scrollTop = $refs.log.scrollHeight }) }"
                                >
                                    <summary class="rc-muted">{{ __('Log') }}{{ $updating ? ' · '.__('follows the update as it runs') : '' }}{{ $updateLog['truncated'] ? ' · '.__('the end of it') : '' }}</summary>
                                    <pre class="rc-log" tabindex="0" aria-label="{{ __('Log of the last security update') }}" x-ref="log"
                                        x-init="$el.scrollTop = $el.scrollHeight; new MutationObserver(() => { if (follow) $el.scrollTop = $el.scrollHeight }).observe($el, { childList: true, characterData: true, subtree: true })"
                                        x-on:scroll="follow = $el.scrollTop + $el.clientHeight >= $el.scrollHeight - 24"
                                    >{{ $updateLog['text'] === '' ? __('Nothing printed yet.') : $updateLog['text'] }}</pre>
                                </details>
                            @endif
                        </div>
                    @endif
                    @php($chips = ['critical' => 'high', 'high' => 'high', 'medium' => 'medium', 'low' => 'low', 'unknown' => 'none'])
                    @if ($dependencies['total'] > 0)
                        <div class="rc-filters" role="group" aria-label="{{ __('Show the advisories of one severity') }}">
                            <button type="button" class="rc-chip rc-chip-none" wire:click="$set('severity', null)" aria-pressed="{{ $dependencies['picked'] === null ? 'true' : 'false' }}">{{ __('All') }} {{ $dependencies['total'] }}</button>
                            @foreach ($dependencies['counts'] as $name => $count)
                                <button type="button" class="rc-chip rc-chip-{{ $chips[$name] }}" wire:click="$set('severity', '{{ $name }}')" aria-pressed="{{ $dependencies['picked'] === $name ? 'true' : 'false' }}">{{ $severityLabel($name) }} {{ $count }}</button>
                            @endforeach
                        </div>
                    @endif
                    {{-- One statement each: a block here would be read together with the short forms above it. --}}
                    @php($onMain = $dependencies['vulnerabilities']->get('main', collect()))
                    @php($onProduction = $dependencies['vulnerabilities']->get('production', collect()))
                    @php($deployed = collect([$repository->production_commit ? substr($repository->production_commit, 0, 7) : null, $repository->production_deployed_at ? __('deployed :when', ['when' => $repository->production_deployed_at->diffForHumans()]) : null])->filter()->implode(' · '))
                    @foreach ($repository->listsProduction() ? ['main' => $onMain, 'production' => $onProduction] : ['main' => $onMain] as $target => $vulnerabilities)
                        @if ($repository->listsProduction())
                            <div class="rc-pad rc-update">
                                <strong>{{ $target === 'main' ? __('On the main branch') : __('On production') }}</strong>
                                @if ($target === 'production')
                                    <span class="rc-muted">
                                        {{ $repository->production_differs === null ? __('The lock file production runs could not be read this time. What follows is what was last found for this commit.') : __('Production runs another lock file than the main branch.') }}
                                        @if ($dependencies['commitUrl'] !== null)<a href="{{ $dependencies['commitUrl'] }}" target="_blank" rel="noopener">{{ $deployed }}</a>@else{{ $deployed }}@endif
                                    </span>
                                @endif
                            </div>
                        @endif
                        <div class="rc-activity">
                            @forelse ($vulnerabilities as $vulnerability)
                                @php($severity = $dependencies['severity']($vulnerability))
                                <a href="{{ $vulnerability->link ?? 'https://packagist.org/packages/'.$vulnerability->package.'/advisories' }}" target="_blank" rel="noopener">
                                    <span class="rc-chip rc-chip-{{ $chips[$severity] }}">{{ $severityLabel($severity) }}</span>
                                    <span>
                                        <strong>{{ $vulnerability->title }}</strong>
                                        <span class="rc-muted rc-mono">{{ $vulnerability->package }} {{ $vulnerability->version }}</span>
                                        <span class="rc-muted">{{ collect([
                                            $vulnerability->cve,
                                            $vulnerability->is_dev ? __('only for development') : null,
                                            $target === 'production' && ! in_array($vulnerability->advisory_id, $dependencies['onMain'], true) ? __('resolved on the main branch, not deployed yet') : null,
                                        ])->filter()->implode(' · ') }}</span>
                                    </span>
                                </a>
                            @empty
                                <span class="rc-muted rc-pad">{{ match (true) {
                                    $dependencies['picked'] !== null => __('None of this severity.'),
                                    $target === 'main' => __('No package on the main branch has a security advisory.'),
                                    $repository->production_differs === null => __('Nothing is known of what production runs.'),
                                    default => __('No package on production has a security advisory.'),
                                } }}</span>
                            @endforelse
                        </div>
                    @endforeach
                    @if ($repository->production_differs === false && $repository->production_commit !== null)
                        <span class="rc-muted rc-pad">{{ __('Production runs the same lock file as the main branch.') }} {{ $deployed }}</span>
                    @endif
                </section>
            </div>
        @endif

        @if ($securityRules !== null)
            <div class="rc-row">
                <section class="rc-card rc-grow-1" aria-labelledby="rc-security-rules">
                    <div class="rc-card-bar">
                        <h2 id="rc-security-rules">{{ __('Security rules') }}</h2>
                        <span class="rc-meta">
                            @if ($repository->security_rules_checked_at !== null)
                                <span class="rc-muted">{{ __('Checked :when', ['when' => $repository->security_rules_checked_at->diffForHumans()]) }}</span>
                            @endif
                            {{ $this->checkSecurityRulesAction }}
                            {{-- The last pull request that set them, whatever became of it, beside the button that opens or updates one. --}}
                            @if ($securityRules['url'] !== null)
                                <a href="{{ $securityRules['url'] }}" target="_blank" rel="noopener">{{ __('Pull request #:number', ['number' => $repository->security_rules_pull_request]) }} →</a>
                            @endif
                            {{ $this->securityRulesAction }}
                        </span>
                    </div>
                    <div class="rc-activity">
                        @if (! $securityRules['current'])
                            <span class="rc-muted rc-pad">{{ $repository->security_rules_checked_at === null ? __('Not checked yet: tonight\'s audit checks composer.json on the main branch.') : __('The team\'s rules changed since the last check: composer.json is checked against them again.') }}</span>
                        @else
                            @forelse ($securityRules['violations'] as $violation)
                                <span class="rc-pad"><span class="rc-chip rc-chip-high">{{ __('Not met') }}</span> {{ $violation }}</span>
                            @empty
                                <span class="rc-muted rc-pad">{{ __('composer.json on the main branch meets every security rule of the team.') }}</span>
                            @endforelse
                        @endif
                    </div>
                </section>
            </div>
        @endif

        <div class="rc-row">
            <section class="rc-card rc-grow-1" aria-labelledby="rc-open-findings">
                <div class="rc-card-bar">
                    <h2 id="rc-open-findings">{{ __('Open findings') }}</h2>
                    <a href="{{ $targets['openFindings'] }}">{{ __('All') }} →</a>
                </div>
                <div class="rc-activity">
                    @forelse ($overview['openFindings'] as $finding)
                        @php($severity = strtolower((string) ($finding->severity ?? 'low')))
                        <a href="{{ $targets['openFindings'] }}">
                            <span class="rc-chip rc-chip-{{ in_array($severity, ['high', 'medium', 'low'], true) ? $severity : 'low' }}">{{ $severityLabel($severity) }}</span>
                            <span>
                                <strong>{{ $finding->title }}</strong>
                                <span class="rc-muted rc-mono">{{ $finding->path }}@if ($finding->line):{{ $finding->line }}@endif</span>
                                <span class="rc-muted">#{{ $finding->pull_request_id }} · {{ OpenFinding::statusLabels()[$finding->status] ?? $finding->status }}</span>
                            </span>
                        </a>
                    @empty
                        <span class="rc-muted rc-pad">{{ __('Nothing left open on merged pull requests.') }}</span>
                    @endforelse
                </div>
            </section>

            <section class="rc-card rc-grow-1" aria-labelledby="rc-rules">
                <div class="rc-card-bar">
                    <h2 id="rc-rules">{{ __('Rules') }}</h2>
                    <a href="{{ $targets['rules'] }}">{{ $isAdmin ? __('Manage') : __('All') }} →</a>
                </div>
                <div class="rc-activity">
                    @forelse ($overview['rules'] as $rule)
                        <div class="rc-pad">
                            <span class="rc-tag">{{ $rule->kind->text() }}</span>
                            <strong>{{ $rule->title }}</strong>
                            <span class="rc-muted">
                                {{ collect([
                                    $rule->repository_id === null ? __('Every repository') : __('This repository'),
                                    $rule->paths ? __('only in :paths', ['paths' => implode(', ', $rule->paths)]) : null,
                                    $rule->kind === ReviewRuleKind::Check && $rule->severity ? __(':severity when broken', ['severity' => $severityLabel($rule->severity)]) : null,
                                ])->filter()->implode(' · ') }}
                            </span>
                        </div>
                    @empty
                        <span class="rc-muted rc-pad">{{ __('No rules yet.') }} {{ $isAdmin ? __('Add one above, or mark a finding "Not a problem" and make it a rule.') : '' }}</span>
                    @endforelse
                </div>
            </section>

            <section class="rc-card rc-grow-1" aria-labelledby="rc-reviewers">
                <div class="rc-card-bar">
                    <h2 id="rc-reviewers">{{ __('Reviewers') }}</h2>
                </div>
                <div class="rc-scroll">
                    <table class="rc-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Reviewer') }}</th>
                                <th scope="col" class="rc-num">{{ __('Reviews') }}</th>
                                <th scope="col" class="rc-num">{{ __('Accepted') }}</th>
                                <th scope="col" class="rc-num">{{ __('Median') }}</th>
                                <th scope="col" class="rc-num">{{ __('Cost') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($overview['reviewers'] as $reviewer)
                                <tr>
                                    <td>{{ $reviewer['name'] }}</td>
                                    <td class="rc-num">{{ $reviewer['reviews'] }}</td>
                                    <td class="rc-num"><strong class="rc-tone-primary">{{ $reviewer['accepted'] }}</strong></td>
                                    <td class="rc-num">{{ $reviewer['median'] ?? '—' }}</td>
                                    <td class="rc-num">{{ Currency::show($reviewer['cost']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="rc-muted">{{ __('No reviews in the period.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</x-filament-panels::page>
