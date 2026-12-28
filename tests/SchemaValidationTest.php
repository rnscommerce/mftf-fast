<?php

declare(strict_types=1);

namespace MftfFast\Tests;

use PHPUnit\Framework\TestCase;

/**
 * MFTF checks every XML file against its schema. MFTF_FAST_SKIP_SCHEMA=1 turns
 * that off, and what is read without it is never served to a run that checks.
 */
final class SchemaValidationTest extends TestCase
{
    private const SKIP = 'MFTF_FAST_SKIP_SCHEMA=1';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mftf-fast-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/dev/tests/acceptance', 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testTheSchemaIsCheckedUnlessSkipped(): void
    {
        self::assertSame('developer', $this->fast('app:mode'));
        self::assertSame('default', $this->fast('app:mode', self::SKIP));
    }

    public function testASnapshotReadWithoutTheSchemaIsStaleToARunThatChecksIt(): void
    {
        $this->fast('generate:tests', self::SKIP);

        self::assertMatchesRegularExpression('/^test\s+yes\s+yes/m', $this->fast('cache:status', self::SKIP));
        self::assertMatchesRegularExpression('/^test\s+yes\s+STALE/m', $this->fast('cache:status'));
    }

    private function fast(string $command, string $env = ''): string
    {
        return trim((string) shell_exec(sprintf(
            '%s MFTF_FAST_WORKSPACE=%s %s %s %s 2>/dev/null',
            $env,
            escapeshellarg($this->root),
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__) . '/bin/mftf-fast'),
            $command
        )));
    }
}
