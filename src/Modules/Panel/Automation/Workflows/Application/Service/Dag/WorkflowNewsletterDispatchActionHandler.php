<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowNewsletterDispatchRepository;
use App\Modules\Workspace\Marketing\Campaigns\Application\Service\WorkspaceNewsletterUnsubscribeLinkGenerator;
use PDO;

/**
 * Executes `#65 Workflows` `action_send_newsletter` nodes on CRM (`#95 Newsletter`) in both
 * single-subscriber lifecycle triggers and batch campaign broadcasts.
 *
 * Enforces latest effective `newsletter_status === 'confirmed'` + `special_access === 1`, resolves
 * subscriber `language_code` (falling back to configurable `newsletter.default_language` -> `'en'`), injects
 * `{{ unsubscribe_confirm_url }}` (with localized legal footer guarantee), and attaches RFC 8058
 * `List-Unsubscribe` / `List-Unsubscribe-Post` headers.
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\Service\Dag
 */
final readonly class WorkflowNewsletterDispatchActionHandler
{
    private const string LANG_REGEX = '/^[a-z]{2}$/';

    private string $tablePrefix;
    private WorkflowEmailActionHandler $emailHandler;
    private SqlWorkflowNewsletterDispatchRepository $repository;
    private WorkspaceNewsletterUnsubscribeLinkGenerator $linkGenerator;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?WorkflowEmailActionHandler $emailHandler = null,
        ?SqlWorkflowNewsletterDispatchRepository $repository = null,
        ?WorkspaceNewsletterUnsubscribeLinkGenerator $linkGenerator = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->emailHandler = $emailHandler ?? new WorkflowEmailActionHandler($this->pdo, $this->tablePrefix);
        $this->repository = $repository
            ?? new SqlWorkflowNewsletterDispatchRepository($this->pdo, $this->tablePrefix);
        $tier = AppTier::tryFromPrefix($this->tablePrefix)
            ?? (new TierPrefixResolver(pdo: $this->pdo))->resolveTier();
        $this->linkGenerator = $linkGenerator ?? new WorkspaceNewsletterUnsubscribeLinkGenerator($this->pdo, $tier);
    }

    /** @param array<string, mixed> $params */
    public function execute(
        WorkflowExecutionContext $execContext,
        array $params,
    ): WorkflowExecutionContext {
        $tplCode = trim((string) ($params['template_code'] ?? 'NEWSLETTER_CAMPAIGN_DEFAULT'));
        $nodeId = (string) ($params['_node_id'] ?? 'action_send_newsletter');
        if ($this->pdo === null || $tplCode === '') {
            return $execContext;
        }

        $campaignName = trim((string) ($params['campaign_public_name'] ?? ($params['category_code'] ?? '')));
        $campaignId = isset($params['campaign_id']) && (int) $params['campaign_id'] > 0
            ? (int) $params['campaign_id']
            : null;
        $scope = $campaignName !== '' ? $campaignName : '*';

        $subscribers = $this->resolveTargetSubscribers($execContext, $campaignName, $campaignId, $params);
        $queueIds = [];
        foreach ($subscribers as $sub) {
            $subScope = $scope;
            if ($subScope === '*') {
                $subCampaign = trim((string) ($sub['campaign_public_name'] ?? ''));
                $subScope = $subCampaign !== '' ? $subCampaign : '*';
            }
            $qid = $this->dispatchToSubscriber($sub, $tplCode, $subScope, $execContext, $params);
            if ($qid !== null) {
                $queueIds[] = $qid;
            }
        }

        $updatedData = $execContext->currentData;
        if ($queueIds !== []) {
            $updatedData['mail_queue_id'] = $queueIds[0];
            $updatedData['newsletter_dispatched_count'] = count($queueIds);
        }

        return $execContext
            ->withCurrentData($updatedData)
            ->withNodeOutput($nodeId, [
                'status'           => 'dispatched',
                'template_code'    => $tplCode,
                'dispatched_count' => count($queueIds),
                'queue_ids'        => $queueIds,
            ]);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function resolveTargetSubscribers(
        WorkflowExecutionContext $execContext,
        string $campaignName,
        ?int $campaignId,
        array $params,
    ): array {
        $hasSingleRecord = ($execContext->recordId !== null && $execContext->recordId > 0)
            || trim((string) ($execContext->currentData['email'] ?? '')) !== '';
        if (!$hasSingleRecord) {
            $maxBatch = max(1, RuntimeSettingResolver::getInt(
                'newsletter.workflow_batch_limit',
                $this->pdo,
                $this->tablePrefix,
                500
            ));
            $limit = max(1, min($maxBatch, (int) ($params['batch_limit'] ?? $maxBatch)));

            return $this->repository->findActiveSubscribers(
                $campaignName !== '' ? $campaignName : null,
                $limit,
                $campaignId
            );
        }

        $row = ($execContext->recordId !== null && $execContext->recordId > 0)
            ? ($this->repository->findSubscriberById($execContext->recordId) ?? $execContext->currentData)
            : $execContext->currentData;
        $row = array_merge($row, array_filter(
            $execContext->currentData,
            static fn(mixed $v): bool => $v !== null && $v !== ''
        ));

        $status = strtolower(trim((string) ($row['newsletter_status'] ?? ($row['status'] ?? ''))));
        $specialAccess = (int) ($row['special_access'] ?? 1);
        $matchesCamp = $this->repository->subscriberMatchesCampaign($row, $campaignName, $campaignId);
        $eligible = $specialAccess === 1 && $status === 'confirmed' && $matchesCamp;

        return $eligible ? [$row] : [];
    }

    /**
     * @param array<string, mixed> $sub
     * @param array<string, mixed> $params
     */
    private function dispatchToSubscriber(
        array $sub,
        string $tplCode,
        string $scope,
        WorkflowExecutionContext $execContext,
        array $params,
    ): ?int {
        $email = strtolower(trim((string) ($sub['email'] ?? '')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $lang = $this->resolveSubscriberLanguage($sub, $params);
        $tpl = $this->emailHandler->loadActiveEmailTemplate($tplCode, $lang);
        if ($tpl === null) {
            return null;
        }

        $bundle = $this->linkGenerator->buildUnsubscribeBundle($email, $scope);
        $firstName = trim((string) ($sub['first_name'] ?? ''));
        $lastName = trim((string) ($sub['last_name'] ?? ''));
        $fullName = trim($firstName . ' ' . $lastName);
        $appName = RuntimeSettingResolver::getString('app_name', $this->pdo, $this->tablePrefix, 'Store');

        $vars = [
            'email'                   => $email,
            'first_name'              => $firstName !== '' ? $firstName : $email,
            'last_name'               => $lastName,
            'contact_name'            => $fullName !== '' ? $fullName : $email,
            'app_name'                => $appName,
            'language_code'           => $lang,
            'unsubscribe_confirm_url' => $bundle['unsubscribe_confirm_url'],
            'unsubscribe_url'         => $bundle['unsubscribe_confirm_url'],
        ];
        foreach ($params as $pKey => $pVal) {
            if (is_scalar($pVal) && !str_starts_with((string) $pKey, '_')) {
                $vars[(string) $pKey] = (string) $pVal;
            }
        }

        $rawHtml = (string) ($tpl['body_html'] ?? '');
        $rawText = (string) ($tpl['body_text'] ?? '');
        $subject = $this->emailHandler->renderTemplateText((string) ($tpl['subject'] ?? ''), $vars, false);
        $bodyHtml = $this->emailHandler->renderTemplateText($rawHtml, $vars, true);
        $bodyText = $this->emailHandler->renderTemplateText($rawText, $vars, false);

        if (!$this->templateContainsUnsubscribePlaceholder($rawHtml)) {
            $bodyHtml .= $this->buildFallbackFooterHtml($lang, $bundle['unsubscribe_confirm_url']);
        }
        if ($bodyText !== '' && !$this->templateContainsUnsubscribePlaceholder($rawText)) {
            $bodyText .= $this->buildFallbackFooterText($lang, $bundle['unsubscribe_confirm_url']);
        }

        $actorId = max(1, (int) ($execContext->actorUserId ?? $sub['owner'] ?? 1));

        return $this->repository->enqueueMailWithHeaders([
            'template_id'     => !empty($tpl['id']) ? (int) $tpl['id'] : null,
            'smtp_id'         => !empty($tpl['smtp_id']) ? (int) $tpl['smtp_id'] : null,
            'recipient_email' => $email,
            'recipient_name'  => $fullName,
            'subject'         => $subject,
            'body_html'       => $bodyHtml,
            'body_text'       => $bodyText,
            'headers'         => $bundle['headers'],
            'actor_id'        => $actorId,
        ]);
    }

    /**
     * @param array<string, mixed> $sub
     * @param array<string, mixed> $params
     */
    private function resolveSubscriberLanguage(array $sub, array $params): string
    {
        $configuredDefault = strtolower(trim(RuntimeSettingResolver::getString(
            'newsletter.default_language',
            $this->pdo,
            $this->tablePrefix,
            'en'
        )));
        $fallback = preg_match(self::LANG_REGEX, $configuredDefault) === 1 ? $configuredDefault : 'en';

        $candidate = strtolower(trim((string) ($params['language_code'] ?? ($sub['language_code'] ?? ''))));

        return preg_match(self::LANG_REGEX, $candidate) === 1 ? $candidate : $fallback;
    }

    private function templateContainsUnsubscribePlaceholder(string $raw): bool
    {
        return str_contains($raw, 'unsubscribe_confirm_url') || str_contains($raw, 'unsubscribe_url');
    }

    private function buildFallbackFooterHtml(string $lang, string $confirmUrl): string
    {
        $safeUrl = htmlspecialchars($confirmUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        [$prefix, $cta] = $this->resolveLocalizedFooterCopy($lang);
        $safePrefix = htmlspecialchars($prefix, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeCta = htmlspecialchars($cta, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<hr><p><small>' . $safePrefix . ' <a href="' . $safeUrl . '">' . $safeCta . '</a>.</small></p>';
    }

    private function buildFallbackFooterText(string $lang, string $confirmUrl): string
    {
        [, $cta] = $this->resolveLocalizedFooterCopy($lang);

        return "\n\n---\n{$cta}: {$confirmUrl}";
    }

    /** @return array{0: string, 1: string} */
    private function resolveLocalizedFooterCopy(string $lang): array
    {
        $safeLang = preg_match(self::LANG_REGEX, $lang) === 1 ? $lang : 'en';
        $file = dirname(__DIR__, 8) . '/resources/translations/' . $safeLang . '/shop_part2.php';
        $catalog = is_file($file) ? (array) (require $file) : [];
        $prefix = (string) ($catalog['newsletter_email_footer_unsub_prefix'] ?? 'No longer wish to receive updates?');
        $cta = (string) ($catalog['newsletter_email_footer_unsub_label'] ?? 'Manage preferences or unsubscribe');

        return [$prefix, $cta];
    }
}
