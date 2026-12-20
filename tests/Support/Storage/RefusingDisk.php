<?php

namespace Tests\Support\Storage;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;

/**
 * A disk that reads and writes but refuses every delete, as an S3 bucket does
 * whose key may not delete. With `$throws` it raises, like the app's S3 disks;
 * without, it answers false, like the local ones.
 */
final class RefusingDisk extends LocalFilesystemAdapter
{
    public static function install(string $disk, bool $throws = true): FilesystemAdapter
    {
        $fake = Storage::fake($disk);
        $adapter = new self($fake->path(''));
        $config = ['root' => $fake->path(''), 'throw' => $throws];

        Storage::set($disk, $refusing = new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config));

        return $refusing;
    }

    public function delete(string $path): void
    {
        throw UnableToDeleteFile::atLocation($path, 'Access Denied');
    }

    public function deleteDirectory(string $prefix): void
    {
        if ($this->directoryExists($prefix)) {
            throw UnableToDeleteDirectory::atLocation($prefix, 'Access Denied');
        }
    }
}
