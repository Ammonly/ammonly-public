<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Contract\EngineCrossModuleRecordGatewayInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlEngineCrossModuleRecordGateway;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use Exception;
use PDO;

/**
 * Application service resolving comment author display identities and CBAC/BOLA parent-record access.
 */
final readonly class CommentAccessAndAuthorService
{
    private ?UserRepositoryInterface $userRepository;
    private ?EngineCrossModuleRecordGatewayInterface $recordGateway;

    public function __construct(
        mixed $userSource = null,
        mixed $dbSource = null,
        ?EngineCrossModuleRecordGatewayInterface $recordGateway = null,
    ) {
        $this->userRepository = $userSource instanceof UserRepositoryInterface ? $userSource : null;
        if ($recordGateway !== null) {
            $this->recordGateway = $recordGateway;
        } elseif ($dbSource instanceof EngineCrossModuleRecordGatewayInterface) {
            $this->recordGateway = $dbSource;
        } elseif ($dbSource instanceof PDO) {
            $this->recordGateway = new SqlEngineCrossModuleRecordGateway($dbSource);
        } else {
            $this->recordGateway = null;
        }
    }

    public function resolveAuthorName(PermissionContext $ctx): string
    {
        if ($ctx->isImpersonating() && trim($ctx->getRealUserName()) !== '') {
            return trim($ctx->getRealUserName());
        }
        $repoName = trim((string) ($this->userRepository?->findById($ctx->actorUserId)?->getUsername() ?? ''));
        if ($repoName !== '') {
            return $repoName;
        }
        $dbName = $this->lookupAuthorNameFromGateway($ctx);

        return $dbName !== '' ? $dbName : 'User #' . $ctx->actorUserId;
    }

    public function canAccessParentRecord(
        ?PermissionContext $ctx,
        string $module,
        int $recordId,
        ?PermissionGuard $guard,
        ?UniversalCrudServiceInterface $crudService,
        string $op = 'read',
    ): bool {
        if ($ctx === null || !$ctx->isAuthenticated() || $recordId <= 0 || !preg_match('/^[a-z0-9_]+$/', $module)) {
            return false;
        }
        if ($crudService !== null) {
            return $this->canAccessViaCrudService($ctx, $module, $recordId, $guard, $crudService, $op);
        }
        $recordData = ($guard !== null && $guard->canView($ctx, 'detail', $module))
            ? $this->loadTargetRecordMetadata($module, $recordId)
            : null;

        return $recordData !== null
            && $guard !== null
            && $guard->canRecord($ctx, $recordData + ['module_name' => $module], $op);
    }

    private function lookupAuthorNameFromGateway(PermissionContext $ctx): string
    {
        if ($this->recordGateway === null || $ctx->actorUserId <= 0) {
            return '';
        }
        $tier = AppTier::tryFromTierId($ctx->actorTierId) ?? (new TierPrefixResolver())->resolveTier();
        $row = $this->recordGateway->findRecordById($tier->usersTable(), $ctx->actorUserId, ['username']);

        return is_array($row) ? trim((string) ($row['username'] ?? '')) : '';
    }

    private function canAccessViaCrudService(
        PermissionContext $ctx,
        string $module,
        int $recordId,
        ?PermissionGuard $guard,
        UniversalCrudServiceInterface $crudService,
        string $op,
    ): bool {
        if ($crudService instanceof UniversalCrudService) {
            return $crudService->canAccessRecord($module, $recordId, $ctx, $op);
        }
        try {
            $record = $crudService->read($module, $recordId, $ctx);

            return $record !== [] && (
                $op === 'read'
                || $guard === null
                || $guard->canRecord($ctx, $record + ['module_name' => $module], $op)
            );
        } catch (Exception $e) {
            error_log('Comments parent record access check denied: ' . $e->getMessage());
            return false;
        }
    }

    /** @return array<string, mixed>|null */
    private function loadTargetRecordMetadata(string $module, int $recordId): ?array
    {
        $table = (new TierPrefixResolver())->resolvePrefix($module) . 'mod_' . $module . '_records';
        if ($this->recordGateway === null || !$this->recordGateway->hasColumn($table, 'id')) {
            return ['id' => $recordId, 'special_access' => 1];
        }
        $row = $this->recordGateway->findRecordById($table, $recordId, ['is_shared']);
        if ($row === null || (array_key_exists('special_access', $row) && (int) $row['special_access'] !== 1)) {
            return null;
        }

        return $row;
    }
}
