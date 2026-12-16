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

        // Too short to show any of it.
        if (strlen($value) < 16) {
            return '••••';
        }

        $last = substr($value, -4);

        // Anthropic: its kind of key, and the first three characters of the key itself.
        if (preg_match('/^sk-ant-[a-z]+\d*-/', $value, $kind) === 1) {
            return $kind[0].substr($value, strlen($kind[0]), 3).'...'.$last;
        }

        // OpenAI ("sk-"), GitHub ("ghp_"), Slack ("xoxb-") and the like: the prefix alone.
        if (preg_match('/^[A-Za-z]{2,4}[-_]/', $value, $kind) === 1) {
            return $kind[0].'...'.$last;
        }

        return '...'.$last;
    }
}
