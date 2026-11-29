<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Wizard\ConsoleWizardPrompter;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Resolves initial user credentials from CLI arguments, interactive input, or installer configuration.
 *
 * @package App\Core\Installer\Service
 */
class InitialUserInputResolver
{
    private const string DEFAULT_ADMIN_EMAIL = 'admin@localhost.localdomain';
    /**
     * Resolves initial user configuration for target profile.
     *
     * @param array<string, mixed>                     $cliOptions       Parsed CLI options from getopt.
     * @param array<string, mixed>                     $configUsers      Fallback user configuration.
     * @param string                                   $profile          Installation profile.
     * @param bool                                     $interactive      Whether interactive prompts requested.
     * @param resource|null                            $inputStream      Input stream for CLI prompts.
     * @param resource|null                            $outputStream     Output stream for CLI prompts.
     * @param array<string, \App\Core\Installer\Dto\TierInstallDefinition> $tierDefinitions Available tier definitions.
     * @return array<string, string> Resolved user parameters.
     */
    public function resolve(
        array $cliOptions,
        array $configUsers,
        string $profile,
        bool $interactive = false,
        mixed $inputStream = null,
        mixed $outputStream = null,
        array $tierDefinitions = []
    ): array {
        if ($tierDefinitions === []) {
            $rootDir = dirname(__DIR__, 4);
            $tierDefinitions = (new TierInstallCatalog())->discover($rootDir);
        }

        $defaults = $this->extractDefaults($configUsers, $cliOptions, $tierDefinitions);

        if (!$interactive) {
            return $defaults;
        }

        $in = is_resource($inputStream) ? $inputStream : STDIN;
        $out = is_resource($outputStream) ? $outputStream : STDOUT;

        fwrite($out, "\n--- Ammonly Initial Users Configuration ---\n");
        fwrite($out, "Enter credentials for initial accounts (press ENTER to accept default):\n\n");

        $resolved = [];
        $tier = AppTier::tryFromProfile($profile);
        $activeTier = $tierDefinitions[strtolower($profile)]
            ?? ($tier !== null ? ($tierDefinitions[$tier->profileName()] ?? null) : null);

        if ($activeTier !== null) {
            $name = $activeTier->name;
            $label = $activeTier->label;
            $uDef = (string) ($profile === 'admin'
                ? ($defaults['admin_user'] ?? 'admin')
                : ($defaults[$name . '_user'] ?? 'admin'));
            $eDef = (string) ($profile === 'admin'
                ? ($defaults['admin_email'] ?? self::DEFAULT_ADMIN_EMAIL)
                : ($defaults[$name . '_email'] ?? self::DEFAULT_ADMIN_EMAIL));
            $pDef = (string) ($defaults[$name . '_pass'] ?? '');

            $userVal = $this->prompt($in, $out, "{$label} - username", $uDef);
            $emailVal = $this->prompt($in, $out, "{$label} - email", $eDef);
            $passVal = $this->promptSecret($in, $out, "{$label} - password", $pDef);

            $resolved[$name . '_user'] = $userVal;
            $resolved[$name . '_email'] = $emailVal;
            $resolved[$name . '_pass'] = $passVal;

            if ($name === 'panel') {
                $resolved['admin_user'] = $userVal;
                $resolved['admin_email'] = $emailVal;
                $resolved['admin_pass'] = $passVal;
            }
        } else {
            $label = ($tier ?? AppTier::from('panel'))->displayName();
            $panelUser = (string) ($defaults['panel_user'] ?? $defaults['admin_user'] ?? 'panel');
            $panelEmail = (string) (
                $defaults['panel_email'] ?? $defaults['admin_email'] ?? self::DEFAULT_ADMIN_EMAIL
            );
            $panelPass = (string) ($defaults['panel_pass'] ?? $defaults['admin_pass'] ?? '');
            $resolved['panel_user'] = $this->prompt($in, $out, "{$label} - username", $panelUser);
            $resolved['panel_email'] = $this->prompt($in, $out, "{$label} - email", $panelEmail);
            $resolved['panel_pass'] = $this->promptSecret($in, $out, "{$label} - password", $panelPass);
            $resolved['admin_user'] = $resolved['panel_user'];
            $resolved['admin_email'] = $resolved['panel_email'];
            $resolved['admin_pass'] = $resolved['panel_pass'];
        }

        $agentUser = (string) ($defaults['agent_user'] ?? '');
        $agentEmail = (string) ($defaults['agent_email'] ?? '');
        $agentPass = (string) ($defaults['agent_pass'] ?? '');
        $resolved['agent_user'] = $this->prompt($in, $out, 'Test agent username', $agentUser);
        $resolved['agent_email'] = $this->prompt($in, $out, 'Test agent email', $agentEmail);
        $resolved['agent_pass'] = $this->promptSecret($in, $out, 'Test agent password', $agentPass);

        fwrite($out, "\n");
        return array_merge($defaults, $resolved);
    }

