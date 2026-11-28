<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Process\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative process role mapping configured per module in `*_core_module_records.process_config_json`.
 *
 * Eliminates hardcoded module or column names across Kanban, Stage Transitions, SLA, and Forecasting.
 *
 * @package App\Core\Process\Domain\Model
 */
final readonly class ModuleProcessConfig
{
    public const string MODE_CHECKLIST_WEIGHTED = 'checklist_weighted';
    public const string MODE_CHECKLIST_OR_STAGE = 'checklist_or_stage';
    public const string MODE_STAGE_DEFAULT = 'stage_default';
    public const string MODE_MANUAL = 'manual';

    private const array VALID_MODES = [
        self::MODE_CHECKLIST_WEIGHTED,
        self::MODE_CHECKLIST_OR_STAGE,
        self::MODE_STAGE_DEFAULT,
        self::MODE_MANUAL,
    ];

    public function __construct(
        public string $moduleName,
        public string $stageField,
        public ?string $pipelineTypeField = null,
        public ?string $amountField = null,
        public ?string $currencyField = null,
        public ?string $costField = null,
        public ?string $marginField = null,
        public ?string $billingIntervalField = null,
        public ?string $probabilityField = null,
        public string $probabilityMode = self::MODE_STAGE_DEFAULT,
        public ?string $weightedAmountField = null,
        public ?string $closeDateField = null,
        public ?string $stageEnteredAtField = null,
        public ?string $transitionReasonField = null,
        public ?string $progressField = null,
        public ?string $completedAtField = null,
    ) {
    }

    /**
     * Parses `process_config_json` string or array into an immutable domain configuration, or null if unconfigured.
     */
    public static function fromRawJson(string $moduleName, mixed $raw): ?self
    {
        $cfg = self::decodeJson($raw);
        $stageField = self::cleanIdentifier($cfg['stage_field'] ?? null);
        if ($stageField === null) {
            return null;
        }

        $rawMode = strtolower(trim((string) ($cfg['probability_mode'] ?? self::MODE_STAGE_DEFAULT)));
        $mode = in_array($rawMode, self::VALID_MODES, true) ? $rawMode : self::MODE_STAGE_DEFAULT;

        return new self(
            moduleName: strtolower(trim($moduleName)),
            stageField: $stageField,
            pipelineTypeField: self::cleanIdentifier($cfg['pipeline_type_field'] ?? null),
            amountField: self::cleanIdentifier($cfg['amount_field'] ?? null),
            currencyField: self::cleanIdentifier($cfg['currency_field'] ?? null),
            costField: self::cleanIdentifier($cfg['cost_field'] ?? null),
            marginField: self::cleanIdentifier($cfg['margin_field'] ?? null),
            billingIntervalField: self::cleanIdentifier($cfg['billing_interval_field'] ?? null),
            probabilityField: self::cleanIdentifier($cfg['probability_field'] ?? null),
            probabilityMode: $mode,
            weightedAmountField: self::cleanIdentifier($cfg['weighted_amount_field'] ?? null),
            closeDateField: self::cleanIdentifier($cfg['close_date_field'] ?? null),
            stageEnteredAtField: self::cleanIdentifier($cfg['stage_entered_at_field'] ?? null),
            transitionReasonField: self::cleanIdentifier($cfg['transition_reason_field'] ?? null),
            progressField: self::cleanIdentifier($cfg['progress_field'] ?? null),
            completedAtField: self::cleanIdentifier($cfg['completed_at_field'] ?? null),
        );
    }

    public function usesChecklistWeights(): bool
    {
        return $this->probabilityMode === self::MODE_CHECKLIST_WEIGHTED
            || $this->probabilityMode === self::MODE_CHECKLIST_OR_STAGE;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'module_name'             => $this->moduleName,
            'stage_field'             => $this->stageField,
            'pipeline_type_field'     => $this->pipelineTypeField,
            'amount_field'            => $this->amountField,
            'currency_field'          => $this->currencyField,
            'cost_field'              => $this->costField,
            'margin_field'            => $this->marginField,
            'billing_interval_field'  => $this->billingIntervalField,
            'probability_field'       => $this->probabilityField,
            'probability_mode'        => $this->probabilityMode,
            'weighted_amount_field'   => $this->weightedAmountField,
            'close_date_field'        => $this->closeDateField,
            'stage_entered_at_field'  => $this->stageEnteredAtField,
            'transition_reason_field' => $this->transitionReasonField,
            'progress_field'          => $this->progressField,
            'completed_at_field'      => $this->completedAtField,
        ];
    }

    private static function cleanIdentifier(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $clean = trim($raw);

        return preg_match('/^[a-zA-Z_]\w{0,62}$/', $clean) === 1 ? $clean : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJson(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
