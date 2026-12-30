<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordView\Infrastructure\Repository\SqlRelation360CatalogRepository;
use App\Core\RecordWidget\Application\Service\TimelinePicklistIconResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Builds CBAC-authorized metadata for the 360° Timeline contextual inline quick-composer
 * (Notes, Emails + user mailboxes, Calendar + dynamic event types, Documents + dynamic document types).
 */
final readonly class Record360InlineComposerContextBuilder
{
    private TimelinePicklistIconResolver $picklistResolver;

    public function __construct(?TimelinePicklistIconResolver $picklistResolver = null)
    {
        $this->picklistResolver = $picklistResolver ?? new TimelinePicklistIconResolver();
    }

    /**
     * @param array<string, mixed> $capabilities
     * @return array<string, mixed>
     */
    public function build(
        ?PDO $pdo,
        string $prefix,
        array $capabilities,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $safePrefix = TierRegistry::isValidPrefix(trim($prefix)) ? trim($prefix) : AppTier::workspace()->prefix();
        $actions = is_array($capabilities['actions'] ?? null) ? $capabilities['actions'] : [];
        $canComment = !empty($actions['can_comment']);
        $canSendEmail = !empty($actions['can_send_email']);
        $canSchedule = !empty($actions['can_schedule']);
        $canAddDoc = !empty($actions['can_add_document']);

        $calTypes = $canSchedule
            ? $this->resolveCalendarTypes($pdo, $safePrefix, $context, $guard)
            : [];
        $docTypes = $canAddDoc
            ? $this->resolveDocumentTypes($pdo, $safePrefix, $context, $guard)
            : [];

        return [
            'can_comment'      => $canComment,
            'can_pin_note'     => $canComment && $guard->canAction($context, 'edit', 'comments'),
            'can_send_email'   => $canSendEmail,
            'can_schedule'     => $canSchedule,
            'can_add_document' => $canAddDoc,
            'mailboxes'        => $canSendEmail ? $this->loadAccessibleMailboxes($pdo, $safePrefix, $context) : [],
            'calendar_types'   => $calTypes,
            'calendar_fields'  => [
                'event_type'  => $canSchedule && $guard->canField($context, 'calendar', 'event_type', 'write'),
                'is_all_day'  => $canSchedule && $guard->canField($context, 'calendar', 'is_all_day', 'write'),
                'description' => $canSchedule && $guard->canField($context, 'calendar', 'description', 'write'),
            ],
            'document_types'   => $docTypes,
            'document_fields'  => [
                'document_type' => $canAddDoc && $guard->canField($context, 'documents', 'document_type', 'write'),
                'link_url'      => $canAddDoc && $guard->canField($context, 'documents', 'link_url', 'write'),
                'description'   => $canAddDoc && $guard->canField($context, 'documents', 'description', 'write'),
            ],
        ];
    }

    /**
     * @return list<array{value: string, label: string, icon_class: string, color: string, is_default: bool}>
     */
    private function resolveCalendarTypes(
        ?PDO $pdo,
        string $prefix,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        if (!$guard->canField($context, 'calendar', 'event_type', 'write')) {
            return [];
        }
        $opts = $this->picklistResolver->resolveFieldOptions(
            $pdo, $prefix, 'calendar', 'event_type', $context, $guard, 'write'
        );

        return $opts !== [] ? $opts : [
            [
                'value' => 'meeting', 'label' => 'Meeting',
                'icon_class' => 'bi bi-people', 'color' => 'primary', 'is_default' => true,
            ],
            [
                'value' => 'call', 'label' => 'Call',
                'icon_class' => 'bi bi-telephone', 'color' => 'info', 'is_default' => false,
            ],
            [
                'value' => 'task', 'label' => 'Task',
                'icon_class' => 'bi bi-check2-square', 'color' => 'warning', 'is_default' => false,
            ],
        ];
    }

    /**
     * @return list<array{value: string, label: string, icon_class: string, color: string, is_default: bool}>
     */
    private function resolveDocumentTypes(
        ?PDO $pdo,
        string $prefix,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        if (!$guard->canField($context, 'documents', 'document_type', 'write')) {
            return [];
        }
        $opts = $this->picklistResolver->resolveFieldOptions(
            $pdo, $prefix, 'documents', 'document_type', $context, $guard, 'write'
        );

        return $opts !== [] ? $opts : [
            [
                'value' => 'internal', 'label' => 'Internal',
                'icon_class' => 'bi bi-file-earmark-lock', 'color' => 'primary', 'is_default' => true,
            ],
            [
                'value' => 'external', 'label' => 'External',
                'icon_class' => 'bi bi-file-earmark-arrow-up', 'color' => 'info', 'is_default' => false,
            ],
            [
                'value' => 'link', 'label' => 'External Link',
                'icon_class' => 'bi bi-link-45deg', 'color' => 'purple', 'is_default' => false,
            ],
        ];
    }

    /**
     * @return list<array{id: int, email: string, label: string, is_default: bool}>
     */
    private function loadAccessibleMailboxes(?PDO $pdo, string $prefix, PermissionContext $context): array
    {
        $uid = $context->actorUserId;
        $tbl = $prefix . 'mod_user_mailboxes_records';
        $cols = ($pdo !== null && $uid > 0) ? SqlTableSchemaHelper::getTableColumns($pdo, $tbl) : [];
        if ($pdo === null || $cols === [] || !isset($cols['id'], $cols['email'])) {
            return [];
        }

        $coTbl = $prefix . 'core_record_co_owners';
        $hasCoOwners = SqlTableSchemaHelper::getTableColumns($pdo, $coTbl) !== [];
        $where = $this->buildMailboxAccessWhere($cols, $coTbl, $hasCoOwners);
        $selCols = ['`m`.`id`', '`m`.`email`'];
        foreach (['name', 'from_name', 'is_default'] as $opt) {
            if (isset($cols[$opt])) {
                $selCols[] = '`m`.' . SqlIdentifierValidator::quote($opt);
            }
        }
        $order = isset($cols['is_default']) ? '`m`.`is_default` DESC, `m`.`id` ASC' : '`m`.`id` ASC';
        $sql = 'SELECT ' . implode(', ', $selCols) . ' FROM ' . SqlIdentifierValidator::quote($tbl) . ' AS `m` '
            . "WHERE {$where} ORDER BY {$order} LIMIT 25";

        $params = [':uid' => $uid];
        if ($hasCoOwners) {
            $params[':co_uid'] = $uid;
        }
        $rows = (new SqlRelation360CatalogRepository($pdo))->fetchRows($sql, $params);

        return $this->projectMailboxRows($rows);
    }

    /** @param array<string, mixed> $cols */
    private function buildMailboxAccessWhere(array $cols, string $coTbl, bool $hasCoOwners): string
    {
        $parts = [];
        if (isset($cols['status'])) {
            $parts[] = "`m`.`status` = 'active'";
        }
        if (isset($cols['special_access'])) {
            $parts[] = '`m`.`special_access` = 1';
        }
        $ownClauses = [];
        if (isset($cols['owner'])) {
            $ownClauses[] = '`m`.`owner` = :uid';
        }
        if (isset($cols['is_shared'])) {
            $ownClauses[] = '`m`.`is_shared` = 1';
        }
        if ($hasCoOwners) {
            $qCo = SqlIdentifierValidator::quote($coTbl);
            $ownClauses[] = "EXISTS (SELECT 1 FROM {$qCo} co WHERE co.`module_name` = 'user_mailboxes' "
                . 'AND co.`record_id` = `m`.`id` AND co.`user_id` = :co_uid)';
        }
        if ($ownClauses !== []) {
            $parts[] = '(' . implode(' OR ', $ownClauses) . ')';
        }

        return $parts !== [] ? implode(' AND ', $parts) : '1 = 1';
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{id: int, email: string, label: string, is_default: bool}>
     */
    private function projectMailboxRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $id = (int) ($r['id'] ?? 0);
            $email = trim((string) ($r['email'] ?? ''));
            if ($id <= 0 || $email === '') {
                continue;
            }
            $name = trim((string) ($r['from_name'] ?? '')) ?: trim((string) ($r['name'] ?? ''));
            $label = ($name !== '' && $name !== $email) ? "{$name} <{$email}>" : $email;
            $out[] = [
                'id'         => $id,
                'email'      => $email,
                'label'      => $label,
                'is_default' => ((int) ($r['is_default'] ?? 0) === 1),
            ];
        }

        return $out;
    }
}
