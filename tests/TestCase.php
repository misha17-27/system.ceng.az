<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    /** A file for this test alone, deleted after it. Windows has only 65 535 names for those that nobody deletes. */
    protected function tempFile(): string
    {
        return $this->tempFiles[] = tempnam(sys_get_temp_dir(), 'ceng');
    }

    /** The page without the long random values of its hidden fields, and without the moment when a file was put here, see versioned(): any short number may stand in them by chance. */
    protected static function withoutMarks(string $page): string
    {
        return preg_replace('/(value|content)="[\w-]{12,}"|\?v=\d+/', '', $page);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        // Loading photos and speech gives its request a minute. All tests run in one process, and theirs is not over then.
        set_time_limit(0);
    }
}
