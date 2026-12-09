<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Event\RecordReadEvent;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Universal Record Reader.
 *
 * Handles reading records, resolving levels, ownership checks, enrichment, and favorites.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class UniversalRecordReader
{
    /** @var list<string> Sensitive credential columns never exposed unless explicitly declared as FieldMetadata. */
    private const array SENSITIVE_CREDENTIAL_COLUMNS = [
        'password_hash', 'password', 'mfa_secret', 'mfa_backup_codes', 'recovery_codes',
        'remember_token', 'reset_token', 'password_reset_token', 'session_token',
        'totp_secret', 'secret_key', 'key_hash', 'api_key', 'access_token', 'refresh_token',
        'client_secret', 'private_key', 'smtp_password', 'imap_password', 'webhook_secret',
    ];
    public function __construct(
        private MetadataRepositoryInterface $metadata,
        private PermissionGuard $guard,
        private UniversalPersistenceManager $persistence,
        private UniversalRecordEnricher $enricher,
        private UniversalRecordSecurityPolicy $securityPolicy,
        private UniversalUserStructureService $structureService,
        private SystemLevelResolverInterface $systemLevelResolver,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * Reads a single record with access control, level resolution, and metadata enrichment.
     *
     * @return array<string, mixed>
     */
    public function read(
        string $moduleName,
        int $id,
        PermissionContext $context,
        ?string $level = null
    ): array {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($level, $context);
        $lookupName = SystemLevelResolver::resolveModuleLookupName($moduleName, $safeLevel, $this->metadata);
        $module = $this->metadata->findModule($lookupName);
        $this->guard->assertReadAccess($module, $context);

        if ($module->type === 'dynamic' || $module->tableName === '') {
            throw RecordNotFoundException::forId($moduleName, $id);
        }

        $fields = $this->metadata->findFields($module->id);

        if ($module->isPanelManaged() || $this->systemLevelResolver->isLevelScopedModule($moduleName)) {
            $effectiveLevel = $safeLevel ?? '';
            $resolvedTable  = $this->systemLevelResolver->resolveTableName($module, $effectiveLevel);
            $module         = $module->withTableName($resolvedTable);
            $fields         = $this->systemLevelResolver->adaptFieldsForLevel($fields, $effectiveLevel);
        }

        $snapshot = $this->persistence->fetchSnapshot($module, $id, $fields);
        $this->securityPolicy->assertRecordReadOwnership($module, $context, $snapshot);

        if ($module->isIdentityModule() || ModuleMetadata::matchesBootstrapCapability($moduleName, 'identity')) {
            $tblPrefix = TierRegistry::extractTablePrefix($module->tableName)
                ?? (preg_match('/^([ptcshau]_)/', $module->tableName, $m) === 1 ? $m[1] : null);
            $snapshot['structures'] = $this->structureService->fetchUserStructureIds($id, $tblPrefix);
        }

        $snapshot = $this->resolveFavorites(
            $module->name,
            $id,
            $context->actorUserId,
            $fields,
            $snapshot,
            $module->tableName
        );
        $snapshot = $this->enricher->enrichSingleRecord($snapshot, $fields, $this->persistence->getPdo(), $context);
        $snapshot = $this->projectDeclaredReadColumns($snapshot, $fields);
        $snapshot = $this->securityPolicy->filterHiddenReadFields($moduleName, $snapshot, $context);

        $this->eventDispatcher->dispatch(new RecordReadEvent($moduleName, $id, null, $context));

        return $snapshot;
    }

    /**
     * Strips undeclared sensitive credential columns while preserving non-sensitive snapshot fields.
     *
     * @param array<string, mixed>      $record
     * @param array<int, FieldMetadata> $fields
     * @return array<string, mixed>
     */
    private function projectDeclaredReadColumns(array $record, array $fields): array
    {
        $declared = [];
        foreach ($fields as $field) {
            $declared[$field->fieldKey] = true;
        }
        foreach (self::SENSITIVE_CREDENTIAL_COLUMNS as $col) {
            if (!isset($declared[$col])) {
                unset($record[$col]);
            }
        }

        return $record;
    }

    /**
     * Asserts that the caller can access a specific record for the given operation.
     */
    public function assertRecordAccess(
        string $moduleName,
        int $id,
        PermissionContext $context,
        string $operation = 'read',
        ?string $level = null
    ): void {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($level, $context);
        $lookupName = SystemLevelResolver::resolveModuleLookupName($moduleName, $safeLevel, $this->metadata);
        $module = $this->metadata->findModule($lookupName);
        $this->guard->assertReadAccess($module, $context);

        if ($module->type === 'dynamic' || $module->tableName === '') {
            return;
        }

        $fields = $this->metadata->findFields($module->id);
        if (
            $safeLevel !== null && $safeLevel !== ''
            && ($module->isPanelManaged() || $this->systemLevelResolver->isLevelScopedModule($moduleName))
        ) {
            $module = $module->withTableName($this->systemLevelResolver->resolveTableName($module, $safeLevel));
            $fields = $this->systemLevelResolver->adaptFieldsForLevel($fields, $safeLevel);
        }
        $snapshot = $this->persistence->fetchSnapshot($module, $id, $fields);
        $this->securityPolicy->assertRecordReadOwnership($module, $context, $snapshot);

        if ($operation !== 'read') {
            $this->guard->assertTargetRecordNotSuperuser($module, $context, $snapshot);
            $this->securityPolicy->assertHelpdeskCompanyIsolation($module, $snapshot, $context);
            $ownerId = (int) ($snapshot['owner'] ?? 0);
            $ownerType = (string) ($snapshot['owner_type'] ?? 'user');
            $rawCo = $snapshot['co_owners'] ?? null;
            $coOwners = is_array($rawCo) || is_string($rawCo) ? $rawCo : null;
            $recStatus = $this->securityPolicy->resolveRecordStatus($snapshot);
            $this->guard->assertWriteAccess($module, $context, $ownerId, $coOwners, $ownerType, $operation, $recStatus);
        }
    }

    /**
     * Checks if the caller can access a specific record for the given operation without throwing.
     */
    public function canAccessRecord(
        string $moduleName,
        int $id,
        PermissionContext $context,
        string $operation = 'read'
    ): bool {
        try {
            $this->assertRecordAccess($moduleName, $id, $context, $operation);
            return true;
        } catch (\Exception $e) {
            error_log('Record access denied: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * @param array<int, mixed> $fields
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function resolveFavorites(
        string $moduleName,
        int $id,
        int $actorUserId,
        array $fields,
        array $snapshot,
        string $tableName = ''
    ): array {
        foreach ($fields as $field) {
            if ($field->fieldKey === 'is_favorite' || $field->uitypeName === 'favorite') {
                $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($tableName)))
                    ?? (new TierPrefixResolver())->resolvePrefix();
                $favTable = $prefix . 'core_record_favorites';
                $favStmt = $this->persistence->getPdo()->prepare(
                    "SELECT 1 FROM `{$favTable}` "
                    . 'WHERE `module_name` = :m AND `record_id` = :r AND `user_id` = :u LIMIT 1'
                );
                $favStmt->execute([
                    ':m' => $moduleName,
                    ':r' => $id,
                    ':u' => $actorUserId,
                ]);
                $snapshot['is_favorite'] = $favStmt->fetchColumn() !== false;
                break;
            }
        }

        return $snapshot;
    }
}