    /**
     * Extracts default values from CLI options and installer configuration.
     *
     * @param array<string, mixed>                                         $configUsers
     * @param array<string, mixed>                                         $cliOptions
     * @param array<string, \App\Core\Installer\Dto\TierInstallDefinition> $tierDefinitions
     * @return array<string, string>
     */
    private function extractDefaults(
        array $configUsers,
        array $cliOptions,
        array $tierDefinitions
    ): array {
        $defaults = [];
        $defaultAdminPass = '';
        $defaultAgentPass = '';

        foreach ($tierDefinitions as $tierDef) {
            $name = $tierDef->name;
            $cfg = is_array($configUsers[$name] ?? null) ? $configUsers[$name] : [];
            $defUser = $tierDef->defaultUser;

            $u = (string) ($cliOptions[$name . '-user'] ?? $cfg['username'] ?? ($defUser['username'] ?? $name));
            $e = (string) (
                $cliOptions[$name . '-email'] ?? $cfg['email'] ?? ($defUser['email'] ?? "{$name}@localhost.localdomain")
            );
            $p = (string) ($cliOptions[$name . '-pass'] ?? $cfg['password'] ?? $defaultAdminPass);

            $defaults[$name . '_user'] = $u;
            $defaults[$name . '_email'] = $e;
            $defaults[$name . '_pass'] = $p;
        }

        // Backward compatibility mappings for legacy callers and tests
        $adminCfg = is_array($configUsers['admin'] ?? null) ? $configUsers['admin'] : [];
        $defaults['admin_user'] = (string) ($cliOptions['admin-user'] ?? $adminCfg['username'] ?? 'admin');
        $defaults['admin_email'] = (string) (
            $cliOptions['admin-email'] ?? $adminCfg['email'] ?? self::DEFAULT_ADMIN_EMAIL
        );
        $defaults['admin_pass'] = (string) (
            $cliOptions['admin-pass'] ?? $adminCfg['password'] ?? $defaultAdminPass
        );

        $agentCfg = is_array($configUsers['agent'] ?? null) ? $configUsers['agent'] : [];
        $defaults['agent_user'] = (string) ($cliOptions['agent-user'] ?? $agentCfg['username'] ?? '');
        $defaults['agent_email'] = (string) ($cliOptions['agent-email'] ?? $agentCfg['email'] ?? '');
        $defaults['agent_pass'] = (string) ($cliOptions['agent-pass'] ?? $agentCfg['password'] ?? $defaultAgentPass);

        return $defaults;
    }

    /**
     * Prompts for a single CLI field with default value fallback.
     *
     * @param resource $in
     * @param resource $out
     * @param string $label
     * @param string $default
     * @return string
     */
    private function prompt(mixed $in, mixed $out, string $label, string $default): string
    {
        fwrite($out, sprintf("  -> %s [%s]: ", $label, $default));
        $line = fgets($in);
        if ($line === false) {
            return $default;
        }

        $trimmed = trim($line);
        return $trimmed !== '' ? $trimmed : $default;
    }

    /**
     * Prompts for a password without rendering pre-configured defaults in cleartext and suppressing TTY echo.
     *
     * @param resource $in
     * @param resource $out
     */
    private function promptSecret(mixed $in, mixed $out, string $label, string $default): string
    {
        $mask = $default !== '' ? '[configured]' : '[hidden]';
        $prompter = new ConsoleWizardPrompter($in, $out);
        $entered = $prompter->askSecret("-> {$label} {$mask}");

        return $entered !== '' ? $entered : $default;
    }
}
