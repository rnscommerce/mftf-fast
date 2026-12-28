<?php

declare(strict_types=1);

namespace MftfFast\Tests;

use PHPUnit\Framework\TestCase;

/** Runs bin/mftf-fast twice, so the second run restores what the first one built. */
final class BuildErrorsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mftf-fast-test-' . bin2hex(random_bytes(6));
        foreach (['dev/tests/acceptance', 'vendor', 'var/mftf-cache'] as $dir) {
            mkdir($this->root . '/' . $dir, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testTitlesTwoTestsShareFailEveryRun(): void
    {
        self::assertSame(1, $this->mftf('generate:tests --die=shared')[0]);
        [$code, $output] = $this->mftf('generate:tests');

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('restored test', $output);
        // Once by story and title, once by test case id and title.
        self::assertStringContainsString("AdminLoginSuccessfulTest: 2\nAdminLoginAgainTest: 2", $output);
        self::assertStringContainsString("logged: Story and Title annotation pairs is not unique in Tests 'AdminLoginSuccessfulTest', 'AdminLoginAgainTest'", $output);
    }

    public function testATestMftfCouldNotReadFailsEveryRun(): void
    {
        self::assertSame(1, $this->mftf('generate:tests --die=unreadable')[0]);
        [$code, $output] = $this->mftf('generate:tests');

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('restored test', $output);
        self::assertStringContainsString('AdminBrokenTest: 1', $output);
    }

    public function testNothingIsRaisedWhereNothingWas(): void
    {
        self::assertSame(0, $this->mftf('generate:tests')[0]);
        [$code, $output] = $this->mftf('generate:tests');

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('restored test', $output);
        self::assertStringNotContainsString('logged:', $output);
    }

    public function testRunningATestSaysNothingOfSharedTitles(): void
    {
        $this->mftf('generate:tests --die=shared');

        self::assertSame(0, $this->mftf('run:test')[0]);
    }

    public function testRunningWithoutGeneratingRaisesNothing(): void
    {
        $this->mftf('generate:tests --die=unreadable');

        self::assertSame(1, $this->mftf('run:test')[0]);
        self::assertSame(0, $this->mftf('run:test -k')[0]);
    }

    /** @return array{0:int,1:string} exit code and everything printed */
    private function mftf(string $args): array
    {
        exec(sprintf(
            'MFTF_FAST_WORKSPACE=%s %s %s %s 2>&1',
            escapeshellarg($this->root),
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__) . '/bin/mftf-fast'),
            $args
        ), $lines, $code);
        return [$code, implode("\n", $lines)];
    }
}
