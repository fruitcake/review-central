<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\SecurityAudits;

use App\Filament\App\Resources\SecurityAudits\Pages\ListSecurityAudits;
use App\Filament\App\Resources\SecurityAudits\Pages\ViewSecurityAudit;
use App\Filament\App\Resources\SecurityAudits\RelationManagers\RunsRelationManager;
use App\Filament\Concerns\ForTenantAdmins;
use App\Filament\LocalTime;
use App\Models\SecurityAudit;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Security audits a team's admins write themselves, for one issue such as a
 * CVE, and run on one repository or many: each run looks for that issue alone,
 * and a person can have Claude make a fix of what it found. The admins pay for
 * every run, so only they open this.
 */
class SecurityAuditResource extends Resource
{
    use ForTenantAdmins;

    protected static ?string $model = SecurityAudit::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldExclamation;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?int $navigationSort = 14;

    public static function getNavigationLabel(): string
    {
        return __('Security audits');
    }

    public static function getModelLabel(): string
    {
        return __('security audit');
    }

    public static function getPluralModelLabel(): string
    {
        return __('security audits');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')
                ->label(__('Title'))
                ->required()
                ->maxLength(200)
                ->placeholder(__('Such as the CVE and what it does')),
            Textarea::make('prompt')
                ->label(__('What to look for'))
                ->required()
                ->rows(16)
                ->maxLength(SecurityAudit::MAX_PROMPT)
                ->helperText(__('The issue in your own words: the CVE, the package and the versions with a fix (or that there is none yet), how it works, which code makes it exploitable and what protects against it, and a link to the advisory. The audit reads the repository for this issue alone, and says whether it is affected and whether a fix is needed now.')),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user')->withCount('reviewRuns'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('title')->label(__('Title'))->searchable()->wrap(),
                TextColumn::make('review_runs_count')->label(__('Runs')),
                TextColumn::make('user.name')->label(__('By'))->placeholder('—'),
                TextColumn::make('created_at')
                    ->label(__('Written'))
                    ->formatStateUsing(fn (SecurityAudit $record): string => LocalTime::of($record->created_at)->translatedFormat('j M Y, H:i')),
            ])
            ->recordActions([ViewAction::make()->label(__('Open'))->icon(null)]);
    }

    public static function getRelations(): array
    {
        return [RunsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSecurityAudits::route('/'),
            'view' => ViewSecurityAudit::route('/{record}'),
        ];
    }
}
