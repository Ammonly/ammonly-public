<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Infrastructure\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentHierarchyRollupRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentMentionCompanyScopeRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentMentionsRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentStructureMentionRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentTargetMetadataRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Infrastructure\Repository\SqlCommentHierarchyRollupRepository;
use App\Modules\Workspace\Start\Comments\Infrastructure\Repository\SqlCommentMentionCompanyScopeRepository;
use App\Modules\Workspace\Start\Comments\Infrastructure\Repository\SqlCommentMentionsRepository;
use App\Modules\Workspace\Start\Comments\Infrastructure\Repository\SqlCommentStructureMentionRepository;
use App\Modules\Workspace\Start\Comments\Infrastructure\Repository\SqlCommentTargetMetadataRepository;
use InvalidArgumentException;
use PDO;

/**
 * Infrastructure factory constructing SQL repositories from legacy connection bridges so
 * Application and Presentation layers remain strictly free of PDO and Sql*Repository dependencies.
 *
 * @package App\Modules\Workspace\Start\Comments\Infrastructure\Factory
 */
final readonly class CommentRepositoryFactory
{
    public static function createTargetMetadataRepository(
        mixed $connection,
        ?string $tablePrefix = null
    ): ?CommentTargetMetadataRepositoryInterface {
        if ($connection instanceof CommentTargetMetadataRepositoryInterface) {
            return $connection;
        }

        return $connection instanceof PDO
            ? new SqlCommentTargetMetadataRepository($connection, $tablePrefix)
            : null;
    }

    public static function createStructureMentionRepository(
        mixed $connection,
        ?AppTier $tier = null,
        ?string $tablePrefix = null
    ): ?CommentStructureMentionRepositoryInterface {
        if ($connection instanceof CommentStructureMentionRepositoryInterface) {
            return $connection;
        }

        return $connection instanceof PDO
            ? new SqlCommentStructureMentionRepository($connection, $tier, $tablePrefix)
            : null;
    }

    public static function createCompanyScopeRepository(
        mixed $connection
    ): ?CommentMentionCompanyScopeRepositoryInterface {
        if ($connection instanceof CommentMentionCompanyScopeRepositoryInterface) {
            return $connection;
        }

        return $connection instanceof PDO
            ? new SqlCommentMentionCompanyScopeRepository($connection)
            : null;
    }

    public static function createHierarchyRollupRepository(
        object $repositoryOrConnection,
        ?string $tablePrefix = null
    ): CommentHierarchyRollupRepositoryInterface {
        if ($repositoryOrConnection instanceof CommentHierarchyRollupRepositoryInterface) {
            return $repositoryOrConnection;
        }
        if ($repositoryOrConnection instanceof PDO) {
            return new SqlCommentHierarchyRollupRepository($repositoryOrConnection, $tablePrefix);
        }

        throw new InvalidArgumentException(
            'Expected CommentHierarchyRollupRepositoryInterface or PDO connection.'
        );
    }

    public static function createMentionsRepository(
        object $repositoryOrConnection,
        ?string $tablePrefix = null,
        ?string $tableUsers = null,
        ?string $tableStructure = null,
        ?string $tableRelStructure = null,
        ?string $tableComments = null
    ): CommentMentionsRepositoryInterface {
        if ($repositoryOrConnection instanceof CommentMentionsRepositoryInterface) {
            return $repositoryOrConnection;
        }
        if ($repositoryOrConnection instanceof PDO) {
            return new SqlCommentMentionsRepository(
                $repositoryOrConnection,
                $tablePrefix,
                $tableUsers,
                $tableStructure,
                $tableRelStructure,
                $tableComments
            );
        }

        throw new InvalidArgumentException(
            'Expected CommentMentionsRepositoryInterface or PDO connection.'
        );
    }
}
