<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\SecurityAudits\Pages;

use App\Filament\App\Resources\SecurityAudits\SecurityAuditResource;
use App\Filament\CurrentTenant;
use App\Filament\TenantRole;
use App\Models\Repository;
use App\Models\SecurityAudit;
use App\Runners\Runners;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Throwable;

/**
 * @property SecurityAudit $record
 */
class ViewSecurityAudit extends ViewRecord
{
    protected static string $resource = SecurityAuditResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->record->title;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('run')
                ->label(__('Run the audit'))
                ->icon(Heroicon::OutlinedPlay)
                ->visible(fn (Runners $runners): bool => TenantRole::isAdmin() && $runners->containerFor()->available())
                ->modalHeading(__('Run this audit'))
                ->modalDescription(__('Each repository gets a security review of its own that looks for this issue alone, on its main branch unless you name another. It reads the whole branch, so each run takes a while and costs about what a security review does. The results show below as they come in.'))
                ->schema([
                    Toggle::make('all')
                        ->label(__('Every repository of the team'))
                        ->live(),
                    Select::make('repositories')
                        ->label(__('Repositories'))
                        ->multiple()
                        ->options(fn (): array => self::repositories())
                        ->searchable()
                        ->required(fn (Get $get): bool => ! $get('all'))
                        ->hidden(fn (Get $get): bool => (bool) $get('all')),
                    TextInput::make('branch')
                        ->label(__('Branch'))
                        ->maxLength(255)
                        ->regex('/^[\\w.\\/-]+$/')
                        ->placeholder(__('The main branch'))
                        ->helperText(__('Leave empty for each repository\'s main branch, as its host names it.')),
                ])
                ->modalSubmitActionLabel(__('Run'))
                ->action(function (array $data, Runners $runners): void {
                    $query = CurrentTenant::get()->repositories();
                    $repositories = ($data['all'] ?? false) ? $query->get() : $query->whereKey($data['repositories'] ?? [])->get();
                    $branch = filled($data['branch'] ?? null) ? (string) $data['branch'] : null;
                    $failed = [];

                    foreach ($repositories as $repository) {
                        try {
                            // Where the repository's reviewers run, or the platform's for one that reviews from the diff.
                            $runners->containerFor($repository->runnerName())->startSecurityReview($repository, $branch, $this->record);
                        } catch (Throwable $exception) {
                            report($exception);
                            $failed[] = $repository->slug;
                        }
                    }

                    $started = $repositories->count() - count($failed);
                    $notification = Notification::make()
                        ->title($started === 1 ? __('The audit is started on one repository') : __('The audit is started on :count repositories', ['count' => $started]))
                        ->status($failed === [] ? 'success' : 'warning');

                    if ($failed !== []) {
                        $notification->body(__('Not started on: :repositories', ['repositories' => implode(', ', $failed)]))->persistent();
                    }

                    $notification->send();
                }),
            EditAction::make()
                ->color('gray')
                ->modalDescription(__('A run that is done keeps what it was told; a change counts for the runs started after it.')),
            DeleteAction::make()
                ->modalDescription(__('The audit goes, and its runs stay under Security, without it.')),
        ];
    }

    /**
     * The team's repositories, by id.
     *
     * @return array<int, string>
     */
    protected static function repositories(): array
    {
        return CurrentTenant::get()->repositories()->get()
            ->sortBy(fn (Repository $repository): string => $repository->fullName())
            ->mapWithKeys(fn (Repository $repository): array => [$repository->getKey() => $repository->fullName()])
            ->all();
    }
}
