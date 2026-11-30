<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The security advisories a package's maintainers published on its own GitHub
 * repository, for the repositories this installation follows.
 *
 * Packagist learns of an advisory once GitHub has reviewed it into its advisory
 * database, which can take days after the maintainers published it with the
 * release that fixes it. Read from the repository itself, it is known the day
 * it is out. One request a repository covers every package it holds, as a
 * monorepo does, and what GitHub answered is kept for some hours, so a night's
 * audits ask once.
 */
class RepositoryAdvisories
{
    protected const API = 'https://api.github.com';

    /** The most pages of a hundred that are read of one repository. */
    protected const MAX_PAGES = 5;

    public function __construct(protected PlatformSettings $settings) {}

    /**
     * The advisories of every followed repository, by Composer package, in the
     * form Packagist gives its own.
     *
     * @return array<string, list<array<string, mixed>>>
     *
     * @throws RequestException|ConnectionException when GitHub does not answer: a finding that drops out for a night would read as resolved
     */
    public function all(): array
    {
        $advisories = [];

        foreach ($this->settings->advisoryRepositories() as $repository) {
            foreach ($this->of($repository) as $package => $found) {
                $advisories[$package] = [...($advisories[$package] ?? []), ...$found];
            }
        }

        return $advisories;
    }

    /**
     * Forgets what the followed repositories answered, so the next audit asks
     * them again: for a person who asks for a check now, and means now.
     */
    public function forget(): void
    {
        foreach ($this->settings->advisoryRepositories() as $repository) {
            Cache::forget('review.advisories.'.strtolower($repository));
        }
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     *
     * @throws RequestException|ConnectionException
     */
    public function of(string $repository): array
    {
        // Only an answer is kept: a failure is asked again the next time.
        return Cache::remember('review.advisories.'.strtolower($repository), (int) config('review.advisories.cache_minutes') * 60, function () use ($repository): array {
            $advisories = [];
            $url = self::API."/repos/{$repository}/security-advisories?state=published&per_page=100";

            for ($page = 0; $url !== null && $page < self::MAX_PAGES; $page++) {
                $response = Http::timeout(20)->connectTimeout(5)
                    ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'])
                    // Without a token GitHub answers sixty requests an hour for the whole installation.
                    ->when(filled(config('review.advisories.github_token')), fn ($request) => $request->withToken((string) config('review.advisories.github_token')))
                    ->get($url)
                    ->throw();

                foreach ((array) $response->json() as $advisory) {
                    foreach (is_array($advisory) ? self::forPackages($advisory) : [] as $package => $entry) {
                        $advisories[$package][] = $entry;
                    }
                }

                $url = preg_match('/<([^>]+)>;\s*rel="next"/', (string) $response->header('Link'), $next) === 1 && str_starts_with($next[1], self::API.'/') ? $next[1] : null;
            }

            return $advisories;
        });
    }

    /**
     * One advisory as an entry for each Composer package it names, with every
     * range of that package it affects as one constraint.
     *
     * @param  array<string, mixed>  $advisory
     * @return array<string, array<string, mixed>>
     */
    public static function forPackages(array $advisory): array
    {
        if (! is_string($advisory['ghsa_id'] ?? null) || filled($advisory['withdrawn_at'] ?? null)) {
            return [];
        }

        $ranges = [];

        foreach ((array) ($advisory['vulnerabilities'] ?? []) as $vulnerability) {
            $package = $vulnerability['package'] ?? null;
            $range = is_string($vulnerability['vulnerable_version_range'] ?? null) ? self::constraint($vulnerability['vulnerable_version_range']) : null;

            if (is_array($package) && ($package['ecosystem'] ?? null) === 'composer' && is_string($package['name'] ?? null) && $range !== null) {
                $ranges[strtolower($package['name'])][] = $range;
            }
        }

        $entries = [];

        foreach ($ranges as $package => $constraints) {
            $entries[$package] = [
                'advisoryId' => $advisory['ghsa_id'],
                'remoteId' => $advisory['ghsa_id'],
                'packageName' => $package,
                'title' => is_string($advisory['summary'] ?? null) && $advisory['summary'] !== '' ? $advisory['summary'] : $advisory['ghsa_id'],
                'cve' => is_string($advisory['cve_id'] ?? null) ? $advisory['cve_id'] : null,
                'link' => is_string($advisory['html_url'] ?? null) ? $advisory['html_url'] : null,
                'affectedVersions' => implode('|', array_unique($constraints)),
                'severity' => is_string($advisory['severity'] ?? null) ? $advisory['severity'] : null,
                'reportedAt' => is_string($advisory['published_at'] ?? null) ? $advisory['published_at'] : null,
            ];
        }

        return $entries;
    }

    /**
     * A range as GitHub writes one (">= 4.0.0, < 4.17.1", "= 1.2.3") as the
     * constraint Composer reads; null for one that names no version.
     */
    public static function constraint(string $range): ?string
    {
        $parts = [];

        foreach (explode(',', $range) as $part) {
            if (preg_match('/^\s*(>=|<=|>|<|=)?\s*([0-9A-Za-z][0-9A-Za-z.+_-]*)\s*$/', $part, $match) !== 1) {
                return null;
            }

            $parts[] = ($match[1] === '=' ? '' : $match[1]).$match[2];
        }

        return implode(',', $parts);
    }
}
