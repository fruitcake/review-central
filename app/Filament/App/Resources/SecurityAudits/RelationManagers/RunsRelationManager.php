<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\SecurityAudits\RelationManagers;

use App\Filament\App\Resources\ReviewRuns\ReviewRunResource;
use App\Filament\LocalTime;
use App\Filament\RunPresenter;
use App\Filament\TenantRole;
use App\Models\ReviewRun;
use App\Runners\Security\SecurityAuditFix;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * The runs of a security audit, one per repository it was run on: what each
 * found, and the fix Claude made of it where a person asked for one.
 */
class RunsRelationManager extends RelationManager
{
    protected static string $relationship = 'reviewRuns';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Runs');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('repository'))
            ->defaultSort('started_at', 'desc')
            // A run and its fix take minutes, and either may end while the page is open.
            ->poll('15s')
            ->columns([
                TextColumn::make('repository.slug')
                    ->label(__('Repository'))
                    ->state(fn (ReviewRun $record): string => $record->repository->fullName())
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereLike('slug', "%{$search}%")),
                TextColumn::make('branch')->label(__('Branch'))->placeholder(__('main branch')),
                TextColumn::make('status')
                    ->label(__('Outcome'))
                    ->html()
                    ->state(fn (ReviewRun $record): HtmlString => ReviewRunResource::chip(self::outcome($record)['label'], self::outcome($record)['tone'])),
                TextColumn::make('findings')
                    ->label(__('Findings'))
                    ->state(fn (ReviewRun $record): ?string => self::findings($record))
                    ->placeholder('—'),
                TextColumn::make('audit_fix')
                    ->label(__('Fix'))
                    ->html()
                    ->state(fn (ReviewRun $record): ?HtmlString => self::fix($record))
                    ->tooltip(fn (ReviewRun $record): ?string => self::fixNote($record))
                    ->placeholder('—'),
                TextColumn::make('started_at')
                    ->label(__('Started'))
                    ->formatStateUsing(fn (ReviewRun $record): string => LocalTime::of($record->started_at)->translatedFormat('j M Y, H:i')),
            ])
            ->recordActions([
                Action::make('open')
                    ->label(__('Open'))
                    ->url(fn (ReviewRun $record): string => ReviewRunResource::getUrl('view', ['record' => $record])),
                Action::make('pullRequest')
                    ->label(__('Pull request'))
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->visible(fn (ReviewRun $record): bool => is_string($record->audit_fix['url'] ?? null))
                    ->url(fn (ReviewRun $record): ?string => $record->audit_fix['url'] ?? null, shouldOpenInNewTab: true),
                Action::make('fix')
                    ->label(fn (ReviewRun $record): string => isset($record->audit_fix) ? __('Make the fix again') : __('Make a fix'))
                    ->icon(Heroicon::OutlinedWrenchScrewdriver)
                    ->visible(fn (ReviewRun $record): bool => TenantRole::isAdmin() && SecurityAuditFix::askable($record))
                    ->requiresConfirmation()
                    ->modalHeading(__('Have Claude make the fix'))
                    ->modalDescription(__('Claude reads the issue and what this run found, adds the guards that are missing and updates the dependency where a fixed version fits, within a budget. Its change is checked and opened as a draft pull request on a branch of Review Central\'s own, to review before merging. Asked again, it replaces the fix on that branch.'))
                    ->modalSubmitActionLabel(__('Make the fix'))
                    ->action(function (ReviewRun $record, SecurityAuditFix $fix): void {
                        // Asked twice at once: the second finds it queued.
                        if (! TenantRole::isAdmin() || ! SecurityAuditFix::askable($record->refresh())) {
                            return;
                        }

                        try {
                            $fix->request($record);
                        } catch (Throwable $exception) {
                            report($exception);
                            Notification::make()->title(__('The fix could not be queued'))->body(__('Nothing was started; try again in a moment.'))->danger()->send();

                            return;
                        }

                        Notification::make()->title(__('The fix is started'))->body(__('It shows here once Claude is done, with its pull request.'))->success()->send();
                    }),
            ]);
    }

    /**
     * What a run of an audit comes to: a fix needed, something to check by hand,
     * or nothing found. Whether the repository is affected at all is in the
     * run's summary, which says so in as many words.
     *
     * @return array{label: string, tone: string}
     */
    protected static function outcome(ReviewRun $run): array
    {
        return match (true) {
            $run->status !== ReviewRun::STATUS_UNPUBLISHED => RunPresenter::outcome($run),
            strtoupper((string) $run->result) === 'FAILED' => ['label' => __('Fix needed'), 'tone' => 'changes'],
            ($run->findings ?? []) !== [] => ['label' => __('No fix needed now'), 'tone' => 'manual'],
            ($run->manual_review ?? []) !== [] => ['label' => __('To check by hand'), 'tone' => 'manual'],
            default => ['label' => __('Nothing found'), 'tone' => 'approved'],
        };
    }

    protected static function findings(ReviewRun $run): ?string
    {
        $counts = RunPresenter::openBySeverity($run);

        if ($counts === []) {
            return null;
        }

        return implode(' · ', array_map(fn (string $severity, int $count): string => "{$count} ".match ($severity) {
            'high' => __('HIGH'),
            'medium' => __('MEDIUM'),
            'low' => __('LOW'),
            default => strtoupper($severity),
        }, array_keys($counts), $counts));
    }

    /**
     * Why a fix was not made, in the reader's language where it is this
     * application's to say, else as Claude or the host said it.
     */
    protected static function fixNote(ReviewRun $run): ?string
    {
        $reason = $run->audit_fix['reason'] ?? null;

        if ($reason === SecurityAuditFix::REMOVED) {
            return __('The repository or the audit was removed while the fix waited.');
        }

        if ($reason === SecurityAuditFix::NO_PULL_REQUESTS) {
            return __('This repository\'s connection opens no pull requests: it may only read, or its host has none.');
        }

        if ($reason === SecurityAuditFix::NO_ANTHROPIC) {
            return __('This team has no Anthropic connection, which a fix needs. Add one under AI providers.');
        }

        if ($reason === SecurityAuditFix::LEFT_DRAFT) {
            return __('Its pull request is no longer a draft, so it is left as it is. Close it to have the fix made again.');
        }

        if ($reason === SecurityAuditFix::DID_NOT_FINISH) {
            return __('The fix did not finish.');
        }

        // What the check or the host said follows, as it said it.
        $note = $run->audit_fix['note'] ?? null;

        if ($reason === SecurityAuditFix::PATCH_REFUSED) {
            return trim(__('Claude\'s fix was not used, because of what it changes:').' '.$note);
        }

        if ($reason === SecurityAuditFix::PUSH_REFUSED) {
            return trim(__('The fix could not be pushed. The connection\'s token needs write access to the repository\'s contents.').' '.$note);
        }

        return $note;
    }

    protected static function fix(ReviewRun $run): ?HtmlString
    {
        $status = $run->audit_fix['status'] ?? null;

        return match ($status) {
            null => null,
            SecurityAuditFix::QUEUED => ReviewRunResource::chip(__('Being made…'), 'running'),
            SecurityAuditFix::OPEN => ReviewRunResource::chip(__('Draft pull request #:number', ['number' => $run->audit_fix['pull_request'] ?? '?']), 'approved'),
            SecurityAuditFix::GAVE_UP => ReviewRunResource::chip(__('Claude gave up'), 'manual'),
            default => ReviewRunResource::chip(__('Not made'), 'failed'),
        };
    }
}
