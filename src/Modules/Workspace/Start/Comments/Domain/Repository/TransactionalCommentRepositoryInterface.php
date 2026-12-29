<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract providing atomic transactional execution for comment writes.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Repository
 */
interface TransactionalCommentRepositoryInterface
{
    /**
     * Executes the provided callback within a database transaction, rolling back on any failure.
     *
     * @template T
     * @param callable(): T $operation Operation to execute atomically.
     * @return T
     */
    public function runInTransaction(callable $operation): mixed;
}
