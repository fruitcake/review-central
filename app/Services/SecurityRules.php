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
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\VersionParser;
use Illuminate\Support\Facades\File;
use stdClass;
use UnexpectedValueException;

/**
 * What every repository of a team has to set in its own configuration, as the
 * team's admins chose: Composer's policies in composer.json (`config.policy`),
 * such as a cooldown before a new version is installed, and the malware and
 * advisory blocking it has on unless a repository turns it off, and the PHP
 * version Composer resolves for (`config.platform.php`), so it does not go by
 * whichever PHP runs it.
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

    /** Composer resolves for the PHP version composer.json names, not for the one that runs it. */
    public const PLATFORM = 'platform';

    /** Not set at all. */
    public const MISSING = 'missing';

    /** Set, but shorter than the rule. */
    public const SHORT = 'short';

    /** Turned off. */
    public const OFF = 'off';

    /** Set to something Composer would not read. */
    public const UNREADABLE = 'unreadable';

    protected const SECONDS = ['second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800];

    /** The PHP versions a platform version is picked from, lowest first. */
    protected const PHP_MINORS = ['5.3', '5.4', '5.5', '5.6', '7.0', '7.1', '7.2', '7.3', '7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6', '8.7', '8.8', '8.9', '9.0', '9.1', '9.2'];

    public function __construct(protected Checkout $checkout) {}

    /**
     * The team's rules, with what is not chosen left off.
     *
     * @return array{cooldown_days: int|null, malware: bool, advisories: bool, platform_php: bool}
     */
    public static function of(Tenant $tenant): array
    {
        $rules = $tenant->security_rules ?? [];
        $days = $rules['cooldown_days'] ?? null;

        return [
            'cooldown_days' => is_numeric($days) && (int) $days > 0 ? (int) $days : null,
            'malware' => (bool) ($rules['malware'] ?? false),
            'advisories' => (bool) ($rules['advisories'] ?? false),
            'platform_php' => (bool) ($rules['platform_php'] ?? false),
        ];
    }

    /**
     * Whether the team has any rule at all.
     */
    public static function any(Tenant $tenant): bool
    {
        $rules = self::of($tenant);

        return $rules['cooldown_days'] !== null || $rules['malware'] || $rules['advisories'] || $rules['platform_php'];
    }

    /**
     * What the rules are now, as kept beside a check's result: a result of other
     * rules says nothing of these.
     */
    public static function version(Tenant $tenant): string
    {
        $rules = self::of($tenant);

        // A rule added later counts once it is chosen, so the results of the rules before it stay current.
        if (! $rules['platform_php']) {
            unset($rules['platform_php']);
        }

        return md5((string) json_encode($rules));
    }

    /**
     * Whether what was last found was found for the team's rules as they are now.
     */
    public static function current(Repository $repository): bool
    {
        return $repository->security_rules_checked_at !== null
            && $repository->security_rules_checked_for === self::version($repository->tenant);
    }

    /**
     * What a composer.json does not set of the rules, each with how it falls short.
     *
     * @param  array{cooldown_days: int|null, malware: bool, advisories: bool, platform_php: bool}  $rules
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
                $seconds === false => self::UNREADABLE,
                $seconds === null => self::MISSING,
                $seconds < $rules['cooldown_days'] * self::SECONDS['day'] => self::SHORT,
                default => null,
            };

            if ($state !== null) {
                $violations[] = ['rule' => self::COOLDOWN, 'state' => $state] + (is_scalar($period) && $period !== '' ? ['period' => (string) $period] : []);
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

        if ($rules['platform_php']) {
            $platform = $config['platform'] ?? null;
            $php = is_array($platform) ? ($platform['php'] ?? null) : null;

            if (! is_array($platform) || ! array_key_exists('php', $platform)) {
                $violations[] = ['rule' => self::PLATFORM, 'state' => self::MISSING];
            } elseif (! is_string($php) || ! self::isVersion($php)) {
                // A constraint such as ^8.4 is no version: Composer refuses it.
                $violations[] = ['rule' => self::PLATFORM, 'state' => self::UNREADABLE];
            }
        }

        return $violations;
    }

    /**
     * Whether Composer reads the value as one version, as config.platform must be.
     */
    protected static function isVersion(string $value): bool
    {
        try {
            (new VersionParser)->normalize($value);

            return true;
        } catch (UnexpectedValueException) {
            return false;
        }
    }

    /**
     * The PHP version to set as the platform: the lowest that composer.json and
     * every package in composer.lock accept, so the packages it has stay as they
     * are. Null where neither says, or where no PHP version fits them all.
     */
    public static function platformVersion(string $json, ?string $lock): ?string
    {
        $composer = json_decode($json, true);
        $locked = $lock === null ? null : json_decode($lock, true);
        // The project's own, with what it needs for development, and every locked package's.
        $packages = [is_array($composer) ? $composer : []];

        foreach (['packages', 'packages-dev'] as $section) {
            foreach (is_array($locked[$section] ?? null) ? $locked[$section] : [] as $package) {
                if (is_array($package)) {
                    $packages[] = $package;
                }
            }
        }

        $constraints = [];
        $conflicts = [];

        foreach ($packages as $index => $package) {
            foreach ($index === 0 ? ['require', 'require-dev'] : ['require'] as $link) {
                if (is_string($package[$link]['php'] ?? null)) {
                    $constraints[] = $package[$link]['php'];
                }
            }

            // self.version is the declaring package's own version, as Composer reads it;
            // one without a version conflicts with nothing that can be told.
            $conflict = $package['conflict']['php'] ?? null;

            if (is_string($conflict) && str_contains($conflict, 'self.version')) {
                $conflict = is_string($package['version'] ?? null) ? str_replace('self.version', $package['version'], $conflict) : null;
            }

            if (is_string($conflict)) {
                $conflicts[] = $conflict;
            }
        }

        if ($constraints === []) {
            return null;
        }

        $parser = new VersionParser;

        try {
            $parsed = array_map(fn (string $constraint) => $parser->parseConstraints($constraint), array_values(array_unique($constraints)));
            $conflicting = array_map(fn (string $constraint) => $parser->parseConstraints($constraint), array_values(array_unique($conflicts)));

            foreach (self::PHP_MINORS as $minor) {
                for ($patch = 0; $patch < 100; $patch++) {
                    $version = new Constraint('==', $parser->normalize("{$minor}.{$patch}"));

                    if (collect($parsed)->every(fn ($constraint): bool => $constraint->matches($version))
                        && ! collect($conflicting)->contains(fn ($constraint): bool => $constraint->matches($version))) {
                        return $patch === 0 ? $minor : "{$minor}.{$patch}";
                    }
                }
            }
        } catch (UnexpectedValueException) {
            return null;
        }

        return null;
    }

    /**
     * A cooldown period in seconds, read as Composer 2.11 reads it: a number of
     * seconds, also as a string of digits, or a number and a lowercase unit.
     *
     * @return int|false|null null for none, false for one Composer refuses
     */
    public static function seconds(mixed $period): int|false|null
    {
        if ($period === null || $period === '' || $period === 0 || $period === '0') {
            return null;
        }

        if (is_int($period)) {
            return $period >= 0 ? $period : false;
        }

        if (! is_string($period)) {
            return false;
        }

        if (preg_match('/^\d+$/D', $period) === 1) {
            return (int) $period;
        }

        if (preg_match('/^(\d+)\s*(second|minute|hour|day|week)s?$/D', $period, $match) !== 1) {
            return false;
        }

        return (int) $match[1] * self::SECONDS[$match[2]];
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
            [self::PLATFORM, self::MISSING] => __('composer.json does not name the PHP version Composer resolves for (config.platform.php): Composer goes by whichever PHP runs it.'),
            [self::PLATFORM, self::UNREADABLE] => __('config.platform.php in composer.json is not a version.'),
            ['composer', self::UNREADABLE] => __('composer.json on the main branch is not a JSON object.'),
            default => __('A security rule is not met.'),
        };
    }

    /**
     * Reads composer.json on the repository's main branch and keeps what it does
     * not set of the team's rules, with the rules it was checked against. A
     * repository without composer.json has nothing to set; one of a team without
     * rules has nothing kept.
     *
     * @return list<array{rule: string, state: string, period?: string}>|null null when the host would not show the file: what was found before stays
     */
    public function check(Repository $repository): ?array
    {
        $tenant = $repository->tenant;

        if (! self::any($tenant)) {
            $repository->forceFill(['security_rule_violations' => null, 'security_rules_checked_at' => null, 'security_rules_checked_for' => null])->save();

            return [];
        }

        // The rules as they are before the host is asked: a change while it answers is checked again after.
        $rules = self::of($tenant);
        $version = self::version($tenant);
        $json = $repository->sourceControl()->fileOnMainBranch('composer.json');

        if ($json === null) {
            return null;
        }

        $violations = $json === false ? [] : self::evaluate($rules, $json);

        $repository->forceFill([
            'security_rule_violations' => $violations === [] ? null : $violations,
            'security_rules_checked_at' => now(),
            'security_rules_checked_for' => $version,
        ])->save();

        return $violations;
    }

    /**
     * What composer.json does not set of the rules; one that is not a JSON
     * object, as Composer requires, sets none of them.
     *
     * @param  array{cooldown_days: int|null, malware: bool, advisories: bool, platform_php: bool}  $rules
     * @return list<array{rule: string, state: string, period?: string}>
     */
    protected static function evaluate(array $rules, string $json): array
    {
        $composer = json_decode($json, true);

        return json_decode($json) instanceof stdClass && is_array($composer)
            ? self::violations($rules, $composer)
            : [['rule' => 'composer', 'state' => self::UNREADABLE]];
    }

    /**
     * composer.json as it is with the rules set, its own indentation and the rest
     * of it kept; null where it is not a JSON object, or where writing it again
     * would change anything else in it, such as a number too large for PHP.
     *
     * A policy the team does not ask for stays as it was: one that `"policy":
     * false` turned off is turned off by name. A cooldown that is long enough
     * keeps its period, and advisory blocking that the old `audit` setting turned
     * off is turned on there, so the exceptions listed beside it still count.
     * The platform's PHP version is set to $platform; with none, it is not set.
     *
     * @param  array{cooldown_days: int|null, malware: bool, advisories: bool, platform_php: bool}  $rules
     */
    public static function fix(array $rules, string $json, ?string $platform = null): ?string
    {
        $composer = json_decode($json);
        $assoc = json_decode($json, true);

        if (! $composer instanceof stdClass || ! is_array($assoc)) {
            return null;
        }

        $violations = collect(self::violations($rules, $assoc))->keyBy('rule');
        $config = $composer->config ?? null;
        $config = $config instanceof stdClass ? $config : new stdClass;

        if ($violations->has(self::PLATFORM)) {
            if ($platform === null) {
                return null;
            }

            $platforms = $config->platform ?? null;
            $platforms = $platforms instanceof stdClass ? $platforms : new stdClass;
            $platforms->php = $platform;
            $config->platform = $platforms;
        }

        // The policies only where one falls short.
        if ($violations->except(self::PLATFORM)->isEmpty()) {
            $composer->config = $config;
            $fixed = self::encode($composer, $json);

            return self::onlyRules($json, $fixed, $violations->has(self::PLATFORM)) ? $fixed : null;
        }

        $policy = $config->policy ?? null;

        if ($policy === false) {
            // Each policy that was off stays off, but for those the team asks for.
            $policy = new stdClass;

            foreach (['advisories', 'malware', 'abandoned', 'cooldown'] as $name) {
                if (! in_array($name, [self::COOLDOWN, self::MALWARE, self::ADVISORIES], true) || ! $violations->has($name)) {
                    $policy->{$name} = false;
                }
            }

            $policy->{'ignore-unreachable'} = true;
        }

        $policy = $policy instanceof stdClass ? $policy : new stdClass;

        if ($violations->has(self::COOLDOWN)) {
            $cooldown = $policy->cooldown ?? null;
            $cooldown = $cooldown instanceof stdClass ? $cooldown : new stdClass;
            $seconds = self::seconds($cooldown->period ?? null);
            unset($cooldown->block);

            if (! is_int($seconds) || $seconds < $rules['cooldown_days'] * self::SECONDS['day']) {
                $cooldown->period = $rules['cooldown_days'] === 1 ? '1 day' : $rules['cooldown_days'].' days';
            }

            $policy->cooldown = $cooldown;
        }

        foreach ([self::MALWARE, self::ADVISORIES] as $rule) {
            if (! $violations->has($rule)) {
                continue;
            }

            $section = $policy->{$rule} ?? null;

            if ($section instanceof stdClass) {
                // Composer blocks by default.
                unset($section->block);
            } else {
                unset($policy->{$rule});
            }

            // The old setting, read where the policy says nothing.
            $audit = $config->audit ?? null;

            if ($rule === self::ADVISORIES && $audit instanceof stdClass && ($audit->{'block-insecure'} ?? true) === false) {
                unset($audit->{'block-insecure'});
            }
        }

        $config->policy = $policy;
        $composer->config = $config;
        $fixed = self::encode($composer, $json);

        return self::onlyRules($json, $fixed, $violations->has(self::PLATFORM)) ? $fixed : null;
    }

    /**
     * Whether the two composer.json differ in nothing but what the rules set,
     * read with every number as it is written: the PHP version only where the
     * repair sets it, and what is no object as it is.
     */
    protected static function onlyRules(string $before, string $after, bool $platform): bool
    {
        $strip = function (string $json) use ($platform): mixed {
            $decoded = json_decode($json, true, 512, JSON_BIGINT_AS_STRING);

            if (is_array($decoded) && is_array($decoded['config'] ?? null)) {
                unset($decoded['config']['policy']);

                if (is_array($decoded['config']['audit'] ?? null)) {
                    unset($decoded['config']['audit']['block-insecure']);
                }

                if ($platform && is_array($decoded['config']['platform'] ?? null)) {
                    unset($decoded['config']['platform']['php']);

                    if ($decoded['config']['platform'] === []) {
                        unset($decoded['config']['platform']);
                    }
                }

                // What only held those, such as the config the policies were added to.
                if (($decoded['config']['audit'] ?? null) === []) {
                    unset($decoded['config']['audit']);
                }

                if ($decoded['config'] === []) {
                    unset($decoded['config']);
                }
            }

            return $decoded;
        };

        return $strip($before) === $strip($after);
    }

    /**
     * Encodes composer.json or composer.lock as Composer writes it, at the indentation the file had.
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
     * The content-hash Composer keeps in composer.lock for a composer.json, as
     * Composer 2.11 works it out (Locker::getContentHash()), or as older versions
     * did, without the policies.
     */
    public static function contentHash(string $json, bool $policies = true): ?string
    {
        $content = json_decode($json, true);

        if (! is_array($content)) {
            return null;
        }

        $relevant = array_intersect_key($content, array_flip([
            'name', 'version', 'require', 'require-dev', 'conflict', 'replace', 'provide',
            'minimum-stability', 'prefer-stable', 'repositories', 'extra',
        ]));

        if (isset($content['config']['platform'])) {
            $relevant['config']['platform'] = $content['config']['platform'];
        }

        if ($policies && isset($content['config']['policy'])) {
            $relevant['config']['policy'] = $content['config']['policy'];
        }

        ksort($relevant);

        return md5((string) json_encode($relevant, 0));
    }

    /**
     * composer.lock with the hash of the new composer.json, where it had the hash
     * of the old one; null where it did not, as it was out of date before.
     */
    public static function rehash(string $lock, string $before, string $after): ?string
    {
        // The lock file's own hash, not one a package keeps in its extra.
        $current = json_decode($lock, true)['content-hash'] ?? null;

        if (! is_string($current) || ! in_array($current, [self::contentHash($before), self::contentHash($before, false)], true)) {
            return null;
        }

        $at = self::rootMember($lock, 'content-hash');

        // Replaced where it is written, so the rest of the file stays as it is.
        if ($at === null || substr($lock, $at, 34) !== '"'.$current.'"') {
            return null;
        }

        return substr_replace($lock, '"'.self::contentHash($after).'"', $at, 34);
    }

    /**
     * composer.lock as Composer writes it for the new composer.json: the new hash
     * and, where the platform changed, the platform the lock file keeps for
     * `composer install` (`platform-overrides`). Null where the lock file was out
     * of date before, or is not written as Composer writes it, so writing it again
     * would change more than that.
     */
    public static function relock(string $lock, string $before, string $after): ?string
    {
        $platform = fn (string $json): mixed => json_decode($json, true)['config']['platform'] ?? null;

        if ($platform($before) === $platform($after)) {
            return self::rehash($lock, $before, $after);
        }

        $current = json_decode($lock, true)['content-hash'] ?? null;
        $data = json_decode($lock);

        // Rewritten only where it comes out as Composer wrote it, at its own indentation.
        if (! $data instanceof stdClass || ! is_string($current)
            || ! in_array($current, [self::contentHash($before), self::contentHash($before, false)], true)
            || self::encode($data, $lock) !== $lock) {
            return null;
        }

        // The manifest's platform alone, as Composer writes it: where the project
        // sets one, Composer's home config has none of its own.
        $overrides = json_decode($after)->config->platform ?? null;
        $overrides = $overrides instanceof stdClass ? $overrides : new stdClass;

        $relocked = new stdClass;

        // Where Composer keeps it: after the platform requirements, before the plugin API version.
        foreach (get_object_vars($data) as $key => $value) {
            if ($key === 'platform-overrides') {
                continue;
            }

            if ($key === 'plugin-api-version' && get_object_vars($overrides) !== []) {
                $relocked->{'platform-overrides'} = $overrides;
            }

            $relocked->{$key} = $key === 'content-hash' ? self::contentHash($after) : $value;
        }

        if (get_object_vars($overrides) !== [] && ! isset($relocked->{'platform-overrides'})) {
            $relocked->{'platform-overrides'} = $overrides;
        }

        return self::encode($relocked, $lock);
    }

    /**
     * Where the value of a member of the JSON document's root object starts, not
     * of a member of the same name deeper in it; null where the root has none.
     */
    protected static function rootMember(string $json, string $name): ?int
    {
        $depth = 0;
        $length = strlen($json);

        for ($i = 0; $i < $length; $i++) {
            $char = $json[$i];

            if ($char === '{' || $char === '[') {
                $depth++;
            } elseif ($char === '}' || $char === ']') {
                $depth--;
            } elseif ($char === '"') {
                // The whole string, with what it escapes.
                preg_match('/"(?:[^"\\\\]|\\\\.)*"/As', $json, $string, 0, $i);
                $end = $i + strlen($string[0] ?? '"');

                // A key of the root object: what follows it is a colon.
                if ($depth === 1 && json_decode($string[0] ?? '') === $name && preg_match('/\s*:\s*/A', $json, $colon, 0, $end) === 1) {
                    return $end + strlen($colon[0]);
                }

                $i = $end - 1;
            }
        }

        return null;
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
            throw new ActionRefused(__('This connection opens no pull request: it only reads, or its host has none.'));
        }

        /** @var SourceControl&OpensPullRequests $host */
        $main = $host->getRepository()['mainbranch']['name'] ?? null;

        if (! is_string($main) || $main === '') {
            throw new ActionRefused(__('The repository\'s main branch could not be read from its host.'));
        }

        $branch = (string) config('review.security_rules.branch');

        // The branch is pushed over: never the main branch itself.
        if ($branch === $main) {
            throw new ActionRefused(__('The branch for the security rules (:branch) is the repository\'s main branch. Set REVIEW_SECURITY_RULES_BRANCH to a branch of its own.', ['branch' => $branch]));
        }

        $rules = self::of($repository->tenant);
        $directory = rtrim((string) config('review.container.work_directory'), '/')."/{$repository->getKey()}-security-rules";
        $title = 'Set the team\'s Composer security rules';
        $lock = null;

        try {
            File::deleteDirectory($directory);
            File::ensureDirectoryExists($directory, 0700);
            $clone = "{$directory}/clone";
            $this->checkout->clone($repository, $main, null, $clone);

            $path = "{$clone}/composer.json";
            $before = is_file($path) && ! is_link($path) ? (string) file_get_contents($path) : null;

            if ($before === null || ! json_decode($before) instanceof stdClass) {
                throw new ActionRefused(__('The main branch has no composer.json that can be read.'));
            }

            $violations = collect(self::evaluate($rules, $before));

            if ($violations->isEmpty()) {
                $repository->forceFill(['security_rule_violations' => null, 'security_rules_checked_at' => now(), 'security_rules_checked_for' => self::version($repository->tenant)])->save();

                throw new ActionRefused(__('composer.json on the main branch already sets every rule of the team.'));
            }

            $lockPath = "{$clone}/composer.lock";
            $lockBefore = is_file($lockPath) && ! is_link($lockPath) ? (string) file_get_contents($lockPath) : null;
            $platform = $violations->contains('rule', self::PLATFORM) ? self::platformVersion($before, $lockBefore) : null;

            if ($platform === null && $violations->contains('rule', self::PLATFORM)) {
                throw new ActionRefused(__('No PHP version could be worked out that composer.json and every package in composer.lock accept. Set config.platform.php by hand.'));
            }

            $after = self::fix($rules, $before, $platform);

            if ($after === null) {
                throw new ActionRefused(__('composer.json cannot be written again without changing more than its policies, for instance a number too large to keep exactly. Set the rules in it by hand.'));
            }

            File::put($path, $after);

            // Composer counts the platform in the lock file's hash, and 2.11 the policies;
            // `composer install` takes the platform from the lock file.
            $lock = $lockBefore === null ? null : self::relock($lockBefore, $before, $after);

            if ($lock !== null) {
                File::put($lockPath, $lock);
            }

            // The lock file only where it got the new hash: one the repository does not have is not named.
            $this->checkout->pushTracked($repository, $clone, $branch, $lock === null ? ['composer.json'] : ['composer.json', 'composer.lock'], $title);
        } catch (CheckoutFailed $exception) {
            // What git said is kept in the log; the panel says what to do about it.
            report($exception);

            throw new ActionRefused(__('The branch :branch could not be pushed. The connection\'s token needs write access to the repository\'s contents.', ['branch' => $branch]), previous: $exception);
        } finally {
            File::deleteDirectory($directory);
        }

        $description = $this->description($rules, $lock !== null, $platform);
        $open = $host->findOpenPullRequestFromBranch($branch);

        if ($open !== null) {
            $id = (int) $open['id'];
            $answer = $host->updatePullRequestDescription((string) $id, $title, $description);

            if (! $answer->successful()) {
                throw new ActionRefused(__('The branch was pushed, but the host refused the new title and description of pull request #:number (:answer).', ['number' => $id, 'answer' => $answer->describe()]));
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
     * @param  array{cooldown_days: int|null, malware: bool, advisories: bool, platform_php: bool}  $rules
     */
    protected function description(array $rules, bool $rehashed, ?string $platform): string
    {
        $lines = ['This sets the team\'s security rules in `composer.json`, under `config`:', ''];

        if ($rules['cooldown_days'] !== null) {
            $lines[] = '- **Cooldown** of at least '.($rules['cooldown_days'] === 1 ? '1 day' : $rules['cooldown_days'].' days').': `composer update` and `composer require` take a new version only once it is out that long, so a release that is pulled again within that time, as a hijacked one often is, never gets in. It needs Composer 2.11 or later; an older Composer leaves it unread.';
        }

        if ($rules['malware']) {
            $lines[] = '- **Malware blocking** on: Composer keeps versions flagged as malware out, and fails an install of one.';
        }

        if ($rules['advisories']) {
            $lines[] = '- **Advisory blocking** on: Composer keeps versions with a security advisory out of an update. Exceptions listed under `audit` still count.';
        }

        if ($platform !== null) {
            $lines[] = "- **PHP version** `{$platform}` in `platform.php`: Composer resolves for that version, not for whichever PHP runs it, so an update on a machine with an older or newer PHP picks the same packages. It is the lowest version that `composer.json` and every package in `composer.lock` accept; raise it to what production runs.";
        }

        $lock = $rehashed
            ? '`composer.lock` gets the new content-hash, as Composer counts these settings in it'.($platform === null ? '' : ', and the PHP version under `platform-overrides`, which `composer install` reads').', as `composer update --lock` would write it; no package changes.'
            : '`composer.lock` is left as it is; where the repository has one, `composer update --lock` on this branch brings it up to date.';

        return implode("\n", [...$lines, '', 'Policies the team does not ask for stay as they were, and nothing else in `composer.json` changes. '.$lock, '', '---', 'Opened by Review Central for the team\'s security rules.']);
    }
}
