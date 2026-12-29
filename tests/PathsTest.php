<?php

declare(strict_types=1);

namespace MftfFast\Tests;

use MftfFast\HandlerCache;
use PHPUnit\Framework\TestCase;

/** A module's path is taken as it is where it is absolute, on Windows as elsewhere. */
final class PathsTest extends TestCase
{
    public function testAnAbsolutePathIsToldFromOneUnderTheProject(): void
    {
        foreach (['/srv/shop', 'C:\Users\me\shop', 'd:/shop', '\\\\server\share'] as $path) {
            self::assertTrue(HandlerCache::isAbsolute($path), $path);
        }
        foreach (['custom/Acme/Extra', 'C', 'C:shop', 'a:b/c', './x'] as $path) {
            self::assertFalse(HandlerCache::isAbsolute($path), $path);
        }
    }
}
