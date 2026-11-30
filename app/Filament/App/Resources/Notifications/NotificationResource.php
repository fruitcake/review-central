<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Notifications;

use App\Enums\ConnectionKind;
use App\Exceptions\ConnectionFailed;
use App\Filament\App\Resources\Connections\ConnectionResource;
use App\Filament\App\Resources\Notifications\Pages\ManageNotifications;
use App\Models\Connection;
use App\Services\SecurityDigest;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Throwable;

/**
 * Where a tenant is told what needs it, such as a Slack channel the daily
 * security overview is posted in.
 */
class NotificationResource extends ConnectionResource
{
    protected static ?ConnectionKind $kind = ConnectionKind::Notifications;

    protected static ?string $slug = 'notifications';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static ?int $navigationSort = 30;

    public static function getNavigationLabel(): string
    {
        return __('Notifications');
    }

    public static function getModelLabel(): string
    {
        return __('notification channel');
    }

    public static function getPluralModelLabel(): string
    {
        return __('notification channels');
    }

    /**
     * Posts the overview as it stands, also with nothing new in it: to see that the
     * app and the channel work, and what tomorrow's will look like. The next one
     * tells what changed since this one.
     */
    protected static function extraActions(): array
    {
        return [
            Action::make('sendSecurityDigest')
                ->label(__('Post the security overview now'))
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->visible(fn (Connection $record): bool => SecurityDigest::wanted($record))
                ->action(function (Connection $record, SecurityDigest $digest): void {
                    try {
                        $digest->send($record, always: true);
                    } catch (ConnectionFailed $exception) {
                        Notification::make()->title(__('The overview was not taken'))->body($exception->getMessage())->danger()->persistent()->send();

                        return;
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->title(__('The overview was not taken'))->body(__('The service did not answer. Try again in a moment.'))->danger()->send();

                        return;
                    }

                    Notification::make()->title(__('The overview was posted'))->success()->send();
                }),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageNotifications::route('/'),
        ];
    }
}
