<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\AiProviders;

use App\Connections\Fields\Secret;
use App\Enums\ConnectionKind;
use App\Filament\App\Pages\ReviewDefaults;
use App\Filament\App\Resources\AiProviders\Pages\ManageAiProviders;
use App\Filament\App\Resources\Connections\ConnectionResource;
use App\Models\Connection;
use App\Services\Connections;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\HtmlString;

/**
 * Whose AI a tenant's reviews run on: each provider's key. Which reviewer a pull
 * request gets, in which order, at which model, effort and monthly budget, are
 * under Review defaults.
 */
class AiProviderResource extends ConnectionResource
{
    protected static ?ConnectionKind $kind = ConnectionKind::Llm;

    protected static ?string $slug = 'ai-providers';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static ?int $navigationSort = 29;

    public static function getNavigationLabel(): string
    {
        return __('AI providers');
    }

    public static function getModelLabel(): string
    {
        return __('AI provider');
    }

    public static function getPluralModelLabel(): string
    {
        return __('AI providers');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                ...self::serviceFields(ConnectionKind::Llm),
                // Only the key here: which reviewer runs on it, and how, is the team's
                // review defaults', where the other choices of a review are.
                Text::make(fn (): HtmlString => new HtmlString(__('Which reviewer runs with this key, in which order, and at which model and effort is set under <a href=":url" class="underline">Review defaults</a>.', ['url' => e(ReviewDefaults::getUrl())])))
                    ->key('reviewersNote')
                    ->visible(fn (Get $get): bool => filled($get('driver'))),
            ])
            ->columns(1);
    }

    /**
     * Which key each provider has, as the service shows it, so it can be found
     * among the keys there.
     *
     * @return array<int, TextColumn>
     */
    protected static function extraColumns(): array
    {
        return [
            TextColumn::make('key')
                ->label(__('API key'))
                ->state(fn (Connection $record): ?string => Secret::masked($record->credentials['api_key'] ?? null))
                ->fontFamily('mono')
                ->placeholder('—'),
        ];
    }

    protected static function editAction(): EditAction
    {
        return EditAction::make()
            // Secrets are never sent back to the browser.
            ->mutateRecordDataUsing(fn (array $data): array => ['credentials' => []] + $data)
            ->using(function (Connection $record, array $data, Connections $connections): Connection {
                $record->fill(['name' => $data['name'] ?? $record->name, 'settings' => $data['settings'] ?? $record->settings]);
                $record->credentials = $connections->mergeCredentials($record, (array) ($data['credentials'] ?? []));
                $record->save();

                return $record;
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageAiProviders::route('/'),
        ];
    }
}
