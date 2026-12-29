<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\FieldMechanism\FuzzyEntityNameTokenizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlDuplicateFingerprintRepository;
use App\Core\Engine\Infrastructure\Repository\SqlRecordDuplicateRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Formats CBAC/BOLA-safe duplicate collision cards strictly within the active tier (`#622`).
 *
 * Evaluates fuzzy name distance thresholds, resolves tier-local `#8 settings_parameters`
 * (`duplicates.show_owner_on_collision`, `duplicates.collision_title_visibility`) exclusively
 * from `{activePrefix}core_settings_records` (zero cross-tier fallback), and redacts unauthorized fields.
 *
 * @package App\Core\Engine\Application\Service\Support
 */
final readonly class DuplicateCollisionCardFormatter
{
    public const string SETTING_SHOW_OWNER = 'duplicates.show_owner_on_collision';
    public const string SETTING_TITLE_VISIBILITY = 'duplicates.collision_title_visibility';

    private const string VISIBILITY_AUTHORIZED_ONLY = 'authorized_only';
    private const string VISIBILITY_ALWAYS = 'always';
    private const string VISIBILITY_NEVER = 'never';

    private SqlRecordDuplicateRepository $modRepo;

    public function __construct(
        private ?PDO $pdo,
        private ?PermissionGuard $guard,
        private SqlDuplicateFingerprintRepository $fpRepo,
        ?SqlRecordDuplicateRepository $modRepo = null,
    ) {
        $this->modRepo = $modRepo ?? new SqlRecordDuplicateRepository($this->pdo);
    }

    /**
     * Filters candidate rows (including fuzzy distance verification and Helpdesk `company_id` scope)
     * and formats collision cards according to tier-local settings and actor CBAC permissions.
     *
     * @param array{
     *     prefix: string,
     *     module_name: string,
     *     module_label: string,
     *     field: FieldMetadata,
     *     probe_value: string,
     *     title_col: ?string
     * } $descriptor
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function formatCards(array $descriptor, array $rows, PermissionContext $context): array
    {
        $prefix = $descriptor['prefix'];
        $mod = $descriptor['module_name'];
        $field = $descriptor['field'];
        $scoredRows = $this->filterAndScoreRows($mod, $field, $descriptor['probe_value'], $rows, $context);
        if ($scoredRows === []) {
            return [];
        }

        $policy = $this->resolveVisibilityPolicy($prefix, $context);
        $canReadOwner = $this->guard?->canField($context, $mod, 'owner', 'read') ?? false;
        $ownerNames = $this->resolveOwnerNames($prefix, $scoredRows, $canReadOwner);
        $titleCol = $descriptor['title_col'];
        $canReadTitleField = $titleCol !== null
            && ($this->guard?->canField($context, $mod, $titleCol, 'read') ?? false);
        $canMerge = $this->guard?->canAction($context, 'merge_records', $mod) ?? false;

        $cards = [];
        foreach ($scoredRows as $entry) {
            $cards[] = $this->buildSingleCard(
                $descriptor,
                $entry,
                $policy + ['can_read_owner' => $canReadOwner],
                $ownerNames,
                $canReadTitleField,
                $canMerge,
                $context
            );
        }

        return $cards;
    }

    /**
     * Reads tier-local `#8 settings_parameters` strictly from `{prefix}core_settings_records`.
     */
    public function readTierLocalSetting(string $prefix, string $settingKey): ?string
    {
        return $this->modRepo->fetchTierSetting($prefix, $settingKey);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{row: array<string, mixed>, score: int, reason: string}>
     */
    private function filterAndScoreRows(
        string $mod,
        FieldMetadata $field,
        string $probeValue,
        array $rows,
        PermissionContext $context,
    ): array {
        $isFuzzy = $field->duplicateMatcher === 'entity_name_fuzzy';
        $defaultReason = self::defaultReasonForMatcher($field->duplicateMatcher);
        $scored = [];

        foreach ($rows as $row) {
            if ((int) ($row['special_access'] ?? 1) !== 1 || !$this->passesHelpdeskIsolation($mod, $row, $context)) {
                continue;
            }
            [$score, $reason] = $isFuzzy
                ? $this->evaluateFuzzyRow($probeValue, (string) ($row[$field->fieldKey] ?? ''))
                : [100, $defaultReason];
            if ($score <= 0) {
                continue;
            }
            $scored[] = ['row' => $row, 'score' => $score, 'reason' => $reason];
        }

        usort($scored, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

        return $scored;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function evaluateFuzzyRow(string $probeValue, string $rowValue): array
    {
        if (trim($probeValue) === '' || trim($rowValue) === '') {
            return [100, 'normalized_legal_form'];
        }
        $sim = FuzzyEntityNameTokenizer::evaluateSimilarity($probeValue, $rowValue);

        return [$sim['score'], $sim['reason']];
    }

    /**
     * @return array{show_owner: bool, title_visibility: string}
     */
    private function resolveVisibilityPolicy(string $prefix, PermissionContext $context): array
    {
        $prefixTier = AppTier::tryFromPrefix($prefix);
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        $isShopTier = ($prefixTier !== null && $prefixTier->hasCapability('cms'))
            || ($actorTier !== null && $actorTier->hasCapability('cms'));
        $defaultShowOwner = !$isShopTier;
        $defaultTitleVis = $isShopTier ? self::VISIBILITY_NEVER : self::VISIBILITY_AUTHORIZED_ONLY;

        $rawOwner = $this->readTierLocalSetting($prefix, self::SETTING_SHOW_OWNER);
        $showOwner = $rawOwner === null
            ? $defaultShowOwner
            : in_array(strtolower($rawOwner), ['1', 'true', 'yes', 'on'], true);

        $rawTitle = strtolower((string) ($this->readTierLocalSetting($prefix, self::SETTING_TITLE_VISIBILITY) ?? ''));
        $titleVis = in_array(
            $rawTitle,
            [self::VISIBILITY_AUTHORIZED_ONLY, self::VISIBILITY_ALWAYS, self::VISIBILITY_NEVER],
            true
        )
            ? $rawTitle
            : $defaultTitleVis;

        return ['show_owner' => $showOwner, 'title_visibility' => $titleVis];
    }

    /**
     * @param list<array{row: array<string, mixed>, score: int, reason: string}> $scoredRows
     * @return array<int, string>
     */
    private function resolveOwnerNames(string $prefix, array $scoredRows, bool $allowOwnerLookup): array
    {
        if (!$allowOwnerLookup) {
            return [];
        }
        $ownerIds = [];
        foreach ($scoredRows as $entry) {
            $oid = (int) ($entry['row']['owner'] ?? 0);
            if ($oid > 0) {
                $ownerIds[] = $oid;
            }
        }

        return $ownerIds !== [] ? $this->fpRepo->resolveOwnerDisplayNames($prefix, $ownerIds) : [];
    }

    /**
     * @param array{
     *     prefix: string,
     *     module_name: string,
     *     module_label: string,
     *     field: FieldMetadata,
     *     probe_value: string,
     *     title_col: ?string
     * } $descriptor
     * @param array{row: array<string, mixed>, score: int, reason: string}                 $entry
     * @param array{show_owner: bool, title_visibility: string, can_read_owner: bool}      $policy
     * @param array<int, string>                                                           $ownerNames
     * @return array<string, mixed>
     */
    private function buildSingleCard(
        array $descriptor,
        array $entry,
        array $policy,
        array $ownerNames,
        bool $canReadTitleField,
        bool $canMerge,
        PermissionContext $context,
    ): array {
        $mod = $descriptor['module_name'];
        $field = $descriptor['field'];
        $row = $entry['row'];
        $id = (int) ($row['id'] ?? 0);
        $oid = (int) ($row['owner'] ?? 0);
        $canReadRecord = $this->guard?->canRecord($context, $row + ['module_name' => $mod], 'read') ?? false;

        $title = $this->resolveTitle($row, $id, $descriptor['title_col'], $canReadRecord, $canReadTitleField, $policy);
        $showOwner = $policy['can_read_owner'] && ($canReadRecord || $policy['show_owner']);

        return [
            'id'                  => $canReadRecord ? $id : null,
            'can_open'            => $canReadRecord && $id > 0,
            'can_merge'           => $canReadRecord && $canMerge && $id > 0,
            'module_name'         => $mod,
            'module_label'        => $descriptor['module_label'],
            'title'               => $title,
            'city'                => $this->readAuthorizedDetail($mod, $row, 'address_city', $canReadRecord, $context),
            'tax_identifier'      => $this->readAuthorizedDetail(
                $mod,
                $row,
                'tax_identifier',
                $canReadRecord,
                $context
            ),
            'updated_at'          => $canReadRecord && !empty($row['updated_at'])
                ? substr((string) $row['updated_at'], 0, 16)
                : null,
            'matched_field'       => $field->fieldKey,
            'matched_field_label' => $field->label,
            'match_reason'        => $entry['reason'],
            'match_score'         => $entry['score'],
            'owner_name'          => $showOwner ? ($ownerNames[$oid] ?? null) : null,
        ];
    }

    /**
     * @param array<string, mixed>                                          $row
     * @param array{show_owner: bool, title_visibility: string, can_read_owner?: bool} $policy
     */
    private function resolveTitle(
        array $row,
        int $id,
        ?string $titleCol,
        bool $canReadRecord,
        bool $canReadTitleField,
        array $policy,
    ): ?string {
        $allowTitle = $policy['title_visibility'] !== self::VISIBILITY_NEVER
            && ($canReadRecord || $policy['title_visibility'] === self::VISIBILITY_ALWAYS);
        if (!$allowTitle) {
            return null;
        }
        $hasReadableText = $titleCol !== null && ($canReadTitleField || !$canReadRecord) && !empty($row[$titleCol]);
        $fallbackId = $canReadRecord ? "#{$id}" : null;

        return $hasReadableText ? (string) $row[$titleCol] : $fallbackId;
    }

    /** @param array<string, mixed> $row */
    private function readAuthorizedDetail(
        string $mod,
        array $row,
        string $col,
        bool $canReadRecord,
        PermissionContext $context,
    ): ?string {
        if (!$canReadRecord || empty($row[$col]) || !($this->guard?->canField($context, $mod, $col, 'read') ?? false)) {
            return null;
        }

        return trim((string) $row[$col]) !== '' ? trim((string) $row[$col]) : null;
    }

    /** @param array<string, mixed> $row */
    private function passesHelpdeskIsolation(string $mod, array $row, PermissionContext $context): bool
    {
        $bypass = !\App\Core\Tier\Application\Policy\TierAccessPolicy::hasCompanyIsolationForContext($context)
            || ($this->guard?->canView($context, 'all_companies', $mod) ?? false)
            || !array_key_exists('company_id', $row);

        return $bypass || (
            $context->actorCompanyId !== null
            && $context->actorCompanyId > 0
            && (int) ($row['company_id'] ?? 0) === $context->actorCompanyId
        );
    }

    private static function defaultReasonForMatcher(?string $matcher): string
    {
        return match ($matcher) {
            'phone_national_digits' => 'same_phone',
            'email_canonical'       => 'same_email',
            'url_domain_root'       => 'same_domain',
            'entity_name_fuzzy'     => 'normalized_legal_form',
            default                 => 'same_identifier',
        };
    }
}
