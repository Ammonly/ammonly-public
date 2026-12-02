<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Command\SystemSelfTestConsoleCommand;
use App\Core\Updater\Exception\UpdaterException;
use ParseError;
use PhpToken;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Executes an isolated child-process PHP health check (`php -l` + `bin/yii system:self-test`) before update commit,
 * falling back cleanly to `PhpToken::tokenize(TOKEN_PARSE)` + in-process self-test when PHP-FPM disables `proc_open`.
 *
 * @package App\Core\Updater\Service
 */
final readonly class SubprocessHealthProbeService
{
    /**
     * @param (callable(list<string>, string, int): array{exit_code: int, output: string})|null $processRunner
     */
    public function __construct(
        private string $projectRoot,
        private int $timeoutSeconds = 15,
        private mixed $processRunner = null,
    ) {
    }

    /**
     * @param list<string> $modifiedRelativePaths
     */
    public function assertSystemHealthy(AppTier $tier, array $modifiedRelativePaths = []): void
    {
        $canSpawn = is_callable($this->processRunner) || function_exists('proc_open');
        $this->assertModifiedPhpFilesSyntaxValid($modifiedRelativePaths, $canSpawn);

        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $hasCliEntry = is_file($root . '/bin/yii') && is_file($root . '/vendor/autoload.php');
        if ($this->processRunner === null && !$hasCliEntry) {
            return;
        }

        if (!$canSpawn) {
            $this->runInProcessFallbackSelfTest($tier);

            return;
        }

        $phpCli = $this->resolvePhpCliBinary();
        $res = $this->executeChildProcess(
            [$phpCli, $root . '/bin/yii', 'system:self-test', '--profile=' . $tier->value],
            $this->projectRoot,
            max(3, $this->timeoutSeconds)
        );
        if ($res['exit_code'] !== 0) {
            $detail = $res['output'] !== '' ? $res['output'] : 'exit code ' . $res['exit_code'];
            throw new UpdaterException('Post-update subprocess health check failed: ' . $detail);
        }
    }

    /** @param list<string> $modifiedRelativePaths */
    private function assertModifiedPhpFilesSyntaxValid(array $modifiedRelativePaths, bool $canSpawn): void
    {
        $targets = $this->collectExistingPhpTargets($modifiedRelativePaths);
        if ($targets === []) {
            return;
        }
        if (!$canSpawn || ($this->processRunner === null && count($targets) > 16)) {
            foreach ($targets as [$absPath, $norm]) {
                $this->assertTokenParseSyntax($absPath, $norm);
            }
            return;
        }

        $phpCli = $this->resolvePhpCliBinary();
        foreach ($targets as [$absPath, $norm]) {
            $res = $this->executeChildProcess([$phpCli, '-l', $absPath], $this->projectRoot, 10);
            if ($res['exit_code'] !== 0) {
                throw new UpdaterException(sprintf(
                    'PHP syntax check failed in modified file "%s": %s',
                    $norm,
                    $res['output']
                ));
            }
        }
    }

    /**
     * @param list<string> $modifiedRelativePaths
     * @return list<array{0: string, 1: string}>
     */
    private function collectExistingPhpTargets(array $modifiedRelativePaths): array
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $targets = [];
        foreach ($modifiedRelativePaths as $relPath) {
            $norm = ltrim(str_replace('\\', '/', trim($relPath)), '/');
            $absPath = ($norm !== '' && str_ends_with(strtolower($norm), '.php')) ? $root . '/' . $norm : '';
            if ($absPath !== '' && is_file($absPath)) {
                $targets[] = [$absPath, $norm];
            }
        }
        return $targets;
    }

    private function assertTokenParseSyntax(string $absPath, string $normRelPath): void
    {
        try {
            PhpToken::tokenize((string) file_get_contents($absPath), TOKEN_PARSE);
        } catch (ParseError $e) {
            throw new UpdaterException(
                sprintf('PHP syntax check failed in modified file "%s": %s', $normRelPath, $e->getMessage()),
                0,
                $e
            );
        }
    }

    private function runInProcessFallbackSelfTest(AppTier $tier): void
    {
        $buffer = new BufferedOutput();
        $code = (new SystemSelfTestConsoleCommand($this->projectRoot))->run(
            new ArrayInput(['--profile' => $tier->value]),
            $buffer
        );
        if ($code !== 0) {
            throw new UpdaterException('Post-update health check failed: ' . trim($buffer->fetch()));
        }
    }

    private function resolvePhpCliBinary(): string
    {
        if (PHP_SAPI === 'cli') {
            return PHP_BINARY;
        }
        $candidate = rtrim(PHP_BINDIR, '/\\') . DIRECTORY_SEPARATOR . 'php';

        return is_file($candidate) ? $candidate : 'php';
    }

    /**
     * @param list<string> $command
     * @return array{exit_code: int, output: string}
     */
    private function executeChildProcess(array $command, string $cwd, int $timeoutSeconds): array
    {
        if (is_callable($this->processRunner)) {
            return ($this->processRunner)($command, $cwd, $timeoutSeconds);
        }

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($command, $descriptors, $pipes, $cwd);
        if (!is_resource($proc)) {
            throw new UpdaterException('Unable to spawn isolated PHP health-check child process.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        [$stdout, $stderr, $exitCode] = ['', '', -1];
        $deadline = microtime(true) + $timeoutSeconds;
        while (true) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exitCode = $status['exitcode'];
                break;
            }
            if (microtime(true) >= $deadline) {
                @proc_terminate($proc, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                @proc_close($proc);
                throw new UpdaterException('Subprocess health check timed out after ' . $timeoutSeconds . 's.');
            }
            usleep(20_000);
        }

        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closedCode = proc_close($proc);

        return [
            'exit_code' => $exitCode >= 0 ? $exitCode : $closedCode,
            'output'    => substr(trim($stderr !== '' ? $stderr : $stdout), 0, 500),
        ];
    }
}
