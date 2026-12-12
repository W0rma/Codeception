<?php

declare(strict_types=1);

namespace Codeception\Extension;

use BadMethodCallException;
use Codeception\Events;
use Codeception\Exception\ExtensionException;
use Codeception\Extension;
use Symfony\Component\Process\Process;

use function array_map;
use function array_reverse;
use function class_exists;
use function file_get_contents;
use function glob;
use function implode;
use function is_int;
use function preg_split;
use function sleep;
use function trim;

/**
 * Extension to start and stop processes per suite.
 * Can be used to start/stop selenium server, chromedriver, etc.
 * Each command is executed only once, at the beginning of the test suite. To execute a command before each test, see [Before/After Attributes](https://codeception.com/docs/AdvancedUsage#BeforeAfter-Attributes).
 *
 * Can be enabled in suite config:
 *
 * ```yaml
 * # Acceptance.suite.yml
 * extensions:
 *     enabled:
 *         - Codeception\Extension\RunProcess:
 *             - chromedriver
 * ```
 *
 * Multiple parameters can be passed as array:
 *
 * ```yaml
 * # Acceptance.suite.yml
 * extensions:
 *     enabled:
 *         - Codeception\Extension\RunProcess:
 *             - php -S 127.0.0.1:8000 -t tests/data/app
 *             - java -jar ~/selenium-server.jar
 * ```
 *
 * In the end of a suite all launched processes will be stopped. On POSIX systems the processes started by them
 * are sent a SIGTERM as well.
 *
 * To wait for the process to be launched use the `sleep` option. In this case you need configuration to be specified as object:
 *
 * ```yaml
 * extensions:
 *     enabled:
 *         - Codeception\Extension\RunProcess:
 *             0: php -S 127.0.0.1:8000 -t tests/data/app
 *             1: java -jar ~/selenium-server.jar
 *             sleep: 5 # wait 5 seconds for the processes to boot
 * ```
 *
 * HINT: You can use different configurations per environment.
 */
class RunProcess extends Extension
{
    /**
     * @var array<int|string, mixed>
     */
    protected array $config = ['sleep' => 0];

    /**
     * @var array<string, string>
     */
    protected static array $events = [
        Events::SUITE_BEFORE => 'runProcess',
        Events::SUITE_AFTER => 'stopProcess'
    ];

    /**
     * @var Process[]
     */
    private array $processes = [];

    public function _initialize(): void
    {
        if (!class_exists(Process::class)) {
            throw new ExtensionException($this, 'symfony/process package is required');
        }
    }

    public function runProcess(): void
    {
        $this->processes = [];
        foreach ($this->config as $key => $command) {
            if (!$command) {
                continue;
            }
            if (!is_int($key)) {
                continue; // configuration options
            }
            $process = Process::fromShellCommandline($command, $this->getRootDir(), null, null, null);
            $process->start();
            $this->processes[] = $process;
            $this->output->debug('[RunProcess] Starting ' . $command);
        }
        sleep($this->config['sleep']);
    }

    public function __destruct()
    {
        $this->stopProcess();
    }

    public function stopProcess(): void
    {
        foreach (array_reverse($this->processes) as $process) {
            /** @var Process $process */
            if (!$process->isRunning()) {
                continue;
            }
            $this->output->debug('[RunProcess] Stopping ' . $process->getCommandLine());
            // collect the process tree first, a shell still running could react on its children being stopped
            $descendantPids = $this->getDescendantPids($process->getPid());
            $process->stop();
            foreach ($descendantPids as $descendantPid) {
                // use the shell builtin, the kill binary is not installed in all Docker images
                Process::fromShellCommandline('kill ' . $descendantPid)->run();
            }
        }
        $this->processes = [];
    }

    /**
     * On POSIX systems the command is run by "sh -c", so the started program can be a child
     * of the shell which keeps running when only the shell is stopped.
     *
     * @return int[] parents before their children
     */
    private function getDescendantPids(?int $pid): array
    {
        if ($pid === null || DIRECTORY_SEPARATOR === '\\') {
            return []; // on Windows Process::stop() already terminates the whole process tree
        }
        $descendantPids = [];
        foreach ($this->getChildPids($pid) as $childPid) {
            $descendantPids = [...$descendantPids, $childPid, ...$this->getDescendantPids($childPid)];
        }
        return $descendantPids;
    }

    /**
     * @return int[]
     */
    private function getChildPids(int $pid): array
    {
        // pgrep is not installed in Debian based Docker images, so use procfs if available
        $childrenFiles = glob("/proc/{$pid}/task/*/children") ?: [];
        if ($childrenFiles !== []) {
            $output = implode(' ', array_map(
                fn(string $file): string => (string)@file_get_contents($file),
                $childrenFiles
            ));
        } else {
            $pgrep = new Process(['pgrep', '-P', (string)$pid]);
            if ($pgrep->run() === 127) {
                $this->output->debug('[RunProcess] pgrep not found, processes started by the command are not stopped');
            }
            $output = $pgrep->getOutput();
        }
        return array_map('intval', preg_split('#\s+#', trim($output), -1, PREG_SPLIT_NO_EMPTY));
    }

    /**
     * Disable the deserialization of the class to prevent attacker executing
     * code by leveraging the __destruct method.
     *
     * @see https://owasp.org/www-community/vulnerabilities/PHP_Object_Injection
     */
    public function __sleep()
    {
        throw new BadMethodCallException('Cannot serialize ' . self::class);
    }

    /**
     * Disable the deserialization of the class to prevent attacker executing
     * code by leveraging the __destruct method.
     *
     * @see https://owasp.org/www-community/vulnerabilities/PHP_Object_Injection
     */
    public function __wakeup()
    {
        throw new BadMethodCallException('Cannot unserialize ' . self::class);
    }
}
