<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use Psr\Container\ContainerInterface;

/**
 * Dependency Injection container definitions for Workspace Profile.
 *
 * @return array<string, mixed>
 */
return [
    SqlUserRepository::class => static fn(PDO $pdo): SqlUserRepository
        => new SqlUserRepository($pdo, AppTier::fromProfile('workspace')->prefix()),
    UserRepositoryInterface::class => static fn(ContainerInterface $c): UserRepositoryInterface
        => $c->get(SqlUserRepository::class),
];

