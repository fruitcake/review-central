<?php

declare(strict_types=1);

namespace App\SourceControl;

use Illuminate\Http\Client\Response;

/**
 * What a host answered a write with: its status, and when it refused, its own
 * words for why, such as a description that is too long. A status alone does
 * not say what to change.
 */
final readonly class HostAnswer
{
    public function __construct(public int $status, public ?string $message = null) {}

    public static function from(Response $response): self
    {
        return new self($response->status(), $response->successful() ? null : self::message($response));
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * The refusal as one line: "HTTP 400: description: too long".
     */
    public function describe(): string
    {
        return 'HTTP '.$this->status.($this->message === null ? '' : ': '.$this->message);
    }

    /**
     * Bitbucket's error message with the fields it names, or GitHub's message
     * with the errors under it; otherwise the start of the body.
     */
    protected static function message(Response $response): ?string
    {
        $fields = collect((array) $response->json('error.fields'))
            ->map(fn (mixed $problems, int|string $field): string => $field.': '.implode(', ', array_filter((array) $problems, 'is_string')));
        $errors = collect((array) $response->json('errors'))
            ->map(fn (mixed $error): mixed => is_array($error) ? ($error['message'] ?? (isset($error['field'], $error['code']) ? "{$error['field']} {$error['code']}" : null)) : $error)
            ->filter(fn (mixed $error): bool => is_string($error) && $error !== '');

        $message = $response->json('error.message') ?? $response->json('message');
        $parts = collect([is_string($message) ? $message : null])->merge($fields)->merge($errors)->filter(fn (?string $part): bool => filled($part))->unique();

        $text = $parts->isNotEmpty() ? $parts->implode('; ') : trim(strip_tags($response->body()));

        return $text === '' ? null : mb_substr((string) preg_replace('/\s+/', ' ', $text), 0, 300);
    }
}
