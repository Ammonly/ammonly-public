<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Engine\Application\Transformer\MultiSelectTransformer;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * SQL repository for `#65 Workflows` newsletter campaign dispatch and RFC 8058 header-aware mail queueing.
 *
 * @package App\Modules\Automation\Infrastructure\Repository
 */
final readonly class SqlWorkflowNewsletterDispatchRepository
{
    private const array SUBSCRIBER_COLUMNS = [
        'id', 'first_name', 'last_name', 'email', 'categories',
        'newsletter_status', 'language_code', 'special_access', 'owner',
    ];

    private string $tablePrefix;
    private SqlWorkflowDomainActionRepository $domainRepo;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?SqlWorkflowDomainActionRepository $domainRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->domainRepo = $domainRepo ?? new SqlWorkflowDomainActionRepository($this->pdo, $this->tablePrefix);
    }

    /** @return array<string, mixed>|null */
    public function findSubscriberById(int $recordId): ?array
    {
        $table = $this->resolveNewsletterTable();
        if ($this->pdo === null || $recordId <= 0 || $table === null) {
            return null;
        }
        $cols = '`' . implode('`, `', self::SUBSCRIBER_COLUMNS) . '`';
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM `{$table}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function findActiveSubscribers(?string $requiredCategory = null, int $limit = 500): array
    {
        $table = $this->resolveNewsletterTable();
        if ($this->pdo === null || $table === null) {
            return [];
        }
        $safeLimit = max(1, min(2000, $limit));
        $cols = '`' . implode('`, `', self::SUBSCRIBER_COLUMNS) . '`';
        $stmt = $this->pdo->prepare(
            "SELECT {$cols} FROM `{$table}` "
            . "WHERE `newsletter_status` = 'subscribed' AND `special_access` = 1 "
            . "ORDER BY `id` ASC LIMIT {$safeLimit}"
        );
        $stmt->execute();
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $cat = strtolower(trim((string) $requiredCategory));
        if ($cat === '') {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            fn(array $r): bool => $this->subscriberMatchesCategory($r, $cat)
        ));
    }

    /** @param array<string, mixed> $row */
    public function subscriberMatchesCategory(array $row, string $requiredCategory): bool
    {
        $clean = strtolower(trim($requiredCategory));
        if ($clean === '' || $clean === '*') {
            return true;
        }
        $parsed = array_map(
            'strtolower',
            MultiSelectTransformer::parseKeys($row['categories'] ?? null)
        );

        return in_array($clean, $parsed, true);
    }

    /** @param array<string, mixed> $payload */
    public function enqueueMailWithHeaders(array $payload): ?int
    {
        $headers = is_array($payload['headers'] ?? null) ? $payload['headers'] : [];
        $rawTable = $this->tablePrefix . 'mod_mail_queue_records';
        if (
            $this->pdo === null
            || $headers === []
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'headers_json')
        ) {
            return $this->pdo !== null ? $this->domainRepo->enqueueMailRecord($payload) : null;
        }

        $tplRepo = $this->domainRepo->getMailTemplateRepository();
        $explicitSmtpId = (isset($payload['smtp_id']) && (int) $payload['smtp_id'] > 0)
            ? (int) $payload['smtp_id']
            : null;
        $resolvedSmtpId = $explicitSmtpId ?? $tplRepo->findDefaultSmtpId();
        if ($resolvedSmtpId === null && $tplRepo->hasSmtpTable()) {
            return null;
        }
        $smtpId = $resolvedSmtpId ?? 1;
        $actorId = max(1, (int) ($payload['actor_id'] ?? 1));
        $safeTable = SqlIdentifierValidator::quote($rawTable);

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$safeTable} (`template_id`, `smtp_id`, `recipient_email`, `recipient_name`, `subject`, "
            . '`body_html`, `body_text`, `headers_json`, `status`, `priority`, `dispatch_mode`, `created_by`, `owner`) '
            . 'VALUES (:tpl_id, :smtp_id, :email, :name, :subject, :html, :text, :hdr, '
            . "'pending', 'normal', 'automatic', :uid, :owner)"
        );
        $stmt->execute([
            ':tpl_id'  => $payload['template_id'] ?? null,
            ':smtp_id' => $smtpId,
            ':email'   => (string) $payload['recipient_email'],
            ':name'    => (string) ($payload['recipient_name'] ?? ''),
            ':subject' => (string) $payload['subject'],
            ':html'    => (string) $payload['body_html'],
            ':text'    => (string) ($payload['body_text'] ?? ''),
            ':hdr'     => (string) json_encode($headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ':uid'     => $actorId,
            ':owner'   => $actorId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function resolveNewsletterTable(): ?string
    {
        if ($this->pdo === null) {
            return null;
        }
        $table = $this->tablePrefix . 'mod_newsletter_records';
        if (!SqlIdentifierValidator::isValid($table)) {
            return null;
        }

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $table) !== [] ? $table : null;
    }
}
