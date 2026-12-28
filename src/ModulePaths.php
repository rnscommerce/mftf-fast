<?php
declare(strict_types=1);

namespace MftfFast;

use ReflectionProperty;

/**
 * MFTF's own list of where each enabled module keeps its tests, kept between runs.
 *
 * MFTF works it out again in every run that reads any XML at all, by walking
 * vendor and app/code and asking Composer what is installed, which costs more
 * than reading most kinds of XML does.
 */
final class ModulePaths
{
    private const RESOLVER = 'Magento\\FunctionalTestingFramework\\Util\\ModuleResolver';

    /** What the resolver remembers its answer in, without the modules' names and with them. */
    private const PROPERTIES = ['enabledModulePaths', 'enabledModuleNameAndPaths'];

    private bool $restored = false;

    public function __construct(private readonly string $file, private readonly string $key)
    {
    }

    /**
     * The key of a list: everything MFTF looks at to make one.
     *
     * @param string $stamp the versions, the mode and which modules are on
     * @param list<string> $enabled the modules in the order config.php has them, which is the order they are merged in
     * @param list<string> $dirs every Test/Mftf folder in the instance
     */
    public static function key(string $stamp, array $enabled, array $dirs, string $magento, string $project): string
    {
        $tests = defined('TESTS_MODULE_PATH') ? (string) TESTS_MODULE_PATH : $project . '/dev/tests/acceptance/tests/functional';
        $looked = [
            $magento . '/composer.json',
            $magento . '/composer.lock',
            $magento . '/vendor/composer/installed.json',
            // A linked module is a folder here whatever it links to.
            ...self::folders($magento . '/app/code'),
            ...self::folders($magento . '/vendor'),
        ];
        // MFTF takes a test module's name from its composer.json, two folders down.
        foreach (array_unique([$magento . '/dev/tests', $tests]) as $root) {
            foreach (self::folders($root) as $dir) {
                array_push($looked, $dir, $dir . '/composer.json');
            }
        }
        sort($dirs);
        return md5(serialize([
            $stamp,
            $enabled,
            $dirs,
            $tests,
            getenv('MODULE_ALLOWLIST'),
            getenv('CUSTOM_MODULE_PATHS'),
            array_map(static fn (string $path) => [$path, @realpath($path), is_dir($path) ? null : [@filemtime($path), @filesize($path)]], $looked),
        ]));
    }

    /** Hands MFTF the list it made before, where nothing it was made from has changed. */
    public function restore(): void
    {
        $kept = is_file($this->file) ? @unserialize((string) file_get_contents($this->file), ['allowed_classes' => false]) : null;
        if (!is_array($kept) || ($kept['key'] ?? null) !== $this->key || !class_exists(self::RESOLVER)) {
            return;
        }
        $resolver = (self::RESOLVER)::getInstance();
        foreach (self::PROPERTIES as $name) {
            (new ReflectionProperty($resolver, $name))->setValue($resolver, $kept[$name]);
        }
        $this->restored = true;
    }

    /** Keeps the list this run made, if it made one. */
    public function persist(): void
    {
        if ($this->restored || !class_exists(self::RESOLVER, false)) {
            return;
        }
        $resolver = (self::RESOLVER)::getInstance();
        $kept = ['key' => $this->key];
        foreach (self::PROPERTIES as $name) {
            $kept[$name] = (new ReflectionProperty($resolver, $name))->getValue($resolver);
            if (!is_array($kept[$name]) || $kept[$name] === []) {
                return;
            }
        }
        $tmp = $this->file . '.' . getmypid();
        if (@file_put_contents($tmp, serialize($kept)) !== false) {
            @rename($tmp, $this->file);
        }
    }

    /** @return list<string> every folder two levels under one */
    private static function folders(string $root): array
    {
        return glob($root . '/*/*', GLOB_ONLYDIR) ?: [];
    }
}
