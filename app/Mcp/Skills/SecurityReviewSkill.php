<?php

declare(strict_types=1);

namespace App\Mcp\Skills;

use App\Services\ReviewInstructions;
use Illuminate\Support\Facades\File;

/**
 * Review Central's security review of a Laravel application as an agent skill,
 * for a developer to run in their own session. Its method and the Laravel guide
 * are the texts a security review of a branch reads: the method as this
 * installation keeps it, the guide as this release ships it. So the skill says
 * what the review says on the day it is loaded.
 */
class SecurityReviewSkill
{
    public const NAME = 'laravel-security-review';

    /**
     * What the skill's SKILL.md opens with, and what a client compares it to.
     *
     * @return array{name: string, description: string, argument-hint: string}
     */
    public function frontmatter(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'Security review of a Laravel application, whole or one part of it (a directory, a feature, or a topic such as Livewire, webhooks or who can read whose records), the way Review Central\'s security review does it, with only findings that are reachable and verified, reported in the chat. Use when the user asks for a security review, audit or check of a Laravel codebase, or whether it is safe. Not for the changes on a branch: the pull request\'s review and fruitcake-review cover those.',
            'argument-hint' => '[scope: whole project, a directory, a feature or a topic]',
        ];
    }

    /**
     * The skill's files by their path in it, SKILL.md first.
     *
     * @return array<string, string>
     */
    public function files(): array
    {
        return [
            'SKILL.md' => $this->skillFile(),
            'references/security-prompt.md' => ReviewInstructions::base(ReviewInstructions::SECURITY) ?? (string) ReviewInstructions::shipped(ReviewInstructions::SECURITY),
            // As SecurityReview copies it into a run: the shipped guide, not a copy edited for pull requests.
            'references/stack-laravel.md' => (string) ReviewInstructions::shipped('stack-laravel'),
        ];
    }

    /**
     * The frontmatter as YAML whose values are JSON strings, which YAML reads as
     * double-quoted scalars: no value is retyped, whatever it holds.
     */
    protected function skillFile(): string
    {
        $frontmatter = collect($this->frontmatter())
            ->map(fn (string $value, string $key): string => $key.': '.json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
            ->implode("\n");

        return "---\n{$frontmatter}\n---\n\n".File::get(resource_path('review/security-skill/instructions.md'));
    }
}
