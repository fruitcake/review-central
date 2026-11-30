<?php

use App\Filament\Admin\Pages\Settings;
use App\Models\Repository;
use App\Models\User;
use App\Services\DependencyAudit;
use App\Services\PlatformSettings;
use App\Services\RepositoryAdvisories;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->repository = Repository::factory()->create(['slug' => 'shop']);

    /** An advisory as a repository on GitHub lists its own. */
    $this->published = fn (array $attributes = []): array => $attributes + [
        'ghsa_id' => 'GHSA-aaaa-bbbb-cccc', 'cve_id' => null, 'summary' => 'RichEditor input handling may allow JavaScript execution',
        'html_url' => 'https://github.com/acme/forms/security/advisories/GHSA-aaaa-bbbb-cccc', 'severity' => 'high',
        'published_at' => '2026-11-28T10:00:00Z', 'withdrawn_at' => null,
        'vulnerabilities' => [
            ['package' => ['ecosystem' => 'composer', 'name' => 'acme/forms'], 'vulnerable_version_range' => '>= 4.0.0, < 4.17.1', 'patched_versions' => '>= 4.17.1'],
            ['package' => ['ecosystem' => 'composer', 'name' => 'acme/forms'], 'vulnerable_version_range' => '>= 5.0.0, < 5.12.1', 'patched_versions' => '>= 5.12.1'],
            ['package' => ['ecosystem' => 'npm', 'name' => '@acme/forms'], 'vulnerable_version_range' => '< 2.0.0', 'patched_versions' => '2.0.0'],
        ],
    ];

    $this->lock = fn (array $packages): string => json_encode(['packages' => collect($packages)->map(fn (string $version, string $name): array => ['name' => $name, 'version' => $version])->values()->all()]);

    $this->follow = fn (string $repositories) => app(PlatformSettings::class)->save([PlatformSettings::ADVISORY_REPOSITORIES => $repositories]);
});

it('reads a range as GitHub writes one as the constraint Composer reads', function (string $range, ?string $constraint) {
    expect(RepositoryAdvisories::constraint($range))->toBe($constraint);
})->with([
    ['>= 4.0.0, < 4.17.1', '>=4.0.0,<4.17.1'],
    ['< 3.3.59', '<3.3.59'],
    ['= 1.2.3', '1.2.3'],
    ['<= 2.0.0-beta.1', '<=2.0.0-beta.1'],
    // Nothing that names no version, or more than a version.
    ['all versions', null],
    ['< 1.0 || > 2.0', null],
    ['', null],
]);

it('takes a repository by its name or its address, and nothing else', function () {
    expect(PlatformSettings::parseRepositories("acme/forms\nhttps://github.com/acme/tables/security/advisories, https://github.com/Acme/Panel.git\nacme/forms\nnot a repository\nhttps://example.com/acme/forms\n../etc/passwd"))->toBe([
        'repositories' => ['acme/forms', 'acme/tables', 'Acme/Panel'],
        'invalid' => ['not', 'a', 'repository', 'https://example.com/acme/forms', '../etc/passwd'],
    ]);
});

it('reads the advisories a followed repository published, by Composer package, and asks once', function () {
    ($this->follow)('acme/forms');
    Http::fake([
        'api.github.com/repos/acme/forms/security-advisories?state=published&per_page=100' => Http::response([($this->published)()], 200, ['Link' => '<https://api.github.com/repos/acme/forms/security-advisories?page=2>; rel="next"']),
        'api.github.com/repos/acme/forms/security-advisories?page=2' => Http::response([
            ($this->published)(['ghsa_id' => 'GHSA-with-draw-nnnn', 'withdrawn_at' => '2026-11-29T10:00:00Z']),
            ($this->published)(['ghsa_id' => 'GHSA-dddd-eeee-ffff', 'cve_id' => 'CVE-2026-0002', 'summary' => 'Another', 'vulnerabilities' => [['package' => ['ecosystem' => 'composer', 'name' => 'Acme/Tables'], 'vulnerable_version_range' => '< 4.17.1']]]),
        ]),
    ]);

    $advisories = app(RepositoryAdvisories::class)->all();
    app(RepositoryAdvisories::class)->all();

    // Both ranges of the package as one constraint; the npm package and the withdrawn advisory left out.
    expect(array_keys($advisories))->toBe(['acme/forms', 'acme/tables'])
        ->and($advisories['acme/forms'])->toHaveCount(1)
        ->and($advisories['acme/forms'][0])->toMatchArray([
            'advisoryId' => 'GHSA-aaaa-bbbb-cccc', 'affectedVersions' => '>=4.0.0,<4.17.1|>=5.0.0,<5.12.1', 'severity' => 'high',
            'link' => 'https://github.com/acme/forms/security/advisories/GHSA-aaaa-bbbb-cccc',
        ])
        ->and($advisories['acme/tables'][0]['cve'])->toBe('CVE-2026-0002');

    Http::assertSentCount(2);
});

