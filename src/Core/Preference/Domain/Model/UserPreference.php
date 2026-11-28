<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Aggregate Root representing an individual user preference setting.
 *
 * Stores typed key-value preferences within a hierarchical scope.
 *
 * @package App\Core\Preference\Domain\Model
 */
final readonly class UserPreference
{
    /**
     * UserPreference constructor.
     *
     * @param int|null        $id              Unique database record ID (null for new entity).
     * @param PreferenceScope $scope           Scope identifying the user, device, module, and entity.
     * @param string          $key             Preference key name.
     * @param mixed           $value           Typed preference value.
     * @param string|null     $createdAt       Creation timestamp string or null.
     * @param string|null     $updatedAt       Update timestamp string or null.
     */
    public function __construct(
        public ?int $id,
        public PreferenceScope $scope,
        public string $key,
        public mixed $value,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {
    }

    /**
     * Creates a new UserPreference aggregate.
     *
     * @param PreferenceScope $scope Preference scope.
     * @param string          $key   Preference key.
     * @param mixed           $value Preference value.
     * @return self New preference instance.
     */
    public static function create(PreferenceScope $scope, string $key, mixed $value): self
    {
        return new self(
            id: null,
            scope: $scope,
            key: $key,
            value: $value,
            createdAt: null,
            updatedAt: null,
        );
    }
}
