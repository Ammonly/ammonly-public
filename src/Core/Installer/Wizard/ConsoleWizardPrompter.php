<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Wizard;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\InstallerException;
use App\Core\Installer\Service\InstallerFileSystemHelper;
use Closure;

/**
 * Low-level terminal I/O prompter for the Console Installer TUI, supporting default values,
 * hidden secret entry (`stty -echo` with guaranteed `finally` restoration), and strong password generation.
 */
final class ConsoleWizardPrompter
{
    private const string UPPER_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    private const string LOWER_CHARS = 'abcdefghijkmnopqrstuvwxyz';
    private const string DIGIT_CHARS = '23456789';
    private const string SYMBOL_CHARS = '!@#$%&*';
    private const string AUTO_PW_ALPHABET =
        self::UPPER_CHARS . self::LOWER_CHARS . self::DIGIT_CHARS . self::SYMBOL_CHARS;

    /** @var resource */
    private $inputStream;

    /** @var resource */
    private $outputStream;

    private ?Closure $echoToggleCallback;

    private bool $echoWarningShown = false;

    /**
     * @param resource|null                $inputStream
     * @param resource|null                $outputStream
     * @param (callable(bool): mixed)|null $echoToggleCallback Optional TTY echo controller.
     */
    public function __construct($inputStream = null, $outputStream = null, ?callable $echoToggleCallback = null)
    {
        $this->inputStream = is_resource($inputStream) ? $inputStream : STDIN;
        $this->outputStream = is_resource($outputStream) ? $outputStream : STDOUT;
        $this->echoToggleCallback = $echoToggleCallback !== null ? Closure::fromCallable($echoToggleCallback) : null;
    }

    public function writeln(string $text): void
    {
        fwrite($this->outputStream, $text . "\n");
    }

    public function ask(string $prompt, string $default): string
    {
        $suffix = $default !== '' ? " [{$default}]" : '';
        fwrite($this->outputStream, "  {$prompt}{$suffix}: ");
        $line = fgets($this->inputStream);
        if ($line === false) {
            return $default;
        }
        $trimmed = trim($line);

        return $trimmed !== '' ? $trimmed : $default;
    }

    public function askRequired(string $prompt): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $val = $this->ask($prompt, '');
            if ($val !== '') {
                return $val;
            }
            if (feof($this->inputStream)) {
                break;
            }
        }

        throw new InstallerException(sprintf("Required input '%s' was not provided.", $prompt));
    }

    public function askSecret(string $prompt): string
    {
        $ttyControlled = $this->setTerminalEcho(false);
        if (!$ttyControlled && !$this->echoWarningShown) {
            $this->echoWarningShown = true;
            fwrite(
                $this->outputStream,
                "  [WARN] Terminal echo suppression unavailable (non-TTY or stty failure); fallback active.\n"
            );
        }
        fwrite($this->outputStream, "  {$prompt}: ");
        try {
            $line = fgets($this->inputStream);
        } finally {
            if ($ttyControlled) {
                $this->setTerminalEcho(true);
                fwrite($this->outputStream, "\n");
            }
        }

        return $line !== false ? trim($line, "\r\n") : '';
    }

    public function askSecretRequired(string $prompt): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $val = $this->askSecret($prompt);
            if ($val !== '') {
                return $val;
            }
            if (feof($this->inputStream)) {
                break;
            }
        }

        throw new InstallerException(sprintf("Required secret '%s' was not provided.", $prompt));
    }

    public function meetsPasswordPolicy(string $password): bool
    {
        return strlen($password) >= 8
            && preg_match('/[A-Z]/', $password) === 1
            && preg_match('/[a-z]/', $password) === 1
            && preg_match('/\d/', $password) === 1;
    }

    public function generateStrongPassword(): string
    {
        $maxIdx = strlen(self::AUTO_PW_ALPHABET) - 1;
        $chars = [
            self::UPPER_CHARS[random_int(0, strlen(self::UPPER_CHARS) - 1)],
            self::LOWER_CHARS[random_int(0, strlen(self::LOWER_CHARS) - 1)],
            self::DIGIT_CHARS[random_int(0, strlen(self::DIGIT_CHARS) - 1)],
            self::SYMBOL_CHARS[random_int(0, strlen(self::SYMBOL_CHARS) - 1)],
        ];
        for ($i = 0; $i < 12; $i++) {
            $chars[] = self::AUTO_PW_ALPHABET[random_int(0, $maxIdx)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    private function setTerminalEcho(bool $enabled): bool
    {
        if ($this->echoToggleCallback !== null) {
            $result = ($this->echoToggleCallback)($enabled);
            return $result !== false;
        }
        $isTty = PHP_OS_FAMILY !== 'Windows'
            && function_exists('stream_isatty')
            && function_exists('system')
            && (bool) InstallerFileSystemHelper::invokeQuietly(fn(): bool => stream_isatty($this->inputStream));
        if (!$isTty) {
            return false;
        }

        $exitCode = 1;
        InstallerFileSystemHelper::invokeQuietly(
            static function () use ($enabled, &$exitCode): void {
                system($enabled ? 'stty echo 2>/dev/null' : 'stty -echo 2>/dev/null', $exitCode);
            }
        );

        return $exitCode === 0;
    }
}
