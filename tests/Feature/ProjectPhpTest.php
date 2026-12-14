<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->directory = storage_path('framework/testing/review-work/project-php');
    File::deleteDirectory($this->directory);
    File::ensureDirectoryExists("{$this->directory}/project");
    File::ensureDirectoryExists("{$this->directory}/php");
    File::ensureDirectoryExists("{$this->directory}/bin");

    // The image's PHP versions, each saying which it is.
    foreach (['7.4', '8.2', '8.3', '8.4', '8.5'] as $version) {
        File::put("{$this->directory}/php/php{$version}", "#!/bin/sh\necho {$version}\n");
        chmod("{$this->directory}/php/php{$version}", 0755);
    }

    // A Composer whose locked packages need PHP 8.4, as `check-platform-reqs --lock` says it.
    File::put("{$this->directory}/bin/composer", <<<'SH'
        #!/bin/sh
        echo "$*" >> "$CALLS"
        version=$(php)
        case "$version" in
          8.4|8.5) echo "php  $version  acme/a requires php (>=8.4.1)  success" ;;
          *) echo "php  $version  acme/a requires php (>=8.4.1)  failed" ;;
        esac
        echo "ext-missing  n/a  acme/a requires ext-missing (*)  missing"
        SH);
    chmod("{$this->directory}/bin/composer", 0755);

    /** The PHP project-php.sh picks for the project as it is. */
    $this->pick = fn (): string => trim(Process::path("{$this->directory}/project")->env([
        'PATH' => "{$this->directory}/bin:".getenv('PATH'),
        'PROJECT_PHP_BINARIES' => "{$this->directory}/php",
        'CALLS' => "{$this->directory}/calls",
    ])->run('. '.escapeshellarg(resource_path('review/skill/project-php.sh')).' && project_php')->throw()->output());
});

afterEach(function () {
    File::deleteDirectory($this->directory);
});

it('picks the lowest PHP from what composer.json allows that the lock file\'s packages accept', function () {
    File::put("{$this->directory}/project/composer.json", '{"require":{"php":"^8.2"}}');
    File::put("{$this->directory}/project/composer.lock", '{"packages":[]}');

    expect(($this->pick)())->toBe('8.4')
        ->and(File::get("{$this->directory}/calls"))->toContain('check-platform-reqs --lock');
});

it('picks what composer.json says where the platform is set, or where there is no lock file', function (string $composer, bool $lock, string $expected) {
    File::put("{$this->directory}/project/composer.json", $composer);

    if ($lock) {
        File::put("{$this->directory}/project/composer.lock", '{"packages":[]}');
    }

    expect(($this->pick)())->toBe($expected)
        ->and(File::exists("{$this->directory}/calls"))->toBeFalse();
})->with([
    'the platform' => ['{"require":{"php":"^8.2"},"config":{"platform":{"php":"8.2.10"}}}', true, '8.2'],
    'no lock file' => ['{"require":{"php":"^8.2"}}', false, '8.2'],
    'no PHP said' => ['{"require":{}}', true, ''],
]);

it('keeps what composer.json says where no PHP in the image fits the lock file', function () {
    File::put("{$this->directory}/project/composer.json", '{"require":{"php":"^8.2"}}');
    File::put("{$this->directory}/project/composer.lock", '{"packages":[]}');
    File::delete(["{$this->directory}/php/php8.4", "{$this->directory}/php/php8.5"]);

    expect(($this->pick)())->toBe('8.2');
});
