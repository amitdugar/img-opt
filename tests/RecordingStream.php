<?php

declare(strict_types=1);

namespace ImgOpt\Tests;

/** Stands in for the http wrapper and records each access, so tests need no network. */
final class RecordingStream
{
    /** @var list<string> */
    public static array $opened = [];

    /** @var resource|null */
    public $context;

    public function stream_open(string $path): bool
    {
        self::$opened[] = $path;

        return false;
    }

    /** @return false */
    public function url_stat(string $path): bool
    {
        self::$opened[] = $path;

        return false;
    }
}
