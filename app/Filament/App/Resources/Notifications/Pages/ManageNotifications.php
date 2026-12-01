<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Notifications\Pages;

use App\Filament\App\Resources\Connections\Pages\ManageConnections;
use App\Filament\App\Resources\Notifications\NotificationResource;

class ManageNotifications extends ManageConnections
{
    protected static string $resource = NotificationResource::class;
}
