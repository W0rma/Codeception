<?php

declare(strict_types=1);

namespace Codeception\Extension;

use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;

final class RunProcessTest extends Unit
{
    private string $pidFile;

    protected function _before(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Requires a POSIX shell');
        }
        $this->pidFile = tempnam(sys_get_temp_dir(), 'runprocess');
    }

    protected function _after(): void
    {
        if (isset($this->pidFile)) {
            @unlink($this->pidFile);
        }
    }

    #[DataProvider('commandProvider')]
    public function testStopProcessStopsProcessesStartedByTheShell(string $command): void
    {
        $extension = new RunProcess([0 => str_replace('{pidFile}', escapeshellarg($this->pidFile), $command)], []);

        $extension->runProcess();
        $pid = $this->waitForPid();
        $this->assertTrue($this->isRunning($pid), 'sleep was not started');

        $extension->stopProcess();
        $this->assertFalse($this->isRunning($pid), 'sleep is still running after the suite');
        $this->assertFalse($this->isRunning($this->waitForPid()), 'sleep was restarted and is still running after the suite');
    }

    /**
     * @return array<string, string[]>
     */
    public function commandProvider(): array
    {
        return [
            // "wait" prevents both shells from replacing themselves with their last command,
            // so "sleep" is a grandchild of the shell started by Symfony Process
            'grandchild' => ["cd . && sh -c 'sleep 30 & echo \$! > {pidFile}; wait'"],
            // the shell must not be able to restart "sleep" when it is stopped
            'restart loop' => ['while true; do sleep 30 & echo $! > {pidFile}; wait; done'],
        ];
    }

    private function waitForPid(): int
    {
        for ($i = 0; $i < 500; ++$i) {
            $pid = (int)trim((string)file_get_contents($this->pidFile));
            if ($pid > 0) {
                return $pid;
            }
            usleep(10000);
        }
        $this->fail('Process did not write its PID');
    }

    private function isRunning(int $pid): bool
    {
        if (is_dir('/proc')) {
            $stat = @file_get_contents("/proc/{$pid}/stat");
            // killed orphans stay zombies if PHP runs as PID 1
            return $stat !== false && preg_match('#^.*\) (\S) #s', $stat, $matches) && $matches[1] !== 'Z';
        }
        return posix_kill($pid, 0);
    }
}
