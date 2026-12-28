<?php

declare(strict_types=1);

namespace MftfFast\Tests;

use Magento\FunctionalTestingFramework\Util\ModuleResolver;
use MftfFast\ModulePaths;
use PHPUnit\Framework\TestCase;

final class ModulePathsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mftf-fast-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/app/code/Acme/Demo', 0775, true);
        mkdir($this->root . '/dev/tests/acceptance/tests', 0775, true);
        file_put_contents($this->root . '/composer.json', '{}');
        $this->hold(null, null);
    }

    protected function tearDown(): void
    {
        $this->hold(null, null);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testTheListARunMadeIsHandedToTheNext(): void
    {
        $this->hold(['/a/Test/Mftf'], ['Acme_A' => '/a/Test/Mftf']);
        $this->paths('key')->persist();
        $this->hold(null, null);
        $this->paths('key')->restore();

        self::assertSame([['/a/Test/Mftf'], ['Acme_A' => '/a/Test/Mftf']], $this->held());
    }

    public function testAListMadeFromSomethingElseIsNotHandedOver(): void
    {
        $this->hold(['/a/Test/Mftf'], ['Acme_A' => '/a/Test/Mftf']);
        $this->paths('key')->persist();
        $this->hold(null, null);
        $this->paths('another')->restore();

        self::assertSame([null, null], $this->held());
    }

    public function testARunThatMadeNoListKeepsNone(): void
    {
        $this->paths('key')->persist();

        self::assertFileDoesNotExist($this->root . '/paths.snapshot');
    }

    public function testTheKeyHoldsUntilSomethingItIsMadeFromChanges(): void
    {
        $key = $this->key();
        self::assertSame($key, $this->key());

        self::assertNotSame($key, $this->key(enabled: ['Acme_B', 'Acme_A']), 'the order of the modules');
        self::assertNotSame($key, $this->key(dirs: ['/a/Test/Mftf', '/b/Test/Mftf']), 'a Test/Mftf folder');

        putenv('CUSTOM_MODULE_PATHS=/c');
        self::assertNotSame($key, $this->key(), 'CUSTOM_MODULE_PATHS');
        putenv('CUSTOM_MODULE_PATHS');

        file_put_contents($this->root . '/composer.json', '{"name": "acme/project"}');
        self::assertNotSame($key, $composer = $this->key(), 'composer.json');

        mkdir($this->root . '/elsewhere');
        symlink($this->root . '/elsewhere', $this->root . '/app/code/Acme/Linked');
        self::assertNotSame($composer, $linked = $this->key(), 'a linked module');

        file_put_contents($this->root . '/dev/tests/acceptance/tests/composer.json', '{}');
        self::assertNotSame($linked, $this->key(), "a test module's composer.json");
    }

    /**
     * @param list<string> $enabled
     * @param list<string> $dirs
     */
    private function key(array $enabled = ['Acme_A', 'Acme_B'], array $dirs = ['/a/Test/Mftf']): string
    {
        clearstatcache();
        return ModulePaths::key('stamp', $enabled, $dirs, $this->root, $this->root);
    }

    private function paths(string $key): ModulePaths
    {
        return new ModulePaths($this->root . '/paths.snapshot', $key);
    }

    /** What MFTF's resolver holds, as if it had made it. */
    private function hold(?array $paths, ?array $named): void
    {
        foreach (['enabledModulePaths' => $paths, 'enabledModuleNameAndPaths' => $named] as $name => $value) {
            (new \ReflectionProperty(ModuleResolver::class, $name))->setValue(ModuleResolver::getInstance(), $value);
        }
    }

    /** @return array{0:?array, 1:?array} */
    private function held(): array
    {
        return array_map(
            static fn (string $name) => (new \ReflectionProperty(ModuleResolver::class, $name))->getValue(ModuleResolver::getInstance()),
            ['enabledModulePaths', 'enabledModuleNameAndPaths']
        );
    }
}
