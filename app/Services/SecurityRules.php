<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ActionRefused;
use App\Exceptions\CheckoutFailed;
use App\Models\Repository;
use App\Models\Tenant;
use App\Runners\Container\Checkout;
use App\SourceControl\OpensPullRequests;
use App\SourceControl\SourceControl;
use Illuminate\Support\Facades\File;
use stdClass;

/**
 * What every repository of a team has to set in its own configuration, as the
 * team's admins chose: Composer's policies in composer.json (`config.policy`),
 * such as a cooldown before a new version is installed, and the malware and
 * advisory blocking it has on unless a repository turns it off.
 *
 * Checked every night on each repository's main branch, from composer.json as
 * the host shows it: nothing is run. What a repository does not set is listed on
 * its page, and someone can have a pull request opened that sets it.
 */
class SecurityRules
{
    /** Composer's cooldown: a version is installed once it is this many days out. */
    public const COOLDOWN = 'cooldown';

    /** Composer keeps versions flagged as malware out. */
    public const MALWARE = 'malware';

    /** Composer keeps versions with a security advisory out. */
    public const ADVISORIES = 'advisories';

    /** Not set at all. */
    public const MISSING = 'missing';

    /** Set, but shorter than the rule. */
    public const SHORT = 'short';

    /** Turned off. */
    public const OFF = 'off';

    /** Set to something Composer would not read. */
    public const UNREADABLE = 'unreadable';

