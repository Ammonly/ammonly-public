<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use Psr\Container\ContainerInterface;

/**
 * Dependency Injection container definitions for User Profile.
 *
 * @return array<string, mixed>
 */
return [
    SqlUserRepository::class => static fn(PDO $pdo): SqlUserRepository => new SqlUserRepository($pdo, 'c_'),
    UserRepositoryInterface::class => static fn(ContainerInterface $c): UserRepositoryInterface
        => $c->get(SqlUserRepository::class),
];

