<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Mail\MailReputation\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Panel\Mail\MailReputation\Domain\Model\ReputationOverrideMode;
use App\Modules\Panel\Mail\MailReputation\Infrastructure\Repository\SqlMailReputationRepository;
use Exception;
use PDO;

/**
 * Post-persist lifecycle handler synchronizing `#58 mail_reputation` DataGrid CRUD edits
 * (`admin_override`, `user_trusted`) into computed/effective status and `#59` audit events.
 */
final readonly class MailReputationLifecycleHandler
{
    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     */
    public static function handlePostPersist(
        PDO $pdo,
        string $prefix,
        int $recordId,
        array $data,
        ?array $snapshot = null,
        ?int $actorUserId = null,
    ): void {
        if ($recordId <= 0) {
            return;
        }

        $merged = array_merge($snapshot ?? [], $data);
        $targetType = strtolower(trim((string) ($merged['target_type'] ?? 'domain')));
        $targetValue = strtolower(trim((string) ($merged['target_value'] ?? '')));
        if ($targetValue === '') {
            return;
        }

        try {
            $companyId = isset($merged['company_id']) && (int) $merged['company_id'] > 0
                ? (int) $merged['company_id']
                : null;
            $lookback = RuntimeSettingResolver::getInt('mail.reputation_lookback_days', $pdo, $prefix, 90);
            $repo = new SqlMailReputationRepository($pdo, $prefix, $companyId);
            $evaluator = new MailReputationEvaluatorService($repo, $lookback);
            $safeActor = max(1, (int) ($actorUserId ?? 1));

            $prevOverride = $snapshot !== null ? (string) ($snapshot['admin_override'] ?? 'none') : null;
            $newOverride = (string) ($merged['admin_override'] ?? 'none');
            if ($prevOverride !== $newOverride) {
                $mode = ReputationOverrideMode::tryFrom($newOverride) ?? ReputationOverrideMode::None;
                $reason = trim((string) ($merged['override_reason'] ?? ''));
                $evaluator->applyAdminOverride($targetType, $targetValue, $mode, $safeActor, $reason);
                return;
            }

            $evaluator->refreshTargetState($targetType, $targetValue, $safeActor);
        } catch (Exception $e) {
            error_log('[MailReputationLifecycleHandler] Post-persist sync failed: ' . $e->getMessage());
        }
    }
}
