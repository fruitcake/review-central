<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\Tools\ReviewTool;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Laravel\Mcp\Request;

/**
 * A tool of the admin server: reads across every tenant, for a platform admin
 * improving the reviews. The route lets no one else in.
 */
abstract class AdminTool extends ReviewTool
{
    /**
     * The filters every analysis takes, read from the request.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    protected function filters(Request $request): array
    {
        $validated = $request->validate([
            'since' => ['nullable', 'string', 'max:100'],
            'until' => ['nullable', 'string', 'max:100'],
            'tenant' => ['nullable', 'string', 'max:255'],
            'repository' => ['nullable', 'string', 'max:500'],
            'agent' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:200'],
            'effort' => ['nullable', 'string', 'max:50'],
            'provider' => ['nullable', 'string', 'max:100'],
            'include_custom' => ['nullable', 'boolean'],
        ]);

        return [
            ...array_filter($validated, fn (mixed $value): bool => $value !== null),
            'since' => $this->time($validated['since'] ?? null, 'since'),
            // A day alone means up to and including that day.
            'until' => preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) ($validated['until'] ?? ''))) === 1
                ? $this->time($validated['until'], 'until')?->addDay()->startOfDay()
                : $this->time($validated['until'] ?? null, 'until'),
        ];
    }

    /**
     * @throws InvalidArgumentException
     */
    protected function time(?string $value, string $field): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            $time = Carbon::parse($value);
            // A day that does not exist, such as 30 February, parses into the next month with a warning.
            $errors = Carbon::getLastErrors();
        } catch (InvalidFormatException) {
            $time = null;
            $errors = false;
        }

        if ($time === null || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidArgumentException("`{$field}` is not a time: give a date such as 2026-12-01, a time, or something like \"30 days ago\".");
        }

        return $time->utc();
    }

    /**
     * @return array<string, Type>
     */
    protected function filterSchema(JsonSchema $schema): array
    {
        return [
            'since' => $schema->string()->description('From when: a date, a time, or something like "30 days ago". 30 days before `until` by default; at most 366 days.'),
            'until' => $schema->string()->description('Until when, the same way; a date alone includes that day. Now by default.'),
            'tenant' => $schema->string()->description('Only this tenant, by its slug.'),
            'repository' => $schema->string()->description('Only this repository, as workspace/slug, or as workspace/slug#id (as the results name it) when two share the name. Removed repositories too.'),
            'agent' => $schema->string()->description('Only this reviewer, such as claude-code or codex-cli.'),
            'model' => $schema->string()->description('Only this model, as runs record it.'),
            'effort' => $schema->string()->description('Only this effort.'),
            'provider' => $schema->string()->description('Only this provider, such as anthropic or openai.'),
            'include_custom' => $schema->boolean()->description('Also trials and security reviews of their own, which are left out by default.'),
        ];
    }

    protected function limit(Request $request, int $default = 50): int
    {
        $limit = $request->get('limit');

        return is_numeric($limit) ? max(1, min(200, (int) $limit)) : $default;
    }
}
