<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Template\Application\Service\TemplateVariableResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Automation\Domain\Model\WorkflowExecutionContext;
use App\Modules\Automation\Infrastructure\Repository\SqlWorkflowDomainActionRepository;
use App\Modules\Automation\Infrastructure\Repository\SqlWorkflowNewsletterDispatchRepository;
use App\Modules\User\Newsletter\Application\Service\CrmNewsletterUnsubscribeLinkGenerator;
use Exception;
use PDO;

/**
 * Handles `#65 Workflows` email template rendering (`#22 mail_templates`) and `#21 mail_smtp` queue dispatch.
 *
 * @package App\Modules\Automation\Application\Service\Dag
 */
final readonly class WorkflowEmailActionHandler
{
    private string $tablePrefix;
    private SqlWorkflowDomainActionRepository $repository;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?SqlWorkflowDomainActionRepository $repository = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = $repository ?? new SqlWorkflowDomainActionRepository($this->pdo, $this->tablePrefix);
    }

    /**
     * Enqueues a notification email from `#22 mail_templates` into `{prefix}mod_mail_queue_records`.
     *
     * @param array<string, mixed> $params
     */
    public function executeActionSendEmailTemplate(
        WorkflowExecutionContext $execContext,
        array $params
    ): WorkflowExecutionContext {
        $recipientEmail = $this->resolveRecipientEmail($execContext, $params);
        $tplCode = trim((string) ($params['template_code'] ?? ''));
        if (
            $this->pdo === null
            || $tplCode === ''
            || $recipientEmail === ''
            || filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false
        ) {
            return $execContext;
        }

        $fallbackLocale = RuntimeSettingResolver::getString('default_locale', $this->pdo, $this->tablePrefix, 'en');
        $safeFallbackLocale = $fallbackLocale !== '' ? $fallbackLocale : 'en';
        $defaultLang = $safeFallbackLocale;
        if ($execContext->moduleName === 'newsletter') {
            $defaultLang = RuntimeSettingResolver::getString(
                'newsletter.default_language',
                $this->pdo,
                $this->tablePrefix,
                $safeFallbackLocale
            );
        }
        $safeDefaultLang = $defaultLang !== '' ? $defaultLang : 'en';
        $rawLang = trim((string) ($params['language_code']
            ?? $execContext->currentData['language_code']
            ?? ($execContext->currentData['lang'] ?? '')));
        $lang = $rawLang !== '' ? $rawLang : $safeDefaultLang;
        $tpl = $this->loadActiveEmailTemplate($tplCode, $lang);
        if ($tpl === null) {
            return $execContext;
        }

        $fullName = trim(
            (string) ($execContext->currentData['first_name'] ?? '')
            . ' '
            . (string) ($execContext->currentData['last_name'] ?? '')
        );
        $recipientName = trim((string) ($execContext->currentData['contact_name']
            ?? ($execContext->currentData['from_name'] ?? ($fullName !== '' ? $fullName : ''))));
        $vars = $this->buildTemplateVariables($execContext, $recipientName);
        $headers = $this->enrichNewsletterVariablesAndHeaders($execContext, $recipientEmail, $vars);
        $subject = $this->renderTemplateText((string) $tpl['subject'], $vars, false);
        $bodyHtml = $this->renderTemplateText((string) $tpl['body_html'], $vars, true);
        $bodyText = $this->renderTemplateText((string) ($tpl['body_text'] ?? ''), $vars, false);
        $actorId = max(1, (int) ($execContext->actorUserId ?? $execContext->currentData['owner'] ?? 1));

        $mailPayload = [
            'template_id'     => !empty($tpl['id']) ? (int) $tpl['id'] : null,
            'smtp_id'         => !empty($tpl['smtp_id']) ? (int) $tpl['smtp_id'] : null,
            'recipient_email' => $recipientEmail,
            'recipient_name'  => $recipientName,
            'subject'         => $subject,
            'body_html'       => $bodyHtml,
            'body_text'       => $bodyText,
            'headers'         => $headers,
            'actor_id'        => $actorId,
        ];
        $queueId = $headers !== []
            ? (new SqlWorkflowNewsletterDispatchRepository($this->pdo, $this->tablePrefix, $this->repository))
                ->enqueueMailWithHeaders($mailPayload)
            : $this->repository->enqueueMailRecord($mailPayload);

        return $queueId !== null
            ? $execContext->withCurrentData(array_merge($execContext->currentData, ['mail_queue_id' => $queueId]))
            : $execContext;
    }

    /**
     * Resolves and loads an active email template record from `#22 mail_templates`.
     *
     * @return array<string, mixed>|null
     */
    public function loadActiveEmailTemplate(string $tplCode, ?string $lang = null): ?array
    {
        if ($this->pdo === null || trim($tplCode) === '') {
            return null;
        }
        $effectiveLang = $lang ?? RuntimeSettingResolver::getString(
            'default_locale',
            $this->pdo,
            $this->tablePrefix,
            'en'
        );

        $found = $this->repository->getMailTemplateRepository()->findTemplate($tplCode, $effectiveLang, true);
        if ($found !== null) {
            return $found;
        }
        $defaultsFile = dirname(__DIR__, 6) . '/config/mail/default_templates.php';
        $catalog = is_file($defaultsFile) ? (array) (require $defaultsFile) : [];

        return isset($catalog[$tplCode])
            ? \App\Core\Mail\Infrastructure\Repository\SqlSystemMailTemplateRepository::resolveFallbackTemplate(
                $tplCode,
                $effectiveLang
            )
            : null;
    }

    /**
     * Renders placeholder variables inside template string in a single pass so substituted values
     * containing `{{ other_var }}` are never re-expanded (second-order template injection defense).
     *
     * @param array<string, string> $vars
     */
    public function renderTemplateText(string $text, array $vars, bool $escapeHtml = true): string
    {
        if ($text === '' || $vars === [] || !str_contains($text, '{{')) {
            return $text;
        }

        return (string) preg_replace_callback(
            '/\{\{\s*([^\s{}]+)\s*\}\}/u',
            static function (array $matches) use ($vars, $escapeHtml): string {
                $key = $matches[1];
                if (!array_key_exists($key, $vars)) {
                    return $matches[0];
                }
                $raw = (string) $vars[$key];

                return $escapeHtml ? htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $raw;
            },
            $text
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function resolveRecipientEmail(WorkflowExecutionContext $execContext, array $params): string
    {
        $direct = (string) ($execContext->currentData['from_email']
            ?? ($execContext->currentData['contact_email']
                ?? ($execContext->currentData['email'] ?? ($params['recipient_email'] ?? ''))));
        if ($direct !== '' || $this->pdo === null) {
            return $direct;
        }

        $recipientType = (string) ($params['recipient_type'] ?? 'requester_contacts');
        if ($recipientType === 'ticket_owner' || $recipientType === 'record_owner') {
            $ownerEmail = $this->repository->lookupUserEmail((int) ($execContext->currentData['owner'] ?? 0));
            if ($ownerEmail !== '') {
                return $ownerEmail;
            }
        }

        return $this->repository->lookupContactEmail(
            (int) ($execContext->currentData['contact_id'] ?? 0),
            $execContext->moduleName,
            $execContext->recordId
        );
    }

    /**
     * @return array<string, string>
     */
    private function buildTemplateVariables(WorkflowExecutionContext $execContext, string $recipientName): array
    {
        $vars = [
            'ticket_no'    => (string) ($execContext->currentData['ticket_no'] ?? ''),
            'ticket_id'    => (string) ($execContext->currentData['ticket_id'] ?? ($execContext->recordId ?? '')),
            'subject'      => (string) ($execContext->currentData['subject'] ?? ''),
            'contact_name' => $recipientName,
        ];

        foreach ($execContext->currentData as $key => $val) {
            if (is_scalar($val) || $val === null) {
                $strVal = (string) ($val ?? '');
                $vars[(string) $key] = $strVal;
                $vars['record.' . $key] = $strVal;
            }
        }

        if ($this->pdo !== null) {
            $this->enrichVariablesFromResolver($execContext, $vars);
        }

        return $vars;
    }

    /**
     * @param array<string, string> $vars
     * @return array<string, string>
     */
    private function enrichNewsletterVariablesAndHeaders(
        WorkflowExecutionContext $execContext,
        string $recipientEmail,
        array &$vars,
    ): array {
        if ($execContext->moduleName !== 'newsletter') {
            return [];
        }
        $tier = $this->tablePrefix === AppTier::panel()->prefix() ? AppTier::panel() : AppTier::crm();
        $bundle = (new CrmNewsletterUnsubscribeLinkGenerator($this->pdo, $tier))
            ->buildUnsubscribeBundle($recipientEmail);
        $vars['unsubscribe_confirm_url'] = $bundle['unsubscribe_confirm_url'];
        $vars['unsubscribe_url'] = $bundle['unsubscribe_confirm_url'];
        $vars['app_name'] = $vars['app_name']
            ?? RuntimeSettingResolver::getString('app_name', $this->pdo, $this->tablePrefix, 'Store');

        $status = strtolower(trim((string) ($execContext->currentData['newsletter_status'] ?? '')));

        return in_array($status, ['confirmed', 'subscribed'], true) ? $bundle['headers'] : [];
    }

    /** @param array<string, string> $vars */
    private function enrichVariablesFromResolver(WorkflowExecutionContext $execContext, array &$vars): void
    {
        try {
            $targetModule = (string) ($execContext->currentData['_context_module'] ?? $execContext->moduleName);
            $targetId = isset($execContext->currentData['ticket_id']) && $execContext->recordId === null
                ? (int) $execContext->currentData['ticket_id']
                : $execContext->recordId;

            $resolver = new TemplateVariableResolver($this->pdo, null, null, null, $this->tablePrefix);
            $context = $resolver->resolveContext($targetModule, $targetId, $execContext->currentData);
            $this->flattenContextRecursive($context, '', $vars);

            foreach ((array) ($context['record'] ?? []) as $rKey => $rVal) {
                if (is_scalar($rVal) && !isset($vars[$rKey])) {
                    $vars[(string) $rKey] = (string) $rVal;
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * @param array<string, mixed>  $source
     * @param array<string, string> $target
     */
    private function flattenContextRecursive(array $source, string $prefix, array &$target): void
    {
        foreach ($source as $key => $val) {
            $fullKey = $prefix !== '' ? $prefix . '.' . $key : (string) $key;
            if (is_array($val)) {
                $this->flattenContextRecursive($val, $fullKey, $target);
            } elseif (is_scalar($val) || $val === null) {
                $target[$fullKey] = (string) ($val ?? '');
            }
        }
    }
}
