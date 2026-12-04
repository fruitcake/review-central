@php
    use App\Filament\App\Resources\ReviewRuns\ReviewRunResource;
    use App\Filament\RunPresenter;
    use App\Runners\Local\ManualReviews;
    use App\Runners\Runners;
    use App\Services\Currency;
    use App\Services\ReviewSettings;
    use Illuminate\Support\Str;

    $outcome = RunPresenter::outcome($run);
    $ticket = $run->context['ticket'] ?? null;
    $pullRequest = $run->context['pull_request'] ?? [];
    // Numbered among the pull request's own reviews, as in its runs below: trials are not one of them.
    $reviews = $siblings->reject(fn ($sibling): bool => (bool) $sibling->custom)->values();
    $position = $reviews->search(fn ($sibling) => $sibling->is($run));
    $newest = $reviews->last();
    $usage = collect($run->usage ?? [])->reduce(function (array $sum, array $types): array {
        foreach (['input', 'output', 'cache_read', 'cache_creation'] as $type) {
            $sum[$type] += (int) ($types[$type] ?? 0);
        }

        return $sum;
    }, ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_creation' => 0]);
    $tokens = array_sum($usage);
    // What the instructions held, rather than their version's hash: the titles of their files.
    $instructions = ($version = $run->instructionsVersion) === null ? null : [
        'files' => (fn (array $titles): string => count($titles) <= 3 ? implode(', ', $titles) : __(':files and :count more', ['files' => implode(', ', array_slice($titles, 0, 3)), 'count' => count($titles) - 3]))(array_values(array_filter(array_map(fn (array $file): string => (string) ($file['title'] ?: $file['file']), $version->files ?? [])))),
        'since' => $version->created_at === null ? null : \App\Filament\LocalTime::of($version->created_at)->translatedFormat('j M Y'),
    ];
    $statuses = ['new' => __('New'), 'open' => __('Still open'), 'fixed' => __('Fixed'), 'acknowledged' => __('Acknowledged'), 'false_positive' => __('Not a problem'), 'unreported' => __('No longer reported')];
    $severities = ['high' => __('High'), 'medium' => __('Medium'), 'low' => __('Low')];
    // Only a web address becomes a link: a ticket's address comes from whatever its tracker answered.
    $link = fn (?string $url, string $label) => $url === null || preg_match('~^https?://~i', $url) !== 1
        ? e($label)
        : '<a href="'.e($url).'" target="_blank" rel="noopener">'.e($label).' ↗</a>';
@endphp

<x-filament-panels::page>
    <div class="rc-stack">
        <div class="rc-meta">
            <span class="rc-chip rc-chip-{{ $outcome['tone'] }}">{{ $outcome['label'] }}</span>
            @if ($run->custom && $run->pull_request_id !== null)
                <span class="rc-muted">
                    {{ __('Trial') }}
                    @if ($newest !== null) · {{ __('the newest run: :outcome', ['outcome' => Str::lower(RunPresenter::outcome($newest)['label'])]) }} @endif
                </span>
            @elseif ($position !== false && $reviews->count() > 1)
                <span class="rc-muted">
                    {{ __('Run :position of :total', ['position' => $position + 1, 'total' => $reviews->count()]) }}
                    @if (! $newest->is($run)) · {{ __('the newest run: :outcome', ['outcome' => Str::lower(RunPresenter::outcome($newest)['label'])]) }} @endif
                </span>
            @endif
            <span class="rc-mono">{{ $run->workspace }}/{{ $run->slug }}</span>
            @if ($run->pull_request_id)
                <span>{!! $link($run->pullRequestUrl(), "PR #{$run->pull_request_id}") !!}</span>
            @endif
            <span>{{ $run->branch }}@if (filled($pullRequest['destination_branch'] ?? null)) → {{ $pullRequest['destination_branch'] }}@endif</span>
            <span>
                {{ __('Ticket:') }}
                @if ($ticket === null)
                    <span class="rc-muted">{{ __('None named in the title') }}</span>
                @else
                    {!! $link($ticket['url'] ?? null, (string) ($ticket['reference'] ?? '')) !!}
                    @if (filled($ticket['error'] ?? null)) <span class="rc-tone-danger">{{ $ticket['error'] }}</span> @endif
                @endif
            </span>
        </div>

        @if (filled($ticket['markdown'] ?? null))
            {{-- Closed: what the review read of the ticket, for whoever wants to judge the change by it. --}}
            <details class="rc-card rc-pad rc-collapse">
                <summary>
                    <span>{{ __('Ticket :reference', ['reference' => $ticket['reference']]) }}</span>
                    <span class="rc-muted">{{ filled($ticket['source'] ?? null) ? __('as the review read it, from :source', ['source' => $ticket['source']]) : __('as the review read it') }}</span>
                </summary>
                {{-- Someone wrote it in the tracker: its markdown, without HTML of its own or links that are not web addresses. --}}
                <div class="rc-prose rc-ticket-text">{!! Str::markdown(Str::limit($ticket['markdown'], 6000), ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
            </details>
        @endif

        @php($trials = $siblings->filter(fn ($sibling): bool => $sibling->custom)->count())
        @if ($siblings->count() > 1)
            {{-- Trials and comparisons are kept off the pull request, and here too until asked for; open on a trial's own page. --}}
            <section class="rc-card rc-pad" aria-labelledby="rc-runs" x-data="{ trials: @js((bool) $run->custom) }">
                <div class="rc-card-head">
                    <h2 id="rc-runs">{{ __('Runs on this pull request') }}</h2>
                    @if ($trials > 0)
                        <button type="button" class="rc-link-button" x-on:click="trials = ! trials" x-bind:aria-expanded="trials">
                            <span x-show="! trials" @if ($run->custom) x-cloak @endif>{{ __('Show trials (:count)', ['count' => $trials]) }}</span>
                            <span x-show="trials" @unless ($run->custom) x-cloak @endunless>{{ __('Hide trials') }}</span>
                        </button>
                    @endif
                </div>
                @php($number = 0)
                <div class="rc-timeline">
                    @foreach ($siblings as $sibling)
                        @php($result = RunPresenter::outcome($sibling))
                        @unless ($sibling->custom)
                            @php($number++)
                        @endunless
                        <a href="{{ ReviewRunResource::getUrl('view', ['record' => $sibling]) }}" @class(['rc-timeline-run', 'rc-current' => $sibling->is($run)]) @if ($sibling->is($run)) aria-current="true" @endif @if ($sibling->custom && ! $sibling->is($run)) x-show="trials" @unless ($run->custom) x-cloak @endunless @endif>
                            <span class="rc-timeline-top"><strong>{{ $sibling->custom ? __('Trial') : __('Run :number', ['number' => $number]) }} · {{ \App\Filament\LocalTime::of($sibling->started_at)->translatedFormat('j M H:i') }}</strong><span class="rc-mono">{{ substr($sibling->commit, 0, 7) }}</span></span>
                            <span class="rc-chip rc-chip-{{ $result['tone'] }}">{{ $result['label'] }}</span>
                            <span class="rc-muted">
                                @if (RunPresenter::live($sibling))
                                    {{-- The counter is our own markup, with only numbers in it. --}}
                                    {!! __(':time so far', ['time' => view('filament.app.partials.elapsed', ['since' => $sibling->started_at])->render()]) !!}
                                @else
                                {{ collect([
                                    $sibling->findings === null ? null : ($sibling->openFindings() === 0 ? __('No open findings') : __(':count open', ['count' => $sibling->openFindings()])),
                                    RunPresenter::duration($sibling->duration_seconds),
                                    $sibling->cost === null ? null : Currency::show($sibling->cost),
                                ])->filter()->implode(' · ') ?: '—' }}
                                @endif
                            </span>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif

        <div class="rc-row">
            <div class="rc-grow-2 rc-column">
                @if (filled($run->manual_review))
                    <section class="rc-card rc-pad" aria-labelledby="rc-manual">
                        <h2 id="rc-manual">{{ __('For a person to check') }}</h2>
                        <span class="rc-muted">{{ $run->needsManualReview() ? __('The review found nothing that holds the merge, and has not approved the pull request.') : __('Besides the findings below.') }}</span>
                        <div class="rc-prose">
                            <ul>
                                @foreach ($run->manual_review as $point)
                                    <li>{{ $point }}</li>
                                @endforeach
                            </ul>
                        </div>
                    </section>
                @endif

                <section class="rc-card rc-pad" aria-labelledby="rc-summary">
                    <h2 id="rc-summary">{{ __('Summary') }}</h2>
                    @if ($classification !== null)
                        {{-- How the change was judged before the review, which decided how it was reviewed. --}}
                        <p class="rc-classified">
                            <span class="rc-chip rc-chip-neutral">{{ $classification->text() }}</span>
                            @if ($classification->reason !== null) {{ $classification->reason }} @endif
                            <span class="rc-muted">{{ $classification->files_count === 1 ? __(':count file', ['count' => $classification->files_count]) : __(':count files', ['count' => $classification->files_count]) }}, +{{ $classification->lines_added }} −{{ $classification->lines_removed }}{{ $classification->cost === null ? '' : ' · '.__('classified for about :cost', ['cost' => Currency::show($classification->cost, null, 4)]) }}</span>
                        </p>
                    @endif
                    @if (filled($run->summary))
                        <div class="rc-prose">{!! Str::markdown($run->summary, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                    @else
                        <span class="rc-muted">{{ RunPresenter::standing($run) }}</span>
                    @endif
                </section>

                {{-- Asks again every few seconds for as long as the review is queued or runs, with or
                     without a log yet; the page then settles on how it ended. --}}
                @if ($live)
                    <div wire:poll.{{ $poll }} hidden></div>
                @endif

                {{-- While it runs the log is what there is to watch; once done, the findings come first. --}}
                @if ($live)
                    @include('filament.app.partials.review-log')
                @endif

                <section class="rc-card rc-pad" aria-labelledby="rc-findings">
                    <div class="rc-card-head">
                        <h2 id="rc-findings">{{ __('Findings') }}</h2>
                        <span class="rc-muted">{{ __('Your answers show how often the reviewer is right, per category') }}</span>
                    </div>
                    @forelse ($findings as $finding)
                        @php($severity = strtolower((string) ($finding['severity'] ?? 'low')))
                        @php($status = (string) ($finding['status'] ?? ''))
                        <article class="rc-finding">
                            <div class="rc-finding-tags">
                                <span class="rc-mono rc-finding-id">{{ $finding['id'] ?? '' }}</span>
                                <span class="rc-chip rc-chip-{{ in_array($severity, ['high', 'medium', 'low'], true) ? $severity : 'low' }}">{{ $severities[$severity] ?? ucfirst($severity) }}</span>
                                @if (filled($finding['category'] ?? null)) <span class="rc-tag">{{ ucfirst((string) $finding['category']) }}</span> @endif
                                <span class="rc-chip rc-chip-{{ $status === 'fixed' ? 'approved' : 'neutral' }}">{{ $statuses[$status] ?? ucfirst($status) }}</span>
                                @if ($finding['blocks']) <span class="rc-chip rc-chip-changes">{{ __('Holds the merge') }}</span> @endif
                            </div>
                            <h3>{{ $finding['title'] ?? '' }}</h3>
                            @if (filled($finding['path'] ?? null))
                                @php($at = $fileUrl((string) $finding['path'], $finding['line'] ?? null))
                                @if ($at !== null)
                                    <a class="rc-mono rc-muted rc-file-link" href="{{ $at }}" target="_blank" rel="noopener" title="{{ __('As it was at :commit', ['commit' => Str::limit((string) $run->commit, 8, '')]) }}">{{ $finding['path'] }}@if (filled($finding['line'] ?? null)):{{ $finding['line'] }}@endif</a>
                                @else
                                    <span class="rc-mono rc-muted">{{ $finding['path'] }}@if (filled($finding['line'] ?? null)):{{ $finding['line'] }}@endif</span>
                                @endif
                            @endif
                            @if (filled($finding['details'] ?? null))
                                <div class="rc-prose">{!! Str::markdown((string) $finding['details'], ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                            @endif
                            @if (filled($finding['suggestion'] ?? null))
                                <pre class="rc-code">{{ $finding['suggestion'] }}</pre>
                            @endif
                            @foreach ($explanations[(string) ($finding['id'] ?? '')] ?? [] as $explanation)
                                <span class="rc-muted">{{ $explanation }}</span>
                            @endforeach
                            <div class="rc-verdicts">
                                <span class="rc-muted">{{ __('Was this right?') }}</span>
                                @foreach (\App\Enums\FindingVerdictKind::cases() as $kind)
                                    @php($given = ($verdicts[(string) ($finding['id'] ?? '')] ?? null) === $kind)
                                    <button type="button" wire:click="judge(@js((string) ($finding['id'] ?? '')), '{{ $kind->value }}')" aria-pressed="{{ $given ? 'true' : 'false' }}" @class(['rc-verdict', "rc-verdict-{$kind->value}", 'rc-on' => $given])>{{ $kind === \App\Enums\FindingVerdictKind::Valid && $status === 'fixed' ? __('Was valid') : $kind->text() }}</button>
                                @endforeach
                                @php($mine = $verdicts[(string) ($finding['id'] ?? '')] ?? null)
                                @if ($mine !== null && ! $mine->accepts())
                                    <select aria-label="{{ __('Why') }}" class="rc-reason" wire:change="explain(@js((string) ($finding['id'] ?? '')), $event.target.value)">
                                        <option value="">{{ __('Why?') }}</option>
                                        @foreach (\App\Enums\FindingVerdictReason::cases() as $reason)
                                            <option value="{{ $reason->value }}" title="{{ $reason->description() }}" @selected(($reasons[(string) ($finding['id'] ?? '')] ?? null) === $reason)>{{ $reason->text() }}</option>
                                        @endforeach
                                    </select>
                                @endif
                                @if (in_array((string) ($finding['id'] ?? ''), $dismissed, true) && $this->makeRuleAction->isVisible())
                                    {{ ($this->makeRuleAction)(['finding' => (string) ($finding['id'] ?? '')]) }}
                                @endif
                            </div>
                        </article>
                    @empty
                        <span class="rc-muted">{{ $run->findings === null ? __('No findings reported yet.') : __('No findings.') }}</span>
                    @endforelse
                </section>

                @if (! $live)
                    @include('filament.app.partials.review-log')
                @endif

                @if ($run->pull_request_id !== null)
                    <section class="rc-card rc-pad" aria-labelledby="rc-questions">
                        <div class="rc-card-head">
                            <h2 id="rc-questions">{{ __('Questions') }}</h2>
                            <span class="rc-muted">{{ __('asked here, or on the pull request with @review') }}</span>
                        </div>
                        {{-- Answered here alone: nothing is said on the pull request. --}}
                        <form wire:submit="ask" class="rc-ask">
                            <label for="rc-ask-question" class="rc-muted">{{ __('Ask the reviewer about this pull request. It answers here, from the session of its last review; nothing is posted on the pull request.') }}</label>
                            <textarea id="rc-ask-question" wire:model="question" rows="3" maxlength="4000" placeholder="{{ __('Why is this a problem, and where else does it happen?') }}"></textarea>
                            @error('question') <span class="rc-tone-danger">{{ $message }}</span> @enderror
                            <div><button type="submit" class="rc-button" wire:loading.attr="disabled" wire:target="ask">{{ __('Ask') }}</button></div>
                        </form>
                        {{-- Looks again while an answer is on its way. --}}
                        @if ($questions->contains(fn ($question) => in_array($question->status, [\App\Models\ReviewQuestion::STATUS_ASKED, \App\Models\ReviewQuestion::STATUS_UNSURE], true)))
                            <div wire:poll.5s hidden></div>
                        @endif
                        @foreach ($questions as $question)
                            <div class="rc-question">
                                <p><strong>{{ $question->author ?? __('Someone') }}</strong> <span class="rc-muted">{{ \App\Filament\LocalTime::of($question->created_at)->translatedFormat('j M, H:i') }} · {{ $question->comment_id === null ? __('here') : __('on the pull request') }}</span></p>
                                <p>{{ $question->question }}</p>
                                @if ($question->status === \App\Models\ReviewQuestion::STATUS_ANSWERED)
                                    <div class="rc-prose">{!! Str::markdown((string) $question->answer, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                                    <span class="rc-muted">{{ $question->resumed ? __('Answered from the last review\'s session') : __('Answered from the code alone') }}{{ $question->cost === null ? '' : ' · '.Currency::show($question->cost) }}</span>
                                @else
                                    <span class="rc-muted">{{ $question->status === \App\Models\ReviewQuestion::STATUS_FAILED ? __('The reviewer gave no answer.') : __('The reviewer is answering.') }}</span>
                                @endif
                                {{-- What it did while it answered: open while it does, as a review's log. --}}
                                @php($answering = in_array($question->status, [\App\Models\ReviewQuestion::STATUS_ASKED, \App\Models\ReviewQuestion::STATUS_UNSURE], true))
                                @if (($questionLog = app(\App\Runners\Container\RunLog::class)->questionTail($question)) !== null)
                                    {{-- Stays at the end while new lines come in, unless someone scrolled up to read, as the review's log does. --}}
                                    <details class="rc-question-log" wire:ignore.self @if ($answering) open @endif
                                        x-data="{ follow: true }"
                                        x-on:toggle="if ($el.open) { follow = true; requestAnimationFrame(() => { $refs.log.scrollTop = $refs.log.scrollHeight }) }"
                                    >
                                        <summary class="rc-muted">{{ __('Log') }}{{ $answering ? ' · '.__('follows the answer as it is written') : '' }}{{ $questionLog['truncated'] ? ' · '.__('the end of it') : '' }}</summary>
                                        <pre class="rc-log" tabindex="0" aria-label="{{ __('Log of this answer') }}" x-ref="log"
                                            x-init="$el.scrollTop = $el.scrollHeight; new MutationObserver(() => { if (follow) $el.scrollTop = $el.scrollHeight }).observe($el, { childList: true, characterData: true, subtree: true })"
                                            x-on:scroll="follow = $el.scrollTop + $el.clientHeight >= $el.scrollHeight - 24"
                                        >{{ $questionLog['text'] === '' ? __('Nothing printed yet.') : $questionLog['text'] }}</pre>
                                    </details>
                                @endif
                            </div>
                        @endforeach
                    </section>
                @endif
            </div>

            <aside class="rc-grow-1 rc-column">
                <section class="rc-card rc-pad" aria-labelledby="rc-cost">
                    <h2 id="rc-cost">{{ __('Cost of this run') }}</h2>
                    <div class="rc-pairs">
                        <div><span class="rc-muted">{{ __('Cost') }}</span><strong>{{ $run->cost === null ? __('Unknown') : Currency::show($run->cost) }}</strong></div>
                        <div><span class="rc-muted">{{ __('Duration') }}</span><strong>
                            @if ($live)
                                @include('filament.app.partials.elapsed', ['since' => $run->started_at])
                            @else
                                {{ RunPresenter::duration($run->duration_seconds) ?? '—' }}
                            @endif
                        </strong></div>
                        <div><span class="rc-muted">{{ __('Tokens') }}</span><strong>{{ number_format($tokens) }}</strong></div>
                        <div><span class="rc-muted">{{ __('Read from cache') }}</span><strong>{{ ($rate = $run->cacheHitRate()) === null ? '—' : round($rate * 100).'%' }}</strong></div>
                    </div>
                    @if ($run->cost_estimated)
                        <span class="rc-muted">{{ __('Estimated from the tokens and the price list.') }}</span>
                    @endif
                    @if ($tokens > 0)
                        @php($newlyRead = $usage['cache_creation'] + $usage['input'])
                        <div class="rc-bar rc-bar-tall">
                            <div class="rc-fill-primary" style="width: {{ $usage['cache_read'] / $tokens * 100 }}%"></div>
                            <div class="rc-fill-sky" style="width: {{ $newlyRead / $tokens * 100 }}%"></div>
                            <div class="rc-fill-accent" style="width: {{ $usage['output'] / $tokens * 100 }}%"></div>
                        </div>
                        <div class="rc-legend rc-legend-stacked">
                            <span><i class="rc-fill-primary"></i>{{ __('Read again from cache :count', ['count' => number_format($usage['cache_read'])]) }}</span>
                            <span><i class="rc-fill-sky"></i>{{ __('Newly read :count', ['count' => number_format($newlyRead)]) }}</span>
                            <span><i class="rc-fill-accent"></i>{{ __('Thought and written :count', ['count' => number_format($usage['output'])]) }}</span>
                        </div>
                        <span class="rc-muted">{{ __('Every turn sends the whole conversation again, so most tokens are the same instructions and files read once more. What the reviewer newly read (instructions, diff, files, tool output) and what it thought and wrote are the parts that show how much work it did.') }}</span>
                    @endif
                    @if ($siblings->count() > 1)
                        <div class="rc-note">{{ __('This pull request so far:') }} <strong>{{ __(':count runs', ['count' => $siblings->count()]) }} · {{ Currency::show($siblings->sum(fn ($sibling) => (float) $sibling->cost)) }}</strong></div>
                    @endif
                </section>

                <section class="rc-card rc-pad" aria-labelledby="rc-details">
                    <h2 id="rc-details">{{ __('Run details') }}</h2>
                    <dl class="rc-details">
                        <dt>{{ __('Started') }}</dt><dd>{{ \App\Filament\LocalTime::of($run->started_at)->translatedFormat('j M Y, H:i:s') }}</dd>
                        @if ($run->peak_memory_mb !== null)
                            <dt>{{ __('Memory') }}</dt><dd>{{ $run->memory_limit === null ? __(':memory MB at most', ['memory' => number_format($run->peak_memory_mb)]) : __(':memory MB at most, of :limit allowed', ['memory' => number_format($run->peak_memory_mb), 'limit' => $run->memory_limit]) }}</dd>
                        @endif
                        @if ($run->sandbox !== null)
                            <dt>{{ __('Sandbox') }}</dt><dd>{{ ucfirst($run->sandbox) }}{{ $run->sandbox_size === null ? '' : " · {$run->sandbox_size}" }}{{ $run->sandbox_seconds === null ? '' : ' · '.RunPresenter::duration($run->sandbox_seconds) }}{{ $run->sandbox_cost === null ? '' : ' · '.__('about :cost', ['cost' => Currency::show($run->sandbox_cost, null, 4)]) }}{{ \App\Filament\App\Resources\ReviewRuns\ReviewRunResource::warm($run, ' · '.__('warm until :time for the next review of this branch')) }}</dd>
                        @endif
                        @if ($run->queue_seconds !== null)
                            <dt>{{ __('Waited') }}</dt><dd>{{ __(':duration for a worker', ['duration' => RunPresenter::duration($run->queue_seconds)]) }}</dd>
                        @endif
                        <dt>{{ __('Runner') }}</dt><dd>{{ rescue(fn () => app(Runners::class)->get((string) $run->runner)->shortLabel(), $run->runner === ManualReviews::RUNNER ? __('By hand') : '—', false) }}{{ $run->runnerMachine === null ? '' : ' · '.__(':machine, of :name', ['machine' => $run->runnerMachine->name, 'name' => $run->runnerMachine->user->name]) }}</dd>
                        <dt>{{ __('Build') }}</dt><dd>{{ $run->build_number === null ? '—' : "#{$run->build_number}" }}</dd>
                        <dt>{{ __('Reviewer') }}</dt><dd>{{ RunPresenter::reviewer($run) ?? '—' }}</dd>
                        <dt>{{ __('Model') }}</dt><dd>{{ $run->model ?? '—' }}</dd>
                        <dt>{{ __('Effort') }}</dt><dd>{{ $run->effort ?? __('Default') }}</dd>
                        @if ($run->modules !== null)
                            <dt>{{ __('Parts') }}</dt><dd>{{ ucfirst(ReviewSettings::describeModules($run->modules)) }}</dd>
                        @endif
                        @if ($instructions !== null)
                            {{-- Which instructions, by what they hold and since when they were read so; the version itself on hover. --}}
                            <dt>{{ __('Instructions') }}</dt><dd title="{{ __('Version :version', ['version' => $run->instructions_version]) }}">{{ $instructions['files'] }}{{ $instructions['since'] === null ? '' : ' · '.__('used since :date', ['date' => $instructions['since']]) }}</dd>
                        @endif
                        <dt>{{ __('Commit') }}</dt><dd class="rc-mono">{{ substr($run->commit, 0, 12) }}</dd>
                        @if (($run->metrics['cpu_average'] ?? null) !== null)
                            <dt>{{ __('Processor') }}</dt><dd>{{ ($run->metrics['processors'] ?? null) === null ? __(':average on average, :peak at most', ['average' => $run->metrics['cpu_average'], 'peak' => $run->metrics['cpu_peak']]) : __(':average on average, :peak at most, of :processors', ['average' => $run->metrics['cpu_average'], 'peak' => $run->metrics['cpu_peak'], 'processors' => $run->metrics['processors']]) }}{{ ($run->metrics['starved_percent'] ?? 0) > 0 ? ' · '.__('short of it :percent% of the time', ['percent' => $run->metrics['starved_percent']]) : '' }}</dd>
                        @endif
                    </dl>
                    @if (! empty($run->metrics['steps']))
                        @php($slowest = collect($run->metrics['steps'])->sortByDesc(fn ($step) => (int) ($step['seconds'] ?? 0))->first())
                        {{-- Closed: what each step took is for whoever looks into a slow or heavy review. --}}
                        <details class="rc-collapse">
                            <summary>
                                <span>{{ __('Steps') }}</span>
                                <span class="rc-muted">{{ count($run->metrics['steps']) }} · {{ __('longest :step, :duration', ['step' => $slowest['name'], 'duration' => RunPresenter::duration((int) $slowest['seconds'])]) }}</span>
                            </summary>
                        <table class="rc-steps">
                            <thead><tr><th scope="col">{{ __('Step') }}</th><th scope="col">{{ __('Took') }}</th><th scope="col">{{ __('Memory') }}</th><th scope="col">{{ __('Processor') }}</th></tr></thead>
                            <tbody>
                                @foreach ($run->metrics['steps'] as $step)
                                    <tr>
                                        <td>{{ $step['name'] }}</td>
                                        <td>{{ RunPresenter::duration((int) $step['seconds']) }}</td>
                                        <td>{{ ($step['peak_memory_mb'] ?? null) === null ? '—' : number_format($step['peak_memory_mb']).' MB' }}</td>
                                        <td>{{ ($step['cpu_average'] ?? null) === null ? '—' : $step['cpu_average'].' · '.__(':peak max', ['peak' => $step['cpu_peak']]) }}{{ ($step['starved_percent'] ?? 0) >= 25 ? ' · '.__('short') : '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        </details>
                    @endif
                </section>

                <section class="rc-card rc-pad rc-rate" aria-labelledby="rc-rate">
                    <h2 id="rc-rate">{{ __('Rate this review') }}</h2>
                    @if ($ratings->isEmpty())
                        <span>{{ __('Nobody rated this review yet. Ratings show how useful the reviews are, per repository and per category.') }}</span>
                    @else
                        @foreach ($ratings as $rating)
                            <div>
                                <strong>{{ __(':score of 5', ['score' => $rating->score]) }}</strong> · {{ $rating->name ?? __('Anonymous') }} · {{ $rating->created_at->diffForHumans() }}
                                @if (filled($rating->comment)) <div>{{ $rating->comment }}</div> @endif
                            </div>
                        @endforeach
                    @endif
                    <div class="rc-stars" role="group" aria-label="{{ __('Your rating') }}">
                        @foreach (range(1, 5) as $score)
                            <button type="button" wire:click="rate({{ $score }})" aria-label="{{ __(':score of 5', ['score' => $score]) }}" aria-pressed="{{ $ownScore === $score ? 'true' : 'false' }}" @class(['rc-on' => $ownScore !== null && $score <= $ownScore])>
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="m12 2 3 6.5 7 .9-5.2 4.8 1.4 7L12 17.8 5.8 21.2l1.4-7L2 9.4l7-.9z"/></svg>
                            </button>
                        @endforeach
                    </div>
                    <a href="{{ route('reviews.rate', ['token' => $run->ratingToken()]) }}" target="_blank" rel="noopener">{{ __('The rating page, to share') }} ↗</a>
                </section>
            </aside>
        </div>
    </div>
</x-filament-panels::page>
