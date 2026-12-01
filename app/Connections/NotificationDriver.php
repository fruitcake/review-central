<?php

declare(strict_types=1);

namespace App\Connections;

use App\Exceptions\ConnectionFailed;
use App\Models\Connection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * A place the team is told what needs it, such as a Slack channel: the daily
 * security overview is posted there.
 */
interface NotificationDriver extends ConnectionDriver
{
    /**
     * Posts a message: a plain text for the notification, and the message itself
     * as Slack's blocks, which a service without them can leave for the text.
     *
     * @param  list<array<string, mixed>>  $blocks
     *
     * @throws ConnectionFailed when the service refuses it, with what to do about it
     * @throws RequestException|ConnectionException when the service does not answer
     */
    public function post(Connection $connection, string $text, array $blocks): void;

    /**
     * The language its messages are written in; null for the installation's.
     */
    public function language(Connection $connection): ?string;
}
