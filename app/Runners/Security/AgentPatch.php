<?php

declare(strict_types=1);

namespace App\Runners\Security;

use App\Enums\ReviewProvider;
use App\Models\Repository;
use App\Services\ReviewCredentials;
use Composer\Semver\VersionParser;
use UnexpectedValueException;

/**
 * What a change Claude made in a sandbox may carry before the worker pushes it:
 * the security updates Claude makes and the fixes after a custom security audit
 * are checked by the same rules. Claude is started with the team's Anthropic
 * credentials alone, and its patch may not touch what the host runs with the
 * repository's secrets once the branch is pushed, nor links, submodules or the
 * CLI's settings.
 */
class AgentPatch
{
    /**
     * What a patch may not touch: what the host runs with the repository's
     * secrets once the branch is pushed, and the CLI's settings.
     */
    public const UNTOUCHABLE = '#^(\.github/|\.gitlab-ci\.yml$|\.gitlab/|bitbucket-pipelines\.yml$|\.circleci/|\.buildkite/|azure-pipelines\.yml$|Jenkinsfile$|\.claude/|\.review)#';

    /** The most of Claude's own words that go into a pull request. */
    public const TEXT_LENGTH = 10_000;

    public function __construct(protected ReviewCredentials $credentials) {}

    /**
     * What Claude Code is started with: the team's Anthropic credentials and
     * settings alone, not the other providers' keys. Null without them.
     *
     * @return array<string, string>|null
     */
    public function environment(Repository $repository): ?array
    {
        $environment = array_filter(
            $this->credentials->environment($repository->tenant, ReviewProvider::ClaudeCode->value),
            fn (string $name): bool => preg_match('/^(ANTHROPIC_[A-Z0-9_]+|CLAUDE_CODE_[A-Z0-9_]+)$/', $name) === 1,
            ARRAY_FILTER_USE_KEY,
        );

        return array_key_exists('ANTHROPIC_API_KEY', $environment) || array_key_exists('CLAUDE_CODE_OAUTH_TOKEN', $environment) ? $environment : null;
    }

    /**
     * Why a patch is not used, or null: one that touches what the host runs with
     * the repository's secrets once the branch is pushed, a link, a binary file,
     * a path git has to quote, that holds a credential Claude was started with,
     * or that leaves out the file it has to change.
     *
     * @param  array<string, string>  $environment
     */
    public function patchProblem(string $patch, array $environment, ?string $mustChange = null): ?string
    {
        foreach ($environment as $value) {
            if (strlen($value) >= 16 && str_contains($patch, $value)) {
                return 'it holds a credential it was started with.';
            }
        }

        if (preg_match('/^((new file mode|new mode|old mode|deleted file mode) 120000|index [0-9a-f]+\.\.[0-9a-f]+ 120000)$/m', $patch) === 1) {
            return 'it adds or changes a symbolic link.';
        }

        // Encoded, its contents cannot be read for a credential above: refused unread.
        if (preg_match('/^(GIT binary patch|Binary files .* differ)$/m', $patch) === 1) {
            return 'it changes a binary file, whose contents cannot be checked.';
        }

        $paths = [];

        foreach (preg_split('/\R/', $patch) ?: [] as $line) {
            if (str_starts_with($line, 'diff --git ')) {
                if (preg_match('#^diff --git a/(\S+) b/(\S+)$#', $line, $match) !== 1) {
                    return 'it changes a path that git has to quote.';
                }

                array_push($paths, $match[1], $match[2]);
            } elseif (preg_match('/^(rename|copy) (from|to) (.+)$/', $line, $match) === 1) {
                $paths[] = $match[3];
            }
        }

        if ($mustChange !== null && ! in_array($mustChange, $paths, true)) {
            return "it does not change {$mustChange}.";
        }

        foreach (array_unique($paths) as $path) {
            if (preg_match(self::UNTOUCHABLE, $path) === 1 || str_contains($path, '..')) {
                return "it changes {$path}, which only a person changes.";
            }
        }

        return null;
    }

    /**
     * Why what git staged from a patch is not used, or null: as for the patch
     * itself, read from the clone's own index.
     *
     * @param  list<array{old: string, new: string, path: string}>  $changes
     */
    public function stagedProblem(array $changes, ?string $mustChange = null): ?string
    {
        if ($mustChange !== null && ! in_array($mustChange, array_column($changes, 'path'), true)) {
            return "it does not change {$mustChange}.";
        }

        if ($changes === []) {
            return 'it changes nothing.';
        }

        foreach ($changes as ['old' => $old, 'new' => $new, 'path' => $path]) {
            if (preg_match(self::UNTOUCHABLE, $path) === 1) {
                return "it changes {$path}, which only a person changes.";
            }

            // A link, or another repository's commit.
            if (in_array('120000', [$old, $new], true) || in_array('160000', [$old, $new], true)) {
                return "it changes {$path}, which is a link or a submodule.";
            }
        }

        return null;
    }

    /**
     * Whether every package a lock file lists has its name and a version Composer
     * reads, in both of its lists: one without would read as no package at all.
     *
     * @param  array<mixed>  $locked
     */
    public function readsAsLock(array $locked): bool
    {
        foreach (['packages', 'packages-dev'] as $list) {
            if (! array_key_exists($list, $locked)) {
                continue;
            }

            if (! is_array($locked[$list])) {
                return false;
            }

            foreach ($locked[$list] as $package) {
                if (! is_array($package) || ! is_string($package['name'] ?? null) || ! is_string($package['version'] ?? null)) {
                    return false;
                }

                // A version Composer itself would read: one it cannot reads as no advisory at all.
                try {
                    (new VersionParser)->normalize($package['version']);
                } catch (UnexpectedValueException) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Claude's own words for a pull request: Markdown, without a mention that
     * notifies someone, HTML, or an image loaded from elsewhere.
     */
    public function text(string $text): string
    {
        $text = (string) preg_replace('/(?<![\w`])@(?=\w)/u', "@\u{200B}", mb_substr(trim($text), 0, self::TEXT_LENGTH));

        return str_replace(['<', '>', '!['], ['&lt;', '&gt;', '!\['], $text);
    }
}
