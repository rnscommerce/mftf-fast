<?php
declare(strict_types=1);

namespace MftfFast;

use MftfFast\ModuleState;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

/**
 * Caches MFTF's parsed object handlers so generation does not re-read the whole XML corpus.
 *
 * MFTF resolves references by flat global name, so every handler eagerly parses every module's
 * XML before it can generate anything. That costs ~18.5s. The parsed graphs serialise cleanly,
 * so we snapshot them and reflect them back into the singletons on the next run.
 *
 * Restore needs no MftfApplicationConfig, so it is safe to run before the console command
 * creates its own - important, because MftfApplicationConfig::create() is first-write-wins and
 * pre-empting it would silently drop the command's --filter/--debug options.
 */
final class HandlerCache
{
    /** Bump when the snapshot layout changes, to invalidate every existing blob. */
    private const FORMAT = 5;

    /**
     * Windows has no GNU find or grep, so there the files are walked in PHP.
     * Elsewhere find stays: it stamps a file's time to a fraction of a second,
     * which PHP cannot, and an edit that keeps a file's size within the same
     * second would otherwise go unnoticed.
     */
    private const WINDOWS = PHP_OS_FAMILY === 'Windows';

    /** What find prints per file: path, mtime and size. macOS's BSD find has no -printf, so there stat prints them. */
    private const PRINT = PHP_OS_FAMILY === 'Darwin'
        ? " -exec stat -f '%N%t%Fm%t%z' {} +"
        : " -printf '%p\\t%T@\\t%s\\n'";

    /**
     * Handlers worth caching, mapped to the Test/Mftf subdirectory that feeds them.
     *
     * Test and Suite are here despite being what a developer edits, because
     * leaving them out was costing more than it saved: building them is 20 of
     * the 22 seconds a single-test generation takes, and it was being paid on
     * every run rather than only after an edit. An edit still invalidates the
     * whole test snapshot - names are global, so one file can change what
     * another resolves to - but that is one slow run, not all of them.
     *
     * Metadata is not here. OperationDefinitionObjectHandler is read when a
     * test persists an entity, inside the Codeception process, which this
     * binary never wraps; generation never touches it. So a metadata
     * snapshot was only ever written by cache:warm and read back by nothing.
     */
    private const TYPES = [
        'actiongroup' => [
            'class' => \Magento\FunctionalTestingFramework\Test\Handlers\ActionGroupObjectHandler::class,
            'dir' => 'ActionGroup',
            'declares' => 'actionGroup',
        ],
        'section' => [
            'class' => \Magento\FunctionalTestingFramework\Page\Handlers\SectionObjectHandler::class,
            'dir' => 'Section',
            'declares' => 'section',
        ],
        'page' => [
            'class' => \Magento\FunctionalTestingFramework\Page\Handlers\PageObjectHandler::class,
            'dir' => 'Page',
            'declares' => 'page',
        ],
        'data' => [
            'class' => \Magento\FunctionalTestingFramework\DataGenerator\Handlers\DataObjectHandler::class,
            'dir' => 'Data',
            'declares' => 'entity',
        ],
        'test' => [
            'class' => \Magento\FunctionalTestingFramework\Test\Handlers\TestObjectHandler::class,
            'dir' => 'Test',
            'declares' => 'test',
        ],
        'suite' => [
            'class' => \Magento\FunctionalTestingFramework\Suite\Handlers\SuiteObjectHandler::class,
            'dir' => 'Suite',
            'declares' => 'suite',
        ],
    ];

    private string $root;

    /** Module enablement, read once from the instance's config. */
    private ?ModuleState $modules = null;
    private string $dir;
    private ?array $signatures = null;
    /** @var array<string, list<string>> each type's scan lines: path, mtime, size */
    private array $lines = [];
    private string $stamp = '';
    /** @var array<string, Patch> the types restored stale, to be patched rather than rebuilt */
    private array $patches = [];

    /** @var array<string, true> the types restored stale from a snapshot some run may have resolved into */
    private array $resolved = [];
    /** @var array<string, list<array{0:string,1:string,2:string,3:bool}>> what was raised as each restored type was built */
    private array $errors = [];
    /** Types refused at save because the load they came from was partial. */
    private array $incomplete = [];
    /**
     * Whether this generation was asked to ignore which modules are enabled.
     *
     * `--force` is not a detail of how the run is reported; it changes what
     * MFTF merges. ModuleResolver::getModulesPath() returns every module path
     * it found when forceGenerateEnabled() is true, and filters to the
     * instance's enabled modules when it is false - so a disabled module's
     * Sections, Pages and Data are in the merge under force and absent
     * without it. Two different corpora, from the same files on disk.
     */
    private bool $force;

