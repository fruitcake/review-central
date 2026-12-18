<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Filament\CurrentTenant;
use App\Filament\TenantRole;
use App\Models\ReviewRun;
use App\Models\RunnerMachine;
use App\Models\User;
use App\Runners\LocalRunner;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The machines of the team's own people that take reviews off the local runner's
 * queue: for its admins to add one, see whether it still asks for work, and take
 * it away. Adding one is the team saying it trusts the reviews that machine sends.
 */
class LocalRunners extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static ?int $navigationSort = 93;

    public static function canAccess(): bool
    {
        return TenantRole::isAdmin() && app(LocalRunner::class)->available();
    }

    public function getTitle(): string|Htmlable
    {
        return __('Local runners');
    }

    public static function getNavigationLabel(): string
    {
        return __('Local runners');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('A machine of someone in the team, such as a laptop, that takes the reviews of the repositories that run on a machine of your own team. It clones with its own access and reviews with its own login at the AI provider, so no key of the team\'s is used. Add only machines of people whose reviews you would trust: what a machine sends back is posted as the review.');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => RunnerMachine::query()->with('user')->where('tenant_id', CurrentTenant::get()->getKey()))
            ->defaultSort('name')
            ->emptyStateHeading(__('No machine yet'))
            ->emptyStateDescription(__('Until a machine is added and asks for work, the reviews run on the fallback runner.'))
            ->columns([
                TextColumn::make('name')->label(__('Machine'))->searchable()->sortable(),
                TextColumn::make('user.name')->label(__('Of')),
                TextColumn::make('state')
                    ->label(__('State'))
                    ->state(fn (RunnerMachine $record): string => match (true) {
                        $record->last_seen_at === null => __('Never asked for work'),
                        $record->isThere() => __('Asking for work'),
                        default => __('Away'),
                    })
                    ->badge()
                    ->color(fn (RunnerMachine $record): string => $record->isThere() ? 'success' : 'gray'),
                TextColumn::make('last_seen_at')->label(__('Last seen'))->since()->placeholder('—'),
                TextColumn::make('reviews')
                    ->label(__('Reviews'))
                    ->state(fn (RunnerMachine $record): int => ReviewRun::query()->where('runner_machine_id', $record->getKey())->where('status', ReviewRun::STATUS_FINISHED)->count()),
            ])
            ->headerActions([
                Action::make('add')
                    ->label(__('Add a machine'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->schema([
                        TextInput::make('name')->label(__('Name'))->required()->maxLength(100)->placeholder(__('Robin\'s laptop')),
                        Select::make('user_id')
                            ->label(__('Whose machine it is'))
                            ->options(fn (): array => CurrentTenant::get()->users()->orderBy('name')->pluck('users.name', 'users.id')->all())
                            ->default(fn (): int|string|null => auth()->id())
                            ->required()
                            ->helperText(__('Shown with every review the machine does.')),
                    ])
                    ->action(function (array $data): void {
                        $tenant = CurrentTenant::get();
                        $user = $tenant->users()->whereKey($data['user_id'])->first();

                        if (! $user instanceof User) {
                            Notification::make()->title(__('That person is not in the team'))->danger()->send();

                            return;
                        }

                        [, $token] = RunnerMachine::register($tenant, $user, (string) $data['name']);

                        $url = rtrim((string) config('app.url'), '/');

                        Notification::make()
                            ->title(__('The machine is added'))
                            // Shown as HTML, which a notification's body is: the texts are escaped here.
                            ->body(e(__('Its token, shown this once. On the machine, run:')).'<br><code>review-runner connect '.e($url).' '.e($token).'</code>'
                                .'<br><br>'.e(__('Or, for the runner in a container (docker/runner), put in runner.env:'))
                                .'<br><code>REVIEW_CENTRAL_URL='.e($url).'<br>REVIEW_CENTRAL_TOKEN='.e($token).'</code>'
                                // Inside the container a loopback address is the container, not this server.
                                .(self::loopback($url) ? '<br>'.e(__('This address is the container itself there: put one in REVIEW_CENTRAL_URL that the container reaches, such as the host\'s name or http://host.docker.internal with its port.')) : ''))
                            ->success()
                            ->persistent()
                            ->send();
                    }),
            ])
            ->recordActions([
                Action::make('remove')
                    ->label(__('Remove'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(fn (RunnerMachine $record): string => __(':name gets no more reviews, and one it is working on is not filed. The reviews it did stay.', ['name' => $record->name]))
                    ->action(function (RunnerMachine $record): void {
                        $record->delete();
                        Notification::make()->title(__(':name is removed', ['name' => $record->name]))->success()->send();
                    }),
            ]);
    }

    /**
     * Whether the server's address points at the machine it is read on: localhost,
     * or a loopback IP. In the runner's container that is the container.
     */
    public static function loopback(string $url): bool
    {
        $host = trim(strtolower((string) parse_url($url, PHP_URL_HOST)), '[]');

        return $host === 'localhost' || str_ends_with($host, '.localhost')
            || $host === '::1' || preg_match('/^127\.\d+\.\d+\.\d+$/', $host) === 1;
    }
}
