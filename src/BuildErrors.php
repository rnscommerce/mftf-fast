<?php
declare(strict_types=1);

namespace MftfFast;

use Magento\FunctionalTestingFramework\Util\GenerationErrorHandler;
use ReflectionProperty;

/**
 * The errors MFTF raises while it builds a handler from the XML and carries on
 * from. A restored handler is not built, so they are kept with its snapshot
 * and raised again by a run that generates from it.
 */
final class BuildErrors
{
    /** @var array<string, list<array{0:string,1:string,2:string,3:bool}>> by handler class: type, name, message, generated */
    private static array $raised = [];

    private static bool $watching = false;

    /**
     * Notes every error raised inside the getInstance of one of these handlers.
     *
     * @param list<string> $handlers
     */
    public static function watch(array $handlers): void
    {
        if (self::$watching || !class_exists(GenerationErrorHandler::class)) {
            return;
        }
        self::$watching = true;
        $watcher = new class ($handlers) extends GenerationErrorHandler {
            /** @param list<string> $handlers */
            public function __construct(private array $handlers)
            {
            }

            public function addError($type, $entityName, $message, $generated = false)
            {
                // A suite is built out of tests, so the innermost is the one being built.
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                    if ($frame['function'] === 'getInstance' && in_array($frame['class'] ?? '', $this->handlers, true)) {
                        BuildErrors::note($frame['class'], [$type, $entityName, $message, $generated]);
                        break;
                    }
                }
                parent::addError($type, $entityName, $message, $generated);
            }
        };
        (new ReflectionProperty(GenerationErrorHandler::class, 'instance'))->setValue(null, $watcher);
    }

    /** @param array{0:string,1:string,2:string,3:bool} $error */
    public static function note(string $handler, array $error): void
    {
        self::$raised[$handler][] = $error;
    }

    /** @return list<array{0:string,1:string,2:string,3:bool}> */
    public static function of(string $handler): array
    {
        return self::$raised[$handler] ?? [];
    }

    /**
     * Raises them as MFTF did, and writes each to mftf.log, where its summary sends people.
     *
     * @param list<array{0:string,1:string,2:string,3:bool}> $errors
     */
    public static function raise(array $errors): void
    {
        $logged = [];
        foreach ($errors as [$type, $name, $message, $generated]) {
            GenerationErrorHandler::getInstance()->addError($type, $name, $message, $generated);
            if (!isset($logged[$message])) {
                $logged[$message] = true;
                \Magento\FunctionalTestingFramework\Util\Logger\LoggingUtil::getInstance()->getLogger(self::class)->error($message);
            }
        }
    }

    /**
     * What MFTF's AnnotationExtractor raises over tests that share a story and
     * title, or a test case id and title. Read off the tests rather than kept,
     * since an edit to one test settles or starts it for another.
     *
     * @param array<string, object> $tests
     * @return list<array{0:string,1:string,2:string,3:bool}>
     */
    public static function sharedTitles(array $tests): array
    {
        $byStory = [];
        $byTitle = [];
        foreach ($tests as $name => $test) {
            $annotations = $test->getAnnotations();
            $title = $annotations['title'][0] ?? null;
            if ($title === null) {
                continue;
            }
            $byTitle[$title][] = $name;
            if (isset($annotations['stories'][0])) {
                $byStory[$annotations['stories'][0] . '/' . $title][] = $name;
            }
        }
        $errors = [];
        foreach (['Story and Title annotation' => $byStory, 'TestCaseId and Title' => $byTitle] as $what => $groups) {
            foreach ($groups as $names) {
                if (count($names) < 2) {
                    continue;
                }
                $message = "{$what} pairs is not unique in Tests '" . implode("', '", $names) . "'\n";
                foreach ($names as $name) {
                    $errors[] = ['test', (string) $name, $message, true];
                }
            }
        }
        return $errors;
    }
}