    protected const SECONDS = ['second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800];

    public function __construct(protected Checkout $checkout) {}

    /**
     * The team's rules, with what is not chosen left off.
     *
     * @return array{cooldown_days: int|null, malware: bool, advisories: bool}
     */
    public static function of(Tenant $tenant): array
    {
        $rules = $tenant->security_rules ?? [];
        $days = $rules['cooldown_days'] ?? null;

        return [
            'cooldown_days' => is_numeric($days) && (int) $days > 0 ? (int) $days : null,
            'malware' => (bool) ($rules['malware'] ?? false),
            'advisories' => (bool) ($rules['advisories'] ?? false),
        ];
    }

    /**
     * Whether the team has any rule at all.
     */
    public static function any(Tenant $tenant): bool
    {
        $rules = self::of($tenant);

        return $rules['cooldown_days'] !== null || $rules['malware'] || $rules['advisories'];
    }

    /**
     * What a composer.json does not set of the rules, each with how it falls short.
     *
     * @param  array{cooldown_days: int|null, malware: bool, advisories: bool}  $rules
     * @param  array<mixed>  $composer  composer.json, decoded
     * @return list<array{rule: string, state: string, period?: string}>
     */
    public static function violations(array $rules, array $composer): array
    {
        $config = is_array($composer['config'] ?? null) ? $composer['config'] : [];
        // `"policy": false` turns every policy off.
        $policy = $config['policy'] ?? [];
        $violations = [];

        if ($rules['cooldown_days'] !== null) {
            $cooldown = $policy === false ? false : ($policy['cooldown'] ?? null);
            $period = is_array($cooldown) ? ($cooldown['period'] ?? null) : null;
            $seconds = self::seconds($period);

            $state = match (true) {
                $cooldown === false || (is_array($cooldown) && ($cooldown['block'] ?? true) === false) => self::OFF,
                $period === null => self::MISSING,
                $seconds === null => self::UNREADABLE,
                $seconds < $rules['cooldown_days'] * self::SECONDS['day'] => self::SHORT,
                default => null,
            };

            if ($state !== null) {
                $violations[] = ['rule' => self::COOLDOWN, 'state' => $state] + (is_scalar($period) ? ['period' => (string) $period] : []);
            }
        }

        foreach ([self::MALWARE, self::ADVISORIES] as $rule) {
            if (! $rules[$rule]) {
                continue;
            }

            $section = $policy === false ? false : ($policy[$rule] ?? null);
            // The old setting counts where the policy does not say.
            $legacy = $rule === self::ADVISORIES && $section === null && ($config['audit']['block-insecure'] ?? true) === false;

            if ($section === false || (is_array($section) && ($section['block'] ?? true) === false) || $legacy) {
                $violations[] = ['rule' => $rule, 'state' => self::OFF];
            }
        }

        return $violations;
    }

    /**
     * A cooldown period in seconds, as Composer reads it: a number of seconds, or
     * a number and a unit; null for none or one it would not read.
     */
    public static function seconds(mixed $period): ?int
    {
        if (is_int($period)) {
            return $period >= 0 ? $period : null;
        }

        if (! is_string($period) || preg_match('/^\s*(\d+)\s*(second|minute|hour|day|week)s?\s*$/i', $period, $match) !== 1) {
            return null;
        }

        return (int) $match[1] * self::SECONDS[strtolower($match[2])];
    }

    /**
     * What a violation says, for the repository's page.
     *
     * @param  array{rule: string, state: string, period?: string}  $violation
     */
    public static function describe(array $violation, Tenant $tenant): string
    {
        $days = self::of($tenant)['cooldown_days'] ?? 0;

        return match ([$violation['rule'], $violation['state']]) {
            [self::COOLDOWN, self::MISSING] => $days === 1
                ? __('Composer\'s cooldown is not set: a new version can be installed the day it is out, where the team asks for 1 day.')
                : __('Composer\'s cooldown is not set: a new version can be installed the day it is out, where the team asks for :count days.', ['count' => $days]),
            [self::COOLDOWN, self::SHORT] => $days === 1
                ? __('Composer\'s cooldown is :period, where the team asks for at least 1 day.', ['period' => $violation['period'] ?? ''])
                : __('Composer\'s cooldown is :period, where the team asks for at least :count days.', ['period' => $violation['period'] ?? '', 'count' => $days]),
            [self::COOLDOWN, self::UNREADABLE] => __('Composer\'s cooldown is set to :period, which Composer does not read as a period.', ['period' => $violation['period'] ?? '']),
            [self::COOLDOWN, self::OFF] => __('Composer\'s cooldown is turned off.'),
            [self::MALWARE, self::OFF] => __('Composer\'s blocking of versions flagged as malware is turned off.'),
            [self::ADVISORIES, self::OFF] => __('Composer\'s blocking of versions with a security advisory is turned off.'),
            ['composer', self::UNREADABLE] => __('composer.json on the main branch is not valid JSON.'),
            default => __('A security rule is not met.'),
        };
    }

    /**
     * Reads composer.json on the repository's main branch and keeps what it does
     * not set of the team's rules. A repository without composer.json has nothing
     * to set; one of a team without rules has nothing kept.
     *
     * @return list<array{rule: string, state: string, period?: string}>|null null when the host would not show the file: what was found before stays
     */
    public function check(Repository $repository): ?array
    {
        if (! self::any($repository->tenant)) {
            $repository->forceFill(['security_rule_violations' => null, 'security_rules_checked_at' => null])->save();

            return [];
        }

        $json = $repository->sourceControl()->fileOnMainBranch('composer.json');

        if ($json === null) {
            return null;
        }

        $composer = $json === false ? [] : json_decode($json, true);
        $violations = $json === false ? [] : (is_array($composer) ? self::violations(self::of($repository->tenant), $composer) : [['rule' => 'composer', 'state' => self::UNREADABLE]]);

        $repository->forceFill([
            'security_rule_violations' => $violations === [] ? null : $violations,
            'security_rules_checked_at' => now(),
        ])->save();

        return $violations;
    }

    /**
     * composer.json as it is with the rules set, its own indentation and the rest
     * of it kept; null where it is not a JSON object.
     *
     * @param  array{cooldown_days: int|null, malware: bool, advisories: bool}  $rules
     */
    public static function fix(array $rules, string $json): ?string
    {
        $composer = json_decode($json);

        if (! $composer instanceof stdClass) {
            return null;
        }

        $config = $composer->config ?? null;
        $config = $config instanceof stdClass ? $config : new stdClass;
        $policy = $config->policy ?? null;
        // `false` turned every policy off: the defaults come back, but for what was set before.
        $policy = $policy instanceof stdClass ? $policy : new stdClass;

        $assoc = json_decode($json, true);
        $violations = collect(self::violations($rules, is_array($assoc) ? $assoc : []))->pluck('rule')->all();

        if (in_array(self::COOLDOWN, $violations, true)) {
            $cooldown = $policy->cooldown ?? null;
            $cooldown = $cooldown instanceof stdClass ? $cooldown : new stdClass;
            unset($cooldown->block);
            $cooldown->period = $rules['cooldown_days'] === 1 ? '1 day' : $rules['cooldown_days'].' days';
            $policy->cooldown = $cooldown;
        }

        foreach ([self::MALWARE, self::ADVISORIES] as $rule) {
            if (! in_array($rule, $violations, true)) {
                continue;
            }

            $section = $policy->{$rule} ?? null;

            if ($section instanceof stdClass) {
                // Composer blocks by default.
                unset($section->block);
            } else {
                unset($policy->{$rule});
            }

            // The old setting turned it off where the policy said nothing: now it says.
            if ($rule === self::ADVISORIES && ! isset($policy->{$rule}) && ($config->audit->{'block-insecure'} ?? true) === false) {
                $policy->{$rule} = (object) ['block' => true];
            }
        }

        $config->policy = $policy;
        $composer->config = $config;

        return self::encode($composer, $json);
    }

    /**
     * Encodes composer.json as Composer writes it, at the indentation the file had.
     */
    protected static function encode(stdClass $composer, string $original): string
    {
        $encoded = json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $indent = preg_match('/^\{\s*\n([ \t]+)"/', $original, $match) === 1 ? $match[1] : '    ';

        if ($indent !== '    ') {
            $encoded = preg_replace_callback('/^((?:    )+)/m', fn (array $spaces): string => str_repeat($indent, intdiv(strlen($spaces[1]), 4)), (string) $encoded);
        }

        return $encoded."\n";
    }

    /**
     * Opens a pull request that sets the rules in composer.json on the main branch,
     * or brings the one opened before up to date.
     *
     * @return array{id: int, url: string}
     *
     * @throws ActionRefused when there is nothing to set, or no pull request can be opened
     */
    public function openPullRequest(Repository $repository): array
    {
        $host = $repository->sourceControl();

        if (! $host instanceof OpensPullRequests || ! $host->publishes()) {
            throw new ActionRefused('This connection opens no pull request: it only reads, or its host has none.');
        }

        /** @var SourceControl&OpensPullRequests $host */
        $main = $host->getRepository()['mainbranch']['name'] ?? null;

        if (! is_string($main) || $main === '') {
            throw new ActionRefused('The repository\'s main branch could not be read from its host.');
        }

        $rules = self::of($repository->tenant);
        $directory = rtrim((string) config('review.container.work_directory'), '/')."/{$repository->getKey()}-security-rules";
        $branch = (string) config('review.security_rules.branch');

        $title = 'Set the team\'s Composer security policies';

        try {
            File::deleteDirectory($directory);
            File::ensureDirectoryExists($directory, 0700);
            $clone = "{$directory}/clone";
            $this->checkout->clone($repository, $main, null, $clone);

            $path = "{$clone}/composer.json";
            $before = is_file($path) && ! is_link($path) ? (string) file_get_contents($path) : null;
            $decoded = $before === null ? null : json_decode($before, true);
            $after = $before === null ? null : self::fix($rules, $before);

            if ($after === null || ! is_array($decoded)) {
                throw new ActionRefused('The main branch has no composer.json that can be read.');
            }

            if (self::violations($rules, $decoded) === []) {
                $repository->forceFill(['security_rule_violations' => null, 'security_rules_checked_at' => now()])->save();

                throw new ActionRefused('composer.json on the main branch already sets every rule of the team.');
            }

            File::put($path, $after);
            $this->checkout->pushFile($repository, $clone, $branch, 'composer.json', $title);
        } catch (CheckoutFailed $exception) {
            throw new ActionRefused("The branch {$branch} could not be pushed. The connection's token needs write access to the repository's contents. ".$exception->getMessage(), previous: $exception);
        } finally {
            File::deleteDirectory($directory);
        }

        $description = $this->description($rules);
        $open = $host->findOpenPullRequestFromBranch($branch);

        if ($open !== null) {
            $id = (int) $open['id'];
            $answer = $host->updatePullRequestDescription((string) $id, $title, $description);

            if (! $answer->successful()) {
                throw new ActionRefused("The branch was pushed, but the host refused the new title and description of pull request #{$id} ({$answer->describe()}).");
            }

            $opened = ['id' => $id, 'url' => $host->pullRequestUrl($id)];
        } else {
            $opened = $host->openPullRequest($branch, $main, $title, $description, false);
        }

        $repository->forceFill(['security_rules_pull_request' => $opened['id']])->save();

        return $opened;
    }

    /**
     * What the pull request says: the rules it sets, and what they do.
     *
     * @param  array{cooldown_days: int|null, malware: bool, advisories: bool}  $rules
     */
    protected function description(array $rules): string
    {
        $lines = ['This sets the team\'s security rules in `composer.json`, under `config.policy`:', ''];

        if ($rules['cooldown_days'] !== null) {
            $lines[] = '- **Cooldown** of '.($rules['cooldown_days'] === 1 ? '1 day' : $rules['cooldown_days'].' days').': `composer update` and `composer require` take a new version only once it is out that long, so a release that is pulled again within that time, as a hijacked one often is, never gets in. It needs Composer 2.11 or later; an older Composer leaves it unread.';
        }

        if ($rules['malware']) {
            $lines[] = '- **Malware blocking** back on: Composer keeps versions flagged as malware out, and fails an install of one.';
        }

        if ($rules['advisories']) {
            $lines[] = '- **Advisory blocking** back on: Composer keeps versions with a security advisory out of an update.';
        }

        return implode("\n", [...$lines, '', 'Nothing else in `composer.json` changes, and `composer.lock` needs no update: its hash does not cover these settings.', '', '---', 'Opened by Review Central for the team\'s security rules.']);
    }
}
