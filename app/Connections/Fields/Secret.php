<?php

declare(strict_types=1);

namespace App\Connections\Fields;

use App\Models\Connection;
use Filament\Forms\Components\TextInput;

/**
 * A credential field: asked for when the connection is made, and never shown
 * again. Left empty on an edit, the stored value stays.
 */
class Secret
{
    /** The fewest characters of a key that its masked form leaves out. */
    public const HIDDEN = 12;

    public static function make(string $name): TextInput
    {
        return TextInput::make($name)
            ->password()
            ->revealable()
            ->autocomplete('off')
            ->required(fn (string $operation): bool => $operation === 'create')
            // On an edit, which key is stored, as the service itself shows it.
            ->placeholder(function (string $operation, mixed $record) use ($name): ?string {
                if ($operation !== 'edit') {
                    return null;
                }

                $masked = $record instanceof Connection ? self::masked($record->credentials[$name] ?? null) : null;

                return $masked === null ? __('Unchanged') : __('Unchanged: :key', ['key' => $masked]);
            })
            ->dehydrated(fn (?string $state): bool => filled($state));
    }

    /**
     * A stored key as its service shows it in its list of keys: the part that
     * says what kind of key it is, then its last four characters, as
     * "sk-ant-api03-1C3...cwAA" or "sk-...WfMA". Enough to tell keys apart,
     * too little to use one.
     */
    public static function masked(mixed $value): ?string
    {
        if (! is_string($value) || ($value = trim($value)) === '') {
            return null;
        }

        $last = mb_substr($value, -4);

        // Anthropic: its kind of key, and the first three characters of the key itself.
        // OpenAI ("sk-"), GitHub ("ghp_"), Slack ("xoxb-") and the like: the prefix alone.
        $first = match (true) {
            preg_match('/^sk-ant-[a-z]+\d*-/', $value, $kind) === 1 => mb_substr($value, 0, mb_strlen($kind[0]) + 3),
            preg_match('/^[A-Za-z]{2,4}[-_]/', $value, $kind) === 1 => $kind[0],
            default => '',
        };

        // What is shown leaves enough of the key unseen, else nothing of it is shown;
        // counted in characters, as a password may hold more than ASCII.
        if (mb_strlen($value) - mb_strlen($first) - mb_strlen($last) < self::HIDDEN) {
            return '••••';
        }

        return $first.'...'.$last;
    }
}
