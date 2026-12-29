<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Writes and removes the files that people bring, so that they and the database do not come apart. A file is there or the operation fails,
 * an operation that fails takes its files away, and a file goes only when it is certain that nothing knows it any more.
 */
class Files
{
    /** @return string where it lies now, under a name that says nothing */
    public static function keep(string|UploadedFile $content, string $folder, string $ending): string
    {
        [$disk, $name] = [Storage::disk('local'), Str::random(40).".{$ending}"];

        return self::written("{$folder}/{$name}", (bool) ($content instanceof UploadedFile ? $disk->putFileAs($folder, $content, $name) : $disk->put("{$folder}/{$name}", $content)));
    }

    public static function copy(string $from, string $to): string
    {
        return self::written($to, Storage::disk('local')->copy($from, $to));
    }

    private static function written(string $path, bool $isDone): string
    {
        if (! $isDone) {
            // The disk is full, for example, and half of it is there.
            Storage::disk('local')->delete($path);

            throw new RuntimeException("The file could not be written: {$path}");
        }
        DB::afterRollBack(fn () => Storage::disk('local')->delete($path));

        return $path;
    }

    /** For whoever asks for the file: when it has gone from the disk, the page says that there is none, and the error log says which one. */
    public static function found(string $path): string
    {
        if (! Storage::disk('local')->exists($path)) {
            report(new RuntimeException("The file is not on the disk: {$path}"));
            abort(404);
        }

        return $path;
    }

    /** @param list<string> $paths */
    public static function remove(array $paths): void
    {
        DB::afterCommit(fn () => Storage::disk('local')->delete($paths));
    }
}