it('lists an advisory Packagist does not have yet, and counts one it has by now once', function (array $packagist, array $expected) {
    ($this->follow)('acme/forms');
    Http::fake([
        'api.github.com/*' => Http::response([($this->published)(['cve_id' => 'CVE-2026-0001'])]),
        'packagist.org/api/security-advisories/' => Http::response(['advisories' => ['acme/forms' => $packagist]]),
    ]);

    $found = app(DependencyAudit::class)->advisories(($this->lock)(['acme/forms' => '4.10.0', 'acme/other' => '1.0.0']));

    expect(array_column($found, 'advisory_id'))->toBe($expected);
})->with([
    'Packagist has none' => [[], ['GHSA-aaaa-bbbb-cccc']],
    'Packagist has another' => [[['advisoryId' => 'PKSA-1', 'remoteId' => 'GHSA-zzzz-zzzz-zzzz', 'title' => 'Other', 'affectedVersions' => '<4.11.0']], ['PKSA-1', 'GHSA-aaaa-bbbb-cccc']],
    'Packagist has it, by its number' => [[['advisoryId' => 'PKSA-1', 'remoteId' => 'GHSA-aaaa-bbbb-cccc', 'title' => 'Same', 'affectedVersions' => '<4.17.1']], ['PKSA-1']],
    'Packagist has it, from another source by its CVE' => [[['advisoryId' => 'PKSA-1', 'remoteId' => 'acme/forms/CVE-2026-0001.yaml', 'cve' => 'CVE-2026-0001', 'title' => 'Same', 'affectedVersions' => '<4.17.1']], ['PKSA-1']],
]);

it('lists nothing for a version outside the range the repository names', function () {
    ($this->follow)('acme/forms');
    Http::fake(['api.github.com/*' => Http::response([($this->published)()]), 'packagist.org/*' => Http::response(['advisories' => []])]);

    expect(app(DependencyAudit::class)->advisories(($this->lock)(['acme/forms' => '4.17.1'])))->toBe([])
        ->and(app(DependencyAudit::class)->advisories(($this->lock)(['acme/forms' => '5.3.0'])))->toHaveCount(1);
});

it('keeps what was found when GitHub does not answer, rather than reading it as resolved', function () {
    ($this->follow)('acme/forms');
    $this->repository->vulnerabilities()->create(['package' => 'acme/forms', 'version' => '4.10.0', 'advisory_id' => 'GHSA-aaaa-bbbb-cccc', 'title' => 'Old', 'affected_versions' => '<4.17.1']);
    Http::fake([
        'api.bitbucket.org/2.0/repositories/acme/shop' => Http::response(['mainbranch' => ['name' => 'main']]),
        'api.bitbucket.org/2.0/repositories/acme/shop/src/main/composer.lock' => Http::response(($this->lock)(['acme/forms' => '4.10.0'])),
        'api.github.com/*' => Http::response(['message' => 'API rate limit exceeded'], 403),
        'packagist.org/*' => Http::response(['advisories' => []]),
    ]);

    expect(fn () => app(DependencyAudit::class)->audit($this->repository))->toThrow(RequestException::class)
        ->and($this->repository->vulnerabilities()->count())->toBe(1);
});

it('asks GitHub with the installation\'s token where it has one', function () {
    config(['review.advisories.github_token' => 'ghp_example']);
    ($this->follow)('acme/forms');
    Http::fake(['api.github.com/*' => Http::response([])]);

    app(RepositoryAdvisories::class)->all();

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer ghp_example'));
});

it('is set by an administrator under Settings, and refuses what is no repository', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    livewire(Settings::class)
        ->fillForm([PlatformSettings::ADVISORY_REPOSITORIES => "acme/forms\nnot a repository"])
        ->call('save')
        ->assertHasFormErrors([PlatformSettings::ADVISORY_REPOSITORIES]);

    livewire(Settings::class)
        ->fillForm([PlatformSettings::ADVISORY_REPOSITORIES => "acme/forms\nhttps://github.com/acme/tables"])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(app(PlatformSettings::class)->advisoryRepositories())->toBe(['acme/forms', 'acme/tables']);
});
