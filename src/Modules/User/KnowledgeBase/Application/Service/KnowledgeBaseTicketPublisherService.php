<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\KnowledgeBase\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Engine\Infrastructure\Repository\SqlConversionMappingRepository;
use App\Core\Engine\Infrastructure\Repository\SqlPrefixRepository;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\KnowledgeBase\Infrastructure\Repository\SqlKnowledgeBaseTicketPublisherRepository;
use InvalidArgumentException;
use PDO;

/**
 * Publishes a Knowledge Base article (`c_mod_knowledge_base_records`) from a resolved support ticket
 * using `#1019 data_mapping` rules, `#34 system_prefixes`, and `#1061 sync_profiles` replication.
 */
final readonly class KnowledgeBaseTicketPublisherService
{
    private ?PermissionGuard $permissionGuard;
    private PrefixGeneratorService $prefixGenerator;
    private SqlKnowledgeBaseTicketPublisherRepository $repository;

    public function __construct(
        private PDO $pdo,
        ?PermissionGuard $permissionGuard = null,
        ?PrefixGeneratorService $prefixGenerator = null,
        ?SqlKnowledgeBaseTicketPublisherRepository $repository = null,
    ) {
        $this->permissionGuard = $permissionGuard;
        $this->prefixGenerator = $prefixGenerator
            ?? new PrefixGeneratorService(new SqlPrefixRepository($this->pdo));
        $this->repository = $repository ?? new SqlKnowledgeBaseTicketPublisherRepository($this->pdo);
    }

    /**
     * Creates a Knowledge Base article from a CRM ticket and optionally syncs it to Helpdesk.
     *
     * @param array<string, mixed> $overrides
     * @return array{article_id: int, article_no: string, synced_helpdesk_id: int|null}
     */
    public function publishFromTicket(int $ticketId, array $overrides, PermissionContext $context): array
    {
        $crmTier = AppTier::crm();
        $crmPrefix = $crmTier->prefix();
        $spec = SqlConversionMappingRepository::findTransition(
            'tickets',
            'knowledge_base',
            $this->pdo,
            $crmPrefix
        ) ?? [];
        $actionCode = (string) ($spec['actionCode'] ?? 'kb_publish_from_ticket');
        $this->assertPublishCapabilities($context, $actionCode);

        $ticket = $this->repository->fetchSourceTicket($ticketId, $context->actorTierId);
        if ($ticket === null) {
            throw new InvalidArgumentException('Source ticket does not exist.');
        }
        if (
            $this->permissionGuard === null
            || !$this->permissionGuard->canRecord($context, $ticket + ['module' => 'tickets'], 'read')
        ) {
            throw new PermissionDeniedException('You do not have permission to read the source ticket.');
        }

        $kbModuleId = SqlNumberingPrefixRepository::resolveModuleId('knowledge_base', $this->pdo, $crmPrefix) ?? 0;
        $generatedNo = $kbModuleId > 0 ? $this->prefixGenerator->generateNextValue($kbModuleId, 'article_no') : null;
        $articleNo = ($generatedNo !== null && $generatedNo !== '')
            ? $generatedNo
            : SqlNumberingPrefixRepository::allocateNextNumberForModule(
                'knowledge_base',
                $this->pdo,
                $crmPrefix,
                $crmTier->moduleTable('knowledge_base')
            );

        $crmPayload = $this->buildCrmArticlePayload($ticketId, $ticket, $overrides, $spec, $articleNo, $context);
        $articleId = $this->repository->insertCrmArticle($crmPayload);
        $helpdeskId = $this->shouldReplicateToHelpdesk($crmPayload)
            ? $this->replicateViaSyncProfile($articleId, $crmPayload, (int) $crmPayload['owner'])
            : null;

        return [
            'article_id'         => $articleId,
            'article_no'         => $articleNo,
            'synced_helpdesk_id' => $helpdeskId,
        ];
    }

    private function assertPublishCapabilities(PermissionContext $context, string $actionCode): void
    {
        if ($this->permissionGuard === null || !$context->isAuthenticated()) {
            throw new PermissionDeniedException(
                'You do not have permission to publish Knowledge Base articles from tickets.'
            );
        }

        $canViewModules = $this->permissionGuard->canView($context, 'tickets')
            && $this->permissionGuard->canView($context, 'knowledge_base');
        $canPublishAction = $this->permissionGuard->canAction($context, $actionCode, 'knowledge_base')
            || $this->permissionGuard->canAction($context, $actionCode, 'tickets');
        $canWriteKb = $this->permissionGuard->canAction($context, 'create', 'knowledge_base')
            || $this->permissionGuard->canAction($context, 'edit', 'knowledge_base');

        if (!$canViewModules || !$canPublishAction || !$canWriteKb) {
            throw new PermissionDeniedException(
                'You do not have permission to publish Knowledge Base articles from tickets.'
            );
        }
    }

    /**
     * @param array<string, mixed> $ticket
     * @param array<string, mixed> $overrides
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private function buildCrmArticlePayload(
        int $ticketId,
        array $ticket,
        array $overrides,
        array $spec,
        string $articleNo,
        PermissionContext $context
    ): array {
        $mapped = is_array($spec['defaultTargetValues'] ?? null) ? $spec['defaultTargetValues'] : [];
        foreach ((array) ($spec['mappingRules']['fields'] ?? []) as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $src = (string) ($rule['source_field'] ?? '');
            $dst = (string) ($rule['target_field'] ?? '');
            if ($src !== '' && $dst !== '' && array_key_exists($src, $ticket) && $ticket[$src] !== null) {
                $mapped[$dst] = $ticket[$src];
            }
        }

        $title = trim((string) ($overrides['title'] ?? $mapped['title'] ?? 'Knowledge Base Article'));
        $symptom = trim(HtmlSanitizerService::sanitize(
            (string) ($overrides['symptom_description'] ?? $mapped['symptom_description'] ?? '')
        ));
        $rawSolution = $overrides['solution_content'] ?? $mapped['solution_content'] ?? $symptom;
        $solution = trim(HtmlSanitizerService::sanitize((string) $rawSolution));
        $visibility = (string) ($overrides['visibility_scope'] ?? $mapped['visibility_scope'] ?? 'public_helpdesk');
        $status = (string) ($overrides['article_status'] ?? $mapped['article_status'] ?? 'published');
        $category = (string) ($overrides['category'] ?? $mapped['category'] ?? 'troubleshooting');
        $defaultLang = (string) ($mapped['language_code'] ?? 'en');
        $crmPrefix = AppTier::crm()->prefix();
        $lang = (string) ($overrides['language_code']
            ?? RuntimeSettingResolver::getString('default_language', $this->pdo, $crmPrefix, $defaultLang));
        $defaultSync = $visibility !== 'internal_crm' ? 1 : 0;
        $syncEnabled = isset($overrides['is_sync_enabled'])
            ? (int) (bool) $overrides['is_sync_enabled']
            : $defaultSync;
        $resolvedOwner = SqlNumberingPrefixRepository::resolveFallbackOwnerId(
            $this->pdo,
            $crmPrefix,
            $context->actorUserId
        );
        $actorId = max(1, $resolvedOwner);

        $internalNotes = isset($overrides['internal_notes']) ? trim((string) $overrides['internal_notes']) : null;

        return [
            'article_no'          => $articleNo,
            'title'               => mb_substr($title, 0, 255),
            'category'            => $category,
            'article_status'      => $status,
            'visibility_scope'    => $visibility,
            'language_code'       => $lang,
            'summary'             => mb_substr($symptom, 0, 300),
            'symptom_description' => $symptom,
            'solution_content'    => $solution !== '' ? $solution : 'See ticket resolution details.',
            'internal_notes'      => $internalNotes,
            'source_ticket_id'    => $ticketId,
            'tags'                => $mapped['tags'] ?? ($ticket['tags'] ?? null),
            'published_at'        => $status === 'published' ? date('Y-m-d H:i:s') : null,
            'is_sync_enabled'     => $syncEnabled,
            'created_by'          => $actorId,
            'owner'               => $actorId,
            'special_access'      => 1,
        ];
    }

    /** @param array<string, mixed> $crmPayload */
    private function shouldReplicateToHelpdesk(array $crmPayload): bool
    {
        return (int) ($crmPayload['is_sync_enabled'] ?? 0) === 1
            && (string) ($crmPayload['visibility_scope'] ?? '') !== 'internal_crm'
            && (string) ($crmPayload['article_status'] ?? '') === 'published'
            && SqlDeclarativeSyncProfileReader::isModulePairActive(
                'crm',
                'helpdesk',
                'knowledge_base',
                'knowledge_base',
                $this->pdo
            );
    }

    /** @param array<string, mixed> $crmPayload */
    private function replicateViaSyncProfile(int $articleId, array $crmPayload, int $crmOwnerId): ?int
    {
        $copyFields = SqlDeclarativeSyncProfileReader::getFieldCopyList(
            'crm',
            'helpdesk',
            'knowledge_base',
            'knowledge_base',
            $this->pdo
        );
        $profileId = SqlDeclarativeSyncProfileReader::findProfileIdForModulePair(
            'crm',
            'helpdesk',
            'knowledge_base',
            'knowledge_base',
            $this->pdo
        );
        $hdOwnerId = SqlNumberingPrefixRepository::resolveFallbackOwnerId(
            $this->pdo,
            AppTier::helpdesk()->prefix(),
            $crmOwnerId
        );

        return $this->repository->replicateHelpdeskArticle(
            $articleId,
            $crmPayload,
            $copyFields,
            $profileId,
            $hdOwnerId
        );
    }
}