    /** Whether MFTF_FAST_SKIP_SCHEMA=1 lets a file that fails its schema be read all the same. */
    public static function skipsSchema(): bool
    {
        return getenv('MFTF_FAST_SKIP_SCHEMA') === '1';
    }

    /** Whether MFTF_FAST_MODULES_FROM_CONFIG=1 has app/etc/config.php say which modules are on, not the instance. */
    public static function readsModulesFromConfig(): bool
    {
        return getenv('MFTF_FAST_MODULES_FROM_CONFIG') === '1';
    }

    public function __construct(string $projectRoot, bool $force = false)
    {
        $this->root = rtrim($projectRoot, '/');
        $this->dir = (string) getenv('MFTF_FAST_CACHE_DIR') ?: $this->root . '/var/mftf-cache';
        $this->force = $force;
    }

    /**
     * Whether an invocation asked MFTF to ignore module state.
     *
     * Read from argv because restore() runs before the command does, so
     * MftfApplicationConfig has not been told anything yet. Symfony accepts
     * the short flag bundled with others, so -fv and -vf both count.
     *
     * @param list<string> $argv
     */
    public static function forceInArgv(array $argv): bool
    {
        foreach ($argv as $arg) {
            if ($arg === '--force') {
                return true;
            }
            if ($arg === '--') {
                return false;
            }
            // A bundled short group: -f, -fv, -rf. Never a long option or a value.
            if (strlen($arg) > 1 && $arg[0] === '-' && $arg[1] !== '-' && strpos($arg, 'f') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Restore every handler whose snapshot is still valid. Returns the types restored.
     *
     * With $cleanOnly a snapshot not saved as clean is left where it is, neither
     * restored nor patched, for the caller to build again from the files.
     */
    public function restore(bool $patchable = false, array $skip = [], bool $cleanOnly = false): array
    {
        BuildErrors::watch(array_column(self::TYPES, 'class'));
        $restored = [];
        foreach (self::TYPES as $type => $spec) {
            if (in_array($type, $skip, true)) {
                continue;
            }
            $file = $this->file($type);
            // No framework to restore into says nothing about the snapshot: leave it be.
            if (!is_file($file) || !class_exists($spec['class'])) {
                continue;
            }
            try {
                $blob = self::decode((string) file_get_contents($file));
                if (!is_array($blob)) {
                    continue;
                }
                $clean = ($blob['clean'] ?? false) === true;
                if ($cleanOnly && !$clean) {
                    continue;
                }
                if (($blob['sig'] ?? null) !== $this->signature($type)) {
                    if ($patchable && Patch::patchable($type) && ($blob['index']['stamp'] ?? null) === $this->stamp) {
                        $this->inject($spec['class'], $type === 'test' ? $this->unpackTests($blob['state'], true) : $blob['state']);
                        $this->patches[$type] = $this->patchFor($type, $blob['index']);
                        $this->errors[$type] = $blob['errors'] ?? [];
                        if (!$clean) {
                            $this->resolved[$type] = true;
                        }
                    }
                    continue;
                }
                $this->inject($spec['class'], $type === 'test' ? $this->unpackTests($blob['state'], $patchable) : $blob['state']);
                $this->errors[$type] = $blob['errors'] ?? [];
                $restored[] = $type;
            } catch (Throwable $e) {
                // A stale or shape-changed blob must never be trusted - drop it and rebuild.
                @unlink($file);
            }
        }
        return $restored;
    }

    /**
     * Snapshot any handler that got built this run and is not already cached.
     * Uninitialised handlers are skipped.
     *
     * $clean says nothing has been generated from or looked up in these handlers
     * since they were read from the files, so the snapshot holds what the files
     * say and no more. Only such a snapshot is patched or kept by cache:warm.
     */
    public function persist(array $alreadyRestored = [], bool $clean = false): array
    {
        $saved = [];
        foreach (self::TYPES as $type => $spec) {
            if (in_array($type, $alreadyRestored, true)) {
                continue;
            }
            try {
                $obj = $this->liveInstance($spec['class']);
                if ($obj === null) {
                    continue;
                }
                // Titles tests share are read off the tests themselves.
                $errors = array_merge($this->errors[$type] ?? [], array_values(array_filter(
                    BuildErrors::of($spec['class']),
                    static fn (array $error) => $type !== 'test' || $error[3] !== true
                )));
                $index = null;
                if (Patch::patchable($type)) {
                    $patch = $this->patches[$type] ?? $this->patchFor($type, null);
                    try {
                        $index = $patch->index();
                    } catch (Throwable $e) {
                        // Without an index the snapshot is still good; a later change rebuilds it whole.
                    }
                    if ($type === 'test' && $index !== null && $this->packedTests === null) {
                        $patch->putBack(array_column($errors, 1));
                    }
                }
                $state = $this->capture($spec['class'], $obj);
                if ($type === 'test') {
                    $state['tests'] = $this->packTests($state['tests']);
                }

                // The signature describes the files on disk; the snapshot holds
                // whatever MFTF actually loaded. Those differ whenever module
                // filtering does - a handler built without --force omits every
                // module the instance reports as disabled - and nothing about
                // the files would ever say so. Caching that view once poisons
                // every later run, so a partial load is simply not cached.
                $missing = $this->missingFrom($type, $spec, $state);
                if ($missing !== []) {
                    $this->incomplete[$type] = $missing;
                    continue;
                }

                $blob = [
                    'sig' => $this->signature($type),
                    'state' => $state,
                    'clean' => $clean && !isset($this->resolved[$type]),
                    'errors' => $errors,
                ];
                if ($index !== null) {
                    $blob['index'] = $index;
                }
                if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
                    continue;
                }
                $tmp = $this->file($type) . '.' . getmypid();
                if (@file_put_contents($tmp, self::encode($blob)) !== false) {
                    @rename($tmp, $this->file($type));
                    $saved[] = $type;
                }
            } catch (Throwable $e) {
                // Caching is an optimisation; never let it break a generation run.
            }
        }
        return $saved;
    }

    /**
     * Raises again what MFTF raised as it built the restored handlers, for a run
     * about to generate from them. MFTF looks for shared titles only in its
     * generation phase, which run:test does not generate in.
     */
    public function raiseBuildErrors(): void
    {
        $errors = array_merge(...array_values($this->errors));
        $testsRestored = isset($this->errors['test']);
        $this->errors = [];
        $config = \Magento\FunctionalTestingFramework\Config\MftfApplicationConfig::class;
        $handler = self::TYPES['test']['class'];
        // No configuration yet means the generating command is about to make its own.
        $made = \Closure::bind(static fn () => $config::$MFTF_APPLICATION_CONTEXT, null, $config)();
        if ($testsRestored && ($made === null || $made->getPhase() === $config::GENERATION_PHASE)) {
            $tests = \Closure::bind(fn () => $this->tests, $handler::getInstance(), $handler)();
            $errors = array_merge(BuildErrors::sharedTitles($tests), $errors);
        }
        BuildErrors::raise($errors);
    }

    /** @return array<string, string> path => "mtime\tsize" for every file of a type */
    private function filesOf(string $type): array
    {
        $this->signature($type);
        $files = [];
        foreach ($this->lines[$type] as $line) {
            [$path, $rest] = explode("\t", $line, 2);
            $files[$path] = $rest;
        }
        return $files;
    }

    private function patchFor(string $type, ?array $index): Patch
    {
        // The scan is what sets the stamp the index is kept under.
        $this->signature($type);
        $class = self::TYPES[$type]['class'];
        $files = fn () => $this->filesOf($type);
        return $index === null
            ? Patch::fresh($type, $class, $this->stamp, $files)
            : Patch::stale($type, $class, $this->stamp, $files, $index);
    }

    /**
     * Brings every handler restored stale up to date from the files that
     * changed. Returns what was read again, or null when nothing was stale.
     *
     * @return array{changed:int, names:int}|null
     */
    public function patch(): ?array
    {
        if ($this->patches === []) {
            return null;
        }
        $done = ['changed' => 0, 'names' => 0];
        foreach ($this->patches as $type => $patch) {
            $result = $patch->apply();
            if ($result === null) {
                $this->drop($type);
                continue;
            }
            $done['changed'] += $result['changed'];
            $done['names'] += count($result['names']);
            $this->errors[$type] = array_values(array_filter(
                $this->errors[$type] ?? [],
                static fn (array $error) => !array_key_exists($error[1], $result['names'])
            ));
            if ($type === 'test' && $this->packedTests !== null) {
                foreach ($result['names'] as $name => $declared) {
                    if ($declared) {
                        $this->packedTests[$name] = null;
                    } else {
                        unset($this->packedTests[$name]);
                    }
                }
            }
        }
        return $done;
    }

    /** Runs the schema checks the patches put off; false when one fails, and none must be kept. */
    public function validatePatch(): bool
    {
        $valid = true;
        foreach ($this->patches as $patch) {
            $valid = $patch->validate() && $valid;
        }
        return $valid;
    }

    /** Puts each patched handler back in MFTF's own order. */
    public function settleOrder(): void
    {
        foreach ($this->patches as $type => $patch) {
            $rank = $patch->order();
            if ($rank === null) {
                continue;
            }
            $byRank = static fn ($a, $b) => ($rank[$a] ?? PHP_INT_MAX) <=> ($rank[$b] ?? PHP_INT_MAX);
            $class = self::TYPES[$type]['class'];
            $property = $type === 'test' ? 'tests' : 'actionGroups';
            \Closure::bind(function () use ($byRank, $property) {
                uksort($this->$property, $byRank);
            }, $class::getInstance(), $class)();
            if ($type === 'test' && $this->packedTests !== null) {
                uksort($this->packedTests, $byRank);
            }
        }
    }

    /** @return list<string> the types a patch touched */
    public function patched(): array
    {
        return array_keys($this->patches);
    }

    /** Drops the snapshot of every type a patch touched, so the next run reads them whole. */
    public function forgetPatched(): void
    {
        foreach (array_keys($this->patches) as $type) {
            $this->forget($type);
        }
    }

    /** Leaves every patched handler for MFTF to build, so its own read reports what is wrong. */
    public function dropPatched(): void
    {
        foreach (array_keys($this->patches) as $type) {
            $this->drop($type);
        }
    }

    private function drop(string $type): void
    {
        if ($type === 'test') {
            $this->packedTests = null;
        }
        unset($this->patches[$type], $this->errors[$type]);
        $this->singletonProperty(new ReflectionClass(self::TYPES[$type]['class']))->setValue(null, null);
    }

    /**
     * Each test is kept encoded on its own, so reading one decodes only it.
     * Restored patchable, the tests stay encoded here until asked for.
     */
    private ?array $packedTests = null;

    private function unpackTests(array $state, bool $lazy): array
    {
        if ($lazy) {
            $this->packedTests = $state['tests'];
            $state['tests'] = [];
            return $state;
        }
        $state['tests'] = array_map(static fn (string $packed) => self::unpackOne($packed), $state['tests']);
        return $state;
    }

    /** Encodes the tests, carrying over unchanged those restored still encoded; a null marks one patched. */
    private function packTests(array $live): array
    {
        if ($this->packedTests === null) {
            return array_map(static fn ($test) => self::packOne($test), $live);
        }
        $packed = [];
        foreach ($this->packedTests as $name => $kept) {
            $packed[$name] = $kept ?? self::packOne($live[$name]);
        }
        return $packed;
    }

    /** Decodes every restored test into the handler, in MFTF's order, for whatever reads them all. */
    public function unpackAll(): void
    {
        if ($this->packedTests === null) {
            return;
        }
        $class = self::TYPES['test']['class'];
        $packed = $this->packedTests;
        \Closure::bind(function () use ($packed) {
            $all = [];
            foreach ($packed as $name => $raw) {
                $all[$name] = $this->tests[$name] ?? HandlerCache::unpackOne($raw);
            }
            $this->tests = $all;
        }, $class::getInstance(), $class)();
    }

    /** Decodes a restored test, and every test it extends, into the handler. */
    public function unpackTest(string $name): void
    {
        $class = self::TYPES['test']['class'];
        $tests = \Closure::bind(fn &() => $this->tests, $class::getInstance(), $class);
        $live = &$tests();
        $seen = [];
        while ($name !== null && !isset($seen[$name])) {
            $seen[$name] = true;
            if (!isset($live[$name]) && isset($this->packedTests[$name])) {
                $live[$name] = self::unpackOne($this->packedTests[$name]);
            }
            $name = isset($live[$name]) ? $live[$name]->getParentName() : null;
        }
    }


    /**
     * The object graphs are large and read on every run, so how they are
     * encoded is not a detail: igbinary stores the test registry in 12MB
     * against serialize's 152MB, and reads it back in a third of the time.
     * It is an optional extension, so the built-in stays as the fallback.
     */
    private static function encode(array $blob): string
    {
        return function_exists('igbinary_serialize')
            ? "\x00ig" . igbinary_serialize($blob)
            : serialize($blob);
    }

    /** One test, encoded as encode() would: igbinary where the extension is loaded. */
    private static function packOne(mixed $test): string
    {
        return function_exists('igbinary_serialize') ? igbinary_serialize($test) : serialize($test);
    }

    /** igbinary output starts with a NUL byte, which serialize's never does. */
    public static function unpackOne(string $packed): mixed
    {
        return str_starts_with($packed, "\x00")
            ? igbinary_unserialize($packed)
            : unserialize($packed, ['allowed_classes' => true]);
    }

    /** @return mixed the decoded blob, whichever encoder wrote it */
    private static function decode(string $raw)
    {
        if (str_starts_with($raw, "\x00ig")) {
            return function_exists('igbinary_unserialize')
                ? igbinary_unserialize(substr($raw, 3))
                : null;
        }

        return unserialize($raw, ['allowed_classes' => true]);
    }

    /**
     * The types a snapshot is kept for, as cache:warm takes them.
     *
     * @return string[]
     */
    public static function types(): array
    {
        return array_keys(self::TYPES);
    }

    /**
     * Build the named handlers - every cacheable one when none is named - in the mode this
     * cache was opened in, so what is built is what its snapshots are filed under. A type in
     * $skip is left alone: its snapshot was just restored and is still good. Only safe as a
     * standalone action - it creates MftfApplicationConfig, which is first-write-wins, so no
     * MFTF command may follow.
     *
     * @param string[] $types
     * @param string[] $skip
     */
    public function warm(array $types = [], array $skip = []): array
    {
        $cfg = \Magento\FunctionalTestingFramework\Config\MftfApplicationConfig::class;
        $cfg::create($this->force, $cfg::GENERATION_PHASE, false, $cfg::LEVEL_DEFAULT, true);

        $times = [];
        foreach (self::TYPES as $type => $spec) {
            if (($types !== [] && !in_array($type, $types, true)) || in_array($type, $skip, true)) {
                continue;
            }
            $t = microtime(true);
            $spec['class']::getInstance();
            $times[$type] = microtime(true) - $t;
        }
        return $times;
    }

    /** Drops one type's snapshot, so the next run builds it from MFTF's own read. */
    public function forget(string $type): void
    {
        @unlink($this->file($type));
    }

    public function clear(): int
    {
        $n = 0;
        foreach ($this->allFiles() as $file) {
            if (@unlink($file)) {
                $n++;
            }
        }
        return $n;
    }

    public function status(): array
    {
        $out = [];
        foreach (self::TYPES as $type => $spec) {
            $file = $this->file($type);
            $valid = false;
            if (is_file($file)) {
                try {
                    $blob = self::decode((string)file_get_contents($file));
                } catch (Throwable $e) {
                    $blob = null;
                }
                $valid = is_array($blob) && ($blob['sig'] ?? null) === $this->signature($type);
            }
            $out[$type] = [
                'exists' => is_file($file),
                'valid' => $valid,
                'bytes' => is_file($file) ? (int)filesize($file) : 0,
            ];
        }
        return $out;
    }

    /** @return array<string,list<string>> types refused at save, and what they lacked */
    public function incomplete(): array
    {
        return $this->incomplete;
    }

    /**
     * Names the corpus declares that this handler never loaded.
     *
     * Read straight out of the XML rather than trusted from the parse, so it
     * catches exactly the case the file signature cannot see. Only ever run on
     * the slow path, where the corpus has just been parsed anyway.
     *
     * @return list<string>
     */
    private function missingFrom(string $type, array $spec, array $state): array
    {
        $declared = $this->declaredNames($spec);
        if ($declared === []) {
            return [];
        }

        $loaded = [];
        foreach ($state as $value) {
            if (is_array($value)) {
                $loaded += array_flip(array_keys($value));
            }
        }

        $missing = [];
        foreach ($declared as $name) {
            if (!isset($loaded[$name])) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /**
     * Every name the corpus declares for this type that MFTF will actually load.
     *
     * A switched-off module's files sit in vendor exactly like everyone
     * else's, but MFTF never reads them - so counting what they declare would
     * make a complete snapshot look like it had lost something, and nothing
     * would ever cache again. Under --force it does read them, and then not
     * counting them is the hole: a snapshot short by exactly those names
     * passes the gate and is served to a run that needs them.
     *
     * @return list<string>
     */
    private function declaredNames(array $spec): array
    {
        $roots = array_filter([$this->root . '/vendor', $this->root . '/app/code'], 'is_dir');
        if ($roots === []) {
            return [];
        }

        // Windows has no grep to ask, and leaving the check out there loses
        // nothing yet: this one finds no name anywhere (rnscommerce/mftf-fast#33).
        if (self::WINDOWS) {
            return [];
        }

        $cmd = 'find ' . implode(' ', array_map('escapeshellarg', $roots))
            . ' -path ' . escapeshellarg('*/Test/Mftf/' . $spec['dir'] . '/*')
            . " -name '*.xml' -exec grep -Hho " . escapeshellarg('<' . $spec['declares'] . ' name="[^"]*"')
            . ' {} + 2>/dev/null';

        $names = [];
        foreach (explode("\n", (string) shell_exec($cmd)) as $line) {
            $cut = strpos($line, '/Test/Mftf/');
            if ($cut === false || !preg_match('/name="([^"]*)"/', $line, $m)) {
                continue;
            }
            // Under --force MFTF loads a disabled module's files too, so its
            // declarations are exactly what a complete snapshot must contain.
            if ($this->force || $this->moduleState()->directoryIsOn(substr($line, 0, $cut))) {
                $names[$m[1]] = true;
            }
        }

        return array_keys($names);
    }

    public function moduleState(): ModuleState
    {
        return $this->modules ??= new ModuleState($this->magentoRoot());
    }

    /**
     * Where a type's snapshot lives, one file per mode, per PHP and per MFTF.
     *
     * Force and non-force merge different corpora, and the stamp holds the
     * PHP and framework versions, so none of them can share a file: keyed
     * only by the stamp they would each invalidate the other on every
     * alternation and re-parse the whole corpus, which is the cost this class
     * exists to avoid. Side by side, all of them stay warm.
     */
    private function file(string $type): string
    {
        return $this->dir . '/' . $type . ($this->force ? '.force' : '') . '.php' . PHP_VERSION
            . '.mftf' . $this->frameworkVersion() . '.snapshot';
    }

    /** Every snapshot on disk, both modes - for clear(), which means all of it. */
    private function allFiles(): array
    {
        return glob($this->dir . '/*.snapshot') ?: [];
    }

    /**
     * Per-type content signature, so editing a test does not invalidate the action groups.
     * Covers path, mtime and size - mtime alone misses same-second edits.
     */
    private function signature(string $type): string
    {
        if ($this->signatures === null) {
            $this->signatures = $this->scan();
        }
        return $this->signatures[$type] ?? 'empty';
    }

    private function scan(): array
    {
        $magento = $this->magentoRoot();
        $roots = array_filter([$magento . '/vendor', $magento . '/app/code'], 'is_dir');
        $buckets = array_fill_keys(array_keys(self::TYPES), []);

        $dirs = [];
        foreach ($roots as $root) {
            array_push($dirs, ...$this->mftfDirs($root));
        }
        $lines = match (true) {
            $dirs === [] => [],
            self::WINDOWS => self::xmlFiles($dirs),
            default => explode("\n", (string) shell_exec('find ' . implode(' ', array_map('escapeshellarg', $dirs))
                . " -name '*.xml'" . self::PRINT . ' 2>/dev/null')),
        };

        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $path = strstr($line, "\t", true);
            foreach (self::TYPES as $type => $spec) {
                if (strpos((string)$path, '/Test/Mftf/' . $spec['dir'] . '/') !== false) {
                    $buckets[$type][] = $line;
                    break;
                }
            }
        }
        foreach ($this->testOnlyModuleRoots() as [$dir, $depth]) {
            $listed = self::WINDOWS
                ? self::xmlFiles([$dir], static fn (string $name): bool => $name[0] === '.' || $name === '_generated')
                : explode("\n", (string) shell_exec('find ' . escapeshellarg($dir)
                    . " -name '*.xml' -not -path '*/.*' -not -path '*/_generated/*'" . self::PRINT . ' 2>/dev/null'));
            foreach ($listed as $line) {
                $path = (string)strstr($line, "\t", true);
                $folder = explode('/', substr($path, strlen($dir) + 1))[$depth] ?? null;
                foreach (self::TYPES as $type => $spec) {
                    if ($folder === $spec['dir']) {
                        $buckets[$type][] = $line;
                        break;
                    }
                }
            }
        }

        // MAGENTO_BP changes which corpus is discovered at all, so a snapshot
        // taken under one is not valid under another. Neither is one taken
        // under a different set of enabled modules: MFTF merges a module's
        // action groups only while it is on, and none of its files change when
        // it is switched off - so without this a snapshot keeps merging a
        // module that is no longer installed, and the test fails somewhere
        // that has nothing to do with what it tests.
        //
        // --force is in the key for the same reason from the other side: it
        // makes MFTF ignore module state and merge everything, so a snapshot
        // taken without it is missing every disabled module's sections. Serve
        // that to a --force run and a reference the XML plainly declares
        // cannot be resolved.
        //
        // A snapshot read without the schema may hold what a run that checks it
        // would have refused, so neither serves the other.
        // 4.19 never checked it and always read config.php, so with both settings on
        // the key is the one 4.19 wrote, and its snapshots still serve.
        $stamp = self::FORMAT . '|' . PHP_VERSION . '|' . $this->frameworkVersion()
            . '|bp=' . (string) getenv('MAGENTO_BP')
            . '|mods=' . $this->enabledModules()
            . '|force=' . ($this->force ? '1' : '0')
            . (self::skipsSchema() ? '' : '|schema=checked')
            . (self::readsModulesFromConfig() ? '' : '|from=instance');
        // A suite's include and exclude groups are turned into test names when
        // it is parsed, so a test gaining or losing a group changes the suite.
        $buckets['suite'] = array_merge($buckets['suite'], $buckets['test']);

        $out = [];
        $this->stamp = $stamp;
        foreach ($buckets as $type => $lines) {
            sort($lines);
            $this->lines[$type] = $lines;
            $out[$type] = md5($stamp . '|' . implode("\n", $lines));
        }
        return $out;
    }

    /**
     * Where MFTF reads the instance's modules from: MAGENTO_BP, which a
     * workspace holding only tests points at an instance elsewhere.
     */
    private function magentoRoot(): string
    {
        $named = defined('MAGENTO_BP') ? (string) MAGENTO_BP : (string) getenv('MAGENTO_BP');
        return $named === '' ? $this->root : rtrim($named, '/');
    }

    /**
     * Every Test/Mftf folder under a root. Walking vendor for them is most of
     * a scan, so vendor's are kept until composer installs something or a
     * package folder changes; a folder made by hand deeper in a package than
     * its own top is not noticed until then.
     *
     * @return list<string>
     */
    private function mftfDirs(string $root): array
    {
        $walk = static fn () => self::WINDOWS ? self::mftfDirsUnder($root) : array_values(array_filter(explode("\n",
            (string) shell_exec('find ' . escapeshellarg($root) . " -type d -path '*/Test/Mftf' -prune -print 2>/dev/null"))));
        if (basename($root) !== 'vendor') {
            return $walk();
        }
        $installed = $root . '/composer/installed.json';
        $key = md5(implode('|', array_map(
            static fn ($path) => $path . ':' . @filemtime($path),
            [$installed, ...glob($root . '/*/*', GLOB_ONLYDIR)]
        )) . ':' . @filesize($installed));
        $file = $this->dir . '/vendor-mftf-dirs.json';
        $kept = json_decode((string) @file_get_contents($file), true);
        if (($kept['key'] ?? null) === $key) {
            return $kept['dirs'];
        }
        $dirs = $walk();
        if (is_dir($this->dir) || @mkdir($this->dir, 0777, true)) {
            @file_put_contents($file, json_encode(['key' => $key, 'dirs' => $dirs]));
        }
        return $dirs;
    }

    /**
     * Every folder under $dir that is a Test/Mftf, not looked inside, as find
     * -prune lists them. Links are not followed, as find does not follow them.
     *
     * @return list<string>
     */
    private static function mftfDirsUnder(string $dir): array
    {
        $found = [];
        foreach (scandir($dir) ?: [] as $name) {
            $path = $dir . '/' . $name;
            if ($name === '.' || $name === '..' || is_link($path) || !is_dir($path)) {
                continue;
            }
            if ($name === 'Mftf' && basename($dir) === 'Test') {
                $found[] = $path;
            } else {
                array_push($found, ...self::mftfDirsUnder($path));
            }
        }
        return $found;
    }

    /**
     * Every XML file under $dirs as find -printf lists it: path, mtime and size,
     * tab-separated. Linked folders are not entered, as find does not enter them.
     *
     * @param list<string> $dirs
     * @param (callable(string): bool)|null $skip a file or folder name not to list or enter
     * @return list<string>
     */
    private static function xmlFiles(array $dirs, ?callable $skip = null): array
    {
        $lines = [];
        foreach ($dirs as $dir) {
            foreach (scandir($dir) ?: [] as $name) {
                $path = $dir . '/' . $name;
                if ($name === '.' || $name === '..' || ($skip !== null && $skip($name))) {
                    continue;
                }
                if (is_dir($path)) {
                    if (is_link($path)) {
                        continue;
                    }
                    array_push($lines, ...self::xmlFiles([$path], $skip));
                } elseif (str_ends_with($name, '.xml')) {
                    $lines[] = $path . "\t" . filemtime($path) . "\t" . filesize($path);
                }
            }
        }
        return $lines;
    }

    /**
     * Where test-only modules sit, whose XML is straight under the module
     * rather than under Test/Mftf: beside the acceptance tests as
     * Vendor/Module, and each CUSTOM_MODULE_PATHS entry, a module itself.
     *
     * @return list<array{0:string,1:int}> each directory, and how many
     *         folders below it the Test, Data or Section folder sits
     */
    private function testOnlyModuleRoots(): array
    {
        $roots = [[$this->root . '/dev/tests/acceptance/tests/functional', 2]];
        foreach (explode(',', (string) getenv('CUSTOM_MODULE_PATHS')) as $path) {
            $path = rtrim(trim($path), '/');
            if ($path !== '') {
                $roots[] = [str_starts_with($path, '/') ? $path : $this->root . '/' . $path, 0];
            }
        }
        return array_values(array_filter($roots, static fn(array $root): bool => is_dir($root[0])));
    }

    /**
     * A digest of which modules are switched on, from the file `bin/magento
     * module:enable` and `module:disable` write.
     *
     * MFTF asks the running instance rather than reading this, but the two
     * agree and reading the file costs nothing.
     */
    private function enabledModules(): string
    {
        return $this->moduleState()->digest();
    }

    /**
     * Serialised graphs are coupled to the framework's class shapes, so the version is part of
     * the key. Without this an MFTF upgrade yields subtly wrong objects rather than a clean miss.
     *
     * The framework that is loaded, not the one in vendor: FW_BP is where
     * MFTF's bootstrap says it is, and a program carrying its own MFTF
     * bootstraps one that sits outside the project altogether.
     * Keyed on vendor's copy, its snapshots would be served to the carried one.
     */
    private function frameworkVersion(): string
    {
        $framework = defined('FW_BP') ? FW_BP : $this->root . '/vendor/magento/magento2-functional-testing-framework';
        $json = $framework . '/composer.json';
        if (!is_file($json)) {
            return 'unknown';
        }
        $data = json_decode((string)file_get_contents($json), true);
        return (string)($data['version'] ?? 'unknown');
    }

    private function capture(string $class, object $obj): array
    {
        $ref = new ReflectionClass($class);
        $state = [];
        foreach ($ref->getProperties() as $prop) {
            if ($prop->isStatic()) {
                continue;
            }
            $prop->setAccessible(true);
            $state[$prop->getName()] = $prop->getValue($obj);
        }
        return $state;
    }

    private function inject(string $class, array $state): void
    {
        $ref = new ReflectionClass($class);
        $obj = $ref->newInstanceWithoutConstructor();
        foreach ($state as $name => $value) {
            if (!$ref->hasProperty($name)) {
                throw new \RuntimeException("$class no longer has property $name");
            }
            $prop = $ref->getProperty($name);
            $prop->setAccessible(true);
            $prop->setValue($obj, $value);
        }
        $this->singletonProperty($ref)->setValue(null, $obj);
    }

    private function liveInstance(string $class): ?object
    {
        $ref = new ReflectionClass($class);
        $value = $this->singletonProperty($ref)->getValue();
        return is_object($value) ? $value : null;
    }

    /**
     * Handlers disagree on the name - $instance, $INSTANCE, $testObjectHandler - but each
     * declares exactly one static, so detect it rather than hardcoding.
     */
    private function singletonProperty(ReflectionClass $ref): ReflectionProperty
    {
        $statics = array_filter(
            $ref->getProperties(ReflectionProperty::IS_STATIC),
            static fn(ReflectionProperty $p) => $p->getDeclaringClass()->getName() === $ref->getName()
        );
        if (count($statics) !== 1) {
            throw new \RuntimeException($ref->getName() . ' has no single static singleton holder');
        }
        $prop = array_values($statics)[0];
        $prop->setAccessible(true);
        return $prop;
    }
}
