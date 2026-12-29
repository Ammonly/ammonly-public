<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\EnginePicklistSchemaRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEnginePicklistSchemaRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Helper service for validating, formatting, and preparing picklist values persistence operations.
 */
final readonly class PicklistValuePersistenceHelper
{
    private EnginePicklistSchemaRepositoryInterface $picklistRepo;

    public function __construct(
        PDO $pdo,
        ?string $tablePrefix = null,
        ?EnginePicklistSchemaRepositoryInterface $picklistRepo = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolved);
        if ($tier === null || $tier->prefix() !== $resolved) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Allowed prefixes: p_, h_, c_, s_.', $resolved)
            );
        }

        $this->picklistRepo = $picklistRepo ?? new SqlEnginePicklistSchemaRepository($pdo, $tier->prefix());
    }

    /**
     * Validates label, short code format, and uniqueness of picklist value code.
     */
    public function validateValueInput(
        int     $picklistId,
        string  $label,
        string  $value,
        ?string $shortCode = null,
        ?int    $excludeId = null
    ): ?string {
        if ($label === '') {
            return 'Label is required.';
        }

        if ($shortCode !== null && preg_match('/\s/', $shortCode) === 1) {
            return 'Short code cannot contain whitespace.';
        }

        return $this->checkDuplicateValue($picklistId, $value, $excludeId);
    }

    /**
     * Checks if value code is already in use for the picklist.
     */
    public function checkDuplicateValue(int $picklistId, string $value, ?int $excludeId): ?string
    {
        if ($this->picklistRepo->picklistValueCodeExists($picklistId, $value, $excludeId)) {
            return $excludeId === null ? 'Value code already exists.' : 'Value code already in use.';
        }

        return null;
    }

    /**
     * Parses active boolean flag from body payload.
     *
     * @param array<string, mixed> $body
     */
    public function parseIsActive(array $body): int
    {
        if (!array_key_exists('is_active', $body) || $body['is_active'] === null) {
            return 1;
        }

        return $this->normalizeBooleanFlag($body['is_active']);
    }

    /**
     * Parses is_editable flag from request body.
     *
     * @param array<string, mixed> $body
     */
    public function parseIsEditable(array $body): int
    {
        if (!array_key_exists('is_editable', $body) || $body['is_editable'] === null) {
            return 1;
        }

        return $this->normalizeBooleanFlag($body['is_editable']);
    }

    /**
     * Resets default flag on all picklist items.
     */
    public function resetDefaultPicklistValue(int $picklistId): void
    {
        $this->picklistRepo->resetDefaultPicklistValues($picklistId);
    }

    /**
     * Fetches next sort order value.
     */
    public function fetchNextSortOrder(int $picklistId): int
    {
        return $this->picklistRepo->fetchNextPicklistSortOrder($picklistId);
    }

    /**
     * Generates a safe lowercase alphanumeric snake_case slug from a label.
     *
     * @param string $label Input label.
     * @return string Slugified identifier.
     */
    public function slugify(string $label): string
    {
        $slug = mb_strtolower($label, 'UTF-8');
        $slug = (string) preg_replace('/[^\w]+/u', '_', $slug);

        return trim($slug, '_') ?: 'val_' . time();
    }

    /**
     * Checks if a picklist is marked as a protected system picklist.
     *
     * @param int $picklistId Picklist primary key.
     * @return bool True if picklist is system.
     */
    public function isSystemPicklist(int $picklistId): bool
    {
        return $this->picklistRepo->isSystemPicklist($picklistId);
    }

    private function normalizeBooleanFlag(mixed $raw): int
    {
        return match (true) {
            is_bool($raw) => $raw ? 1 : 0,
            is_int($raw), is_float($raw) => ((int) $raw) === 1 ? 1 : 0,
            is_string($raw) => in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true) ? 1 : 0,
            default => 0,
        };
    }
}
