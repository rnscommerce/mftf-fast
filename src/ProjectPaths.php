<?php
declare(strict_types=1);

namespace MftfFast;

/** Finds the project MFTF runs in. */
final class ProjectPaths
{
    public function __construct(private readonly string $root)
    {
    }

    /**
     * Locate the MFTF workspace: a full Magento installation, or a folder
     * holding only MFTF and the acceptance directory.
     *
     * MFTF_FAST_WORKSPACE overrides, and is taken as any folder: whoever names
     * it has already defined where MFTF reads its settings and tests, so it
     * need not have the acceptance directory. MFTF Studio sets it by its older
     * name, MFTF_UI_WORKSPACE; MFTF_UI_MAGENTO_ROOT is older still.
     *
     * @throws \RuntimeException when no workspace can be found
     */
    public static function discover(?string $start = null): self
    {
        foreach (['MFTF_FAST_WORKSPACE', 'MFTF_UI_WORKSPACE', 'MFTF_UI_MAGENTO_ROOT'] as $var) {
            $override = getenv($var);
            if (!is_string($override) || $override === '') {
                continue;
            }
            if (!is_dir($override)) {
                throw new \RuntimeException("{$var} is not a folder: {$override}");
            }
            return new self(rtrim($override, '/'));
        }

        // Working directory first, then the package's own location. A phar
        // lives wherever it was downloaded to, so where the user is standing
        // is a better clue than where the tool is installed; walking up from
        // __DIR__ alone only ever worked because the tool sat inside vendor.
        $starts = $start !== null ? [$start] : array_filter([getcwd() ?: null, __DIR__]);

        foreach ($starts as $from) {
            $dir = $from;
            while (true) {
                if (self::looksLikeWorkspace($dir)) {
                    return new self($dir);
                }
                $parent = dirname($dir);
                if ($parent === $dir) {
                    break;
                }
                $dir = $parent;
            }
        }

        throw new \RuntimeException(
            'No folder with dev/tests/acceptance found above ' . implode(' or ', $starts)
            . '. Run mftf-fast from inside the project, or set MFTF_FAST_WORKSPACE to its folder.'
        );
    }

    /**
     * The acceptance directory is the load-bearing marker: MFTF refuses to
     * bootstrap without it, so anything lacking it is not a workspace whatever
     * else it contains.
     */
    public static function looksLikeWorkspace(string $dir): bool
    {
        return is_dir($dir . '/dev/tests/acceptance');
    }

    public function root(): string
    {
        return $this->root;
    }
}
