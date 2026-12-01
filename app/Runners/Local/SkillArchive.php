<?php

declare(strict_types=1);

namespace App\Runners\Local;

use Illuminate\Support\Facades\File;
use PharData;
use Symfony\Component\Finder\Finder;

/**
 * The review's scripts as one file, for a machine of the tenant's own to run its
 * reviewer with: the same scripts a container gets mounted, at the version this
 * server has.
 *
 * A machine keeps the copy it has until the version changes, which is the hash of
 * everything in it.
 */
class SkillArchive
{
    /**
     * The hash of the scripts as they are now.
     */
    public static function version(): string
    {
        return once(function (): string {
            $hash = hash_init('sha256');

            foreach (self::files() as $path => $file) {
                hash_update($hash, $path."\0".hash_file('sha256', $file)."\n");
            }

            return substr(hash_final($hash), 0, 16);
        });
    }

    /**
     * The path of the archive at this version, made when it is not there yet.
     */
    public static function path(): string
    {
        $directory = storage_path('app/review/skill');
        $path = "{$directory}/skill-".self::version().'.tar.gz';

        if (is_file($path)) {
            return $path;
        }

        File::ensureDirectoryExists($directory);
        // An archive of an older version is of no use to anyone.
        File::delete(File::glob("{$directory}/skill-*"));

        $tar = "{$directory}/skill-".self::version().'-'.bin2hex(random_bytes(4)).'.tar';
        $archive = new PharData($tar);

        foreach (self::files() as $relative => $file) {
            $archive->addFile($file, $relative);
        }

        $archive->compress(\Phar::GZ);
        unset($archive);
        File::delete($tar);
        File::move("{$tar}.gz", $path);

        return $path;
    }

    /**
     * @return array<string, string> the path in the archive to the file here
     */
    protected static function files(): array
    {
        $files = [];

        foreach ((new Finder)->files()->ignoreDotFiles(false)->in(resource_path('review/skill'))->sortByName() as $file) {
            $files[$file->getRelativePathname()] = $file->getPathname();
        }

        return $files;
    }
}
