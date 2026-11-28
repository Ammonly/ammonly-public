<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;
use Yiisoft\FriendlyException\FriendlyExceptionInterface;

/**
 * Permission Denied Domain Exception.
 *
 * Thrown by PermissionGuard when the actor lacks the required access
 * level for the requested operation on the given module.
 *
 * @package App\Core\Engine\Domain\Exception
 */
final class PermissionDeniedException extends RuntimeException implements FriendlyExceptionInterface
{
    /**
     * Creates a superuser-required exception for a module.
     *
     * @param string $moduleName The module that requires superuser access.
     * @return self Configured exception instance.
     */
    public static function superuserRequired(string $moduleName): self
    {
        return new self(
            sprintf('Module "%s" requires superuser privileges.', $moduleName)
        );
    }

    /**
     * Creates an owner scope exception when actor does not own the record.
     *
     * @param string $moduleName The module where the access was denied.
     * @param int    $recordId   The record ID that the actor does not own.
     * @return self Configured exception instance.
     */
    public static function ownerRequired(string $moduleName, int $recordId): self
    {
        return new self(
            sprintf('Access denied to record #%d in module "%s": not the record owner.', $recordId, $moduleName)
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getName(): string
    {
        return 'Access Denied (CBAC Permission Guard)';
    }

    /**
     * {@inheritdoc}
     */
    public function getSolution(): string
    {
        return 'Verify the actor capabilities across the four CBAC pillars: Module Access Level, '
            . 'Profile Permissions, Action Catalog, and Record Ownership/Structure Sharing.';
    }
}
