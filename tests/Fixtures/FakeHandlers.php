<?php

declare(strict_types=1);

// MFTF is supplied by the project under test, not by this package, so the test
// suite stands in the classes bin/mftf-fast needs: the command list, the one
// handler the fake command builds, and what it configures. Guarded so a real install always wins.

namespace Magento\FunctionalTestingFramework\Test\Objects;

if (!class_exists(TestObject::class, false)) {
    final class TestObject
    {
        /** @param array<string, list<string>> $annotations */
        public function __construct(private array $annotations)
        {
        }

        /** @return array<string, list<string>> */
        public function getAnnotations(): array
        {
            return $this->annotations;
        }
    }
}

namespace Magento\FunctionalTestingFramework\Test\Handlers;

use Magento\FunctionalTestingFramework\Test\Objects\TestObject;
use Magento\FunctionalTestingFramework\Util\GenerationErrorHandler;

if (!class_exists(TestObjectHandler::class, false)) {
    /**
     * Same shape as MFTF's: the singleton is assigned before it is initialised,
     * so a throw mid-parse leaves a live instance with an empty registry.
     */
    final class TestObjectHandler
    {
        private static ?self $testObjectHandler = null;

        /** @var array<string,mixed> */
        private array $tests = [];

        public static function getInstance(string $die = ''): self
        {
            if (!self::$testObjectHandler) {
                self::$testObjectHandler = new self();
                self::$testObjectHandler->initTestData($die);
            }
            return self::$testObjectHandler;
        }

        private function initTestData(string $die): void
        {
            if ($die === 'error') {
                throw new \Error('Class "DOMDocument" not found');
            }
            if ($die === 'exception') {
                throw new \RuntimeException('Unable to parse test XML');
            }
            $this->tests = ['AdminLoginSuccessfulTest' => new TestObject(['stories' => ['Login'], 'title' => ['[NO TESTCASEID]: Login']])];
            if ($die === 'shared') {
                $this->tests['AdminLoginAgainTest'] = $this->tests['AdminLoginSuccessfulTest'];
                foreach (array_keys($this->tests) as $name) {
                    GenerationErrorHandler::getInstance()->addError('test', $name, 'shared', true);
                }
            }
            if ($die === 'unreadable') {
                GenerationErrorHandler::getInstance()->addError('test', 'AdminBrokenTest', 'Unable to parse test AdminBrokenTest');
            }
        }
    }
}

namespace Magento\FunctionalTestingFramework\Config;

if (!class_exists(MftfApplicationConfig::class, false)) {
    final class MftfApplicationConfig
    {
        const GENERATION_PHASE = 'generation';
        const EXECUTION_PHASE = 'execution';

        private static ?self $MFTF_APPLICATION_CONTEXT = null;

        private function __construct(private string $phase)
        {
        }

        /** The first to configure wins, as in MFTF. */
        public static function create(string $phase): void
        {
            self::$MFTF_APPLICATION_CONTEXT ??= new self($phase);
        }

        public function getPhase(): string
        {
            return $this->phase;
        }
    }
}

namespace Magento\FunctionalTestingFramework\Util\Logger;

if (!class_exists(LoggingUtil::class, false)) {
    /** Prints what MFTF writes to mftf.log. */
    final class LoggingUtil
    {
        public static function getInstance(): self
        {
            return new self();
        }

        public function getLogger(string $class): self
        {
            return $this;
        }

        public function error(string $message): void
        {
            echo 'logged: ', trim($message), PHP_EOL;
        }
    }
}

namespace Magento\FunctionalTestingFramework\Util;

if (!class_exists(GenerationErrorHandler::class, false)) {
    class GenerationErrorHandler
    {
        private static $instance;

        private $errors = [];

        public static function getInstance()
        {
            return self::$instance ??= new GenerationErrorHandler();
        }

        private function __construct()
        {
        }

        public function addError($type, $entityName, $message, $generated = false)
        {
            $this->errors[$type][$entityName][] = $message;
        }

        public function getAllErrors()
        {
            return $this->errors;
        }
    }
}

if (!class_exists(ModulePathExtractor::class, false)) {
    final class ModulePathExtractor
    {
        /** @var array<string, string> */
        private array $testModulePaths = [];
    }
}

