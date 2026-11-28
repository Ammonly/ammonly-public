<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Data Transfer Object defining a single architectural tier for installation.
 *
 * Loaded declaratively from profiles/{tier}/install.php configuration files.
 *
 * @package App\Core\Installer\Dto
 */
final readonly class TierInstallDefinition
{
    /**
     * TierInstallDefinition constructor.
     *
     * @param int                  $id               Numeric tier identifier (e.g. 1, 2, 3).
     * @param string               $name             Canonical tier machine name (e.g. 'panel', 'helpdesk', 'crm').
     * @param string               $label            Human-readable display name.
     * @param string               $prefix           Database table prefix with trailing underscore ('p_', 'h_', 'c_').
     * @param string               $usersTable       Target users records table.
     * @param string               $sessionTable     Target active session storage table.
     * @param string               $sessionCookie    Dedicated HTTP cookie name.
     * @param array<string, mixed> $defaultUser      Default user identity template.
     * @param string               $sqlDir           Relative path to tier SQL schema directory.
     * @param list<string>         $postInstallHooks List of class-names implementing PostInstallHookInterface.
     * @param string               $usersModuleName  Identity module machine name (e.g. 'users').
     * @param array<string, list<array<string, mixed>>> $seeds Baseline business domain seed definitions.
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $label,
        public string $prefix,
        public string $usersTable,
        public string $sessionTable,
        public string $sessionCookie,
        public array $defaultUser,
        public string $sqlDir,
        public array $postInstallHooks = [],
        public string $usersModuleName = 'users',
        public array $seeds = []
    ) {
    }

    /**
     * Instantiates DTO from raw configuration array.
     *
     * @param array<string, mixed> $config Raw configuration array from install.php.
     * @return self Populated instance.
     */
    public static function fromArray(array $config): self
    {
        $name = strtolower(trim((string) ($config['name'] ?? 'panel')));
        $module = (string) ($config['users_module'] ?? '');
        if ($module === '') {
            $module = \App\Core\Tier\Domain\Model\AppTier::tryFromProfile($name)?->usersModuleName() ?? 'users';
        }

        return new self(
            id: (int) ($config['id'] ?? 1),
            name: $name,
            label: (string) ($config['label'] ?? 'Panel'),
            prefix: (string) ($config['prefix'] ?? 'p_'),
            usersTable: (string) ($config['users_table'] ?? 'p_mod_users_records'),
            sessionTable: (string) ($config['session_table'] ?? 'p_mod_user_sessions'),
            sessionCookie: (string) ($config['session_cookie'] ?? 'ammonly_panel_sess'),
            defaultUser: (array) ($config['default_user'] ?? []),
            sqlDir: (string) ($config['sql_dir'] ?? 'profiles/' . $name . '/sql'),
            postInstallHooks: array_values(array_filter(
                (array) ($config['post_install'] ?? []),
                static fn (mixed $h): bool => is_string($h) && class_exists($h)
            )),
            usersModuleName: $module,
            seeds: (array) ($config['seeds'] ?? [])
        );
    }
}