if (!class_exists(ModuleResolver::class, false)) {
    /** Same shape as MFTF's: the instance is asked only while nothing has set the list. */
    final class ModuleResolver
    {
        private static ?self $instance = null;

        /** @var list<string>|null */
        protected $enabledModules = null;

        /** @var list<string>|null */
        protected $enabledModulePaths = null;

        /** @var array<string, string>|null */
        protected $enabledModuleNameAndPaths = null;

        public static function getInstance(): self
        {
            return self::$instance ??= new self();
        }

        /** @return list<string> */
        public function getEnabledModules(): array
        {
            if (isset($this->enabledModules)) {
                return $this->enabledModules;
            }
            throw new \RuntimeException('Cannot retrieve API token with credentials.');
        }
    }
}

namespace Magento\FunctionalTestingFramework;

if (!class_exists(ObjectManagerFactory::class, false)) {
    /** Keeps what it is configured with, over MFTF's own di.xml, which sets appMode to developer. */
    final class ObjectManagerFactory
    {
        private static ?self $instance = null;

        public string $appMode = 'developer';

        public static function getObjectManager(): self
        {
            return self::$instance ??= new self();
        }

        /** @param array<string, array{arguments: array{appMode: string}}> $configuration */
        public function configure(array $configuration): void
        {
            $this->appMode = $configuration[Config\ValidationState::class]['arguments']['appMode'];
        }

        /** A reader that finds no files, so an index can be made of none. */
        public function create(string $class): object
        {
            return new class {
                private string $fileName = '';
                private string $defaultScope = '';
                private object $fileResolver;

                public function __construct()
                {
                    $this->fileResolver = new class {
                        public function get(string $fileName, string $scope): \ArrayIterator
                        {
                            return new \ArrayIterator([]);
                        }
                    };
                }
            };
        }
    }
}

namespace Magento\FunctionalTestingFramework\Console;

use Magento\FunctionalTestingFramework\Config\MftfApplicationConfig;
use Magento\FunctionalTestingFramework\ObjectManagerFactory;
use Magento\FunctionalTestingFramework\Test\Handlers\TestObjectHandler;
use Magento\FunctionalTestingFramework\Util\GenerationErrorHandler;
use Magento\FunctionalTestingFramework\Util\ModuleResolver;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

if (!class_exists(CommandList::class, false)) {
    final class CommandList
    {
        /** @return list<Command> */
        public function getCommands(): array
        {
            $generate = new class ('generate:tests') extends Command {
                protected function configure(): void
                {
                    $this->addOption('die', null, InputOption::VALUE_REQUIRED, '', '');
                }

                protected function execute(InputInterface $input, OutputInterface $output): int
                {
                    MftfApplicationConfig::create(MftfApplicationConfig::GENERATION_PHASE);
                    $die = (string) $input->getOption('die');
                    TestObjectHandler::getInstance($die);
                    foreach (GenerationErrorHandler::getInstance()->getAllErrors()['test'] ?? [] as $name => $messages) {
                        $output->writeln($name . ': ' . count($messages));
                    }
                    if ($die === 'errors' || GenerationErrorHandler::getInstance()->getAllErrors() !== []) {
                        $output->writeln('Generate Tests Command Run (with errors)');
                        return Command::FAILURE;
                    }
                    $output->writeln('Generate Tests Command Run');
                    return Command::SUCCESS;
                }
            };
            $modules = new class ('modules:enabled') extends Command {
                protected function execute(InputInterface $input, OutputInterface $output): int
                {
                    $output->writeln(implode(',', ModuleResolver::getInstance()->getEnabledModules()));
                    return Command::SUCCESS;
                }
            };
            $appMode = new class ('app:mode') extends Command {
                protected function execute(InputInterface $input, OutputInterface $output): int
                {
                    $output->writeln(ObjectManagerFactory::getObjectManager()->appMode);
                    return Command::SUCCESS;
                }
            };
            // As run:test does: it configures the run first, then generates.
            $run = new class ('run:test') extends Command {
                protected function configure(): void
                {
                    $this->addOption('skip-generate', 'k');
                }

                protected function execute(InputInterface $input, OutputInterface $output): int
                {
                    MftfApplicationConfig::create(MftfApplicationConfig::EXECUTION_PHASE);
                    if (!$input->getOption('skip-generate')) {
                        $this->getApplication()->find('generate:tests')->run(new ArrayInput([]), $output);
                    }
                    return GenerationErrorHandler::getInstance()->getAllErrors() === [] ? Command::SUCCESS : Command::FAILURE;
                }
            };
            return [$generate, $modules, $appMode, $run];
        }
    }
}
