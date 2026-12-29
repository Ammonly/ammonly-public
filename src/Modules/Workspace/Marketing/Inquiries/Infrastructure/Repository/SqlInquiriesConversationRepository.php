<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Inquiries\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Marketing\Inquiries\Domain\Repository\InquiriesConversationRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL repository managing `c_mod_inquiry_messages_records` and Inquiry response metadata.
 */
final readonly class SqlInquiriesConversationRepository implements InquiriesConversationRepositoryInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string WHERE_ACTIVE_ID = 'WHERE `id` = :id AND `special_access` = 1';

    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix('workspace');
    }

    public function getThread(int $inquiryId): array
    {
        if ($this->pdo === null || $inquiryId <= 0) {
            return [];
        }

        $msgTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_inquiry_messages_records');
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `inquiry_id`, `sender_type`, `sender_name`, `sender_user_id`, '
            . '`message`, `is_internal`, `is_read_by_customer`, `sync_uuid`, `created_at` '
            . "FROM {$msgTable} WHERE `inquiry_id` = :inquiry_id "
            . 'ORDER BY `created_at` ASC, `id` ASC'
        );
        if ($stmt === false) {
            return [];
        }
        $stmt->execute([':inquiry_id' => $inquiryId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findInquiryHeader(int $inquiryId): ?array
    {
        if ($this->pdo === null || $inquiryId <= 0) {
            return null;
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_inquiries_records');
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `inquiry_number`, `subject`, `inquiry_status`, `inquiry_source`, '
            . '`inquiry_priority`, `contact_id`, `company_id`, `product_id`, `service_id`, '
            . '`opportunity_id`, `requester_first_name`, `requester_last_name`, '
            . '`requester_email`, `question_body`, `public_answer`, `is_public_faq`, '
            . '`first_response_at`, `resolved_at`, `owner` '
            . "FROM {$table} " . self::WHERE_ACTIVE_ID . ' LIMIT 1'
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->execute([':id' => $inquiryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function appendMessage(
        int $inquiryId,
        string $senderType,
        string $senderName,
        ?int $senderUserId,
        string $message,
        array $options = []
    ): int {
        if ($this->pdo === null || $inquiryId <= 0 || trim($message) === '') {
            return 0;
        }

        $isInternal = (bool) ($options['is_internal'] ?? false);
        $syncUuid = isset($options['sync_uuid']) ? (string) $options['sync_uuid'] : null;
        $markPublicFaq = isset($options['mark_public_faq']) ? (bool) $options['mark_public_faq'] : null;

        $now = gmdate(self::DATETIME_FORMAT);
        $normalizedType = in_array($senderType, ['customer', 'agent', 'system'], true) ? $senderType : 'agent';
        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $messageId = $this->insertMessageRow([
                'inquiry_id'      => $inquiryId,
                'normalized_type' => $normalizedType,
                'sender_name'     => $senderName,
                'sender_user_id'  => $senderUserId,
                'message'         => $message,
                'is_internal'     => $isInternal,
                'sync_uuid'       => $syncUuid,
                'now'             => $now,
            ]);
            if ($messageId <= 0) {
                $this->rollbackIfOwned($ownsTx);
                return 0;
            }

            $this->updateHeaderAfterMessage($inquiryId, $normalizedType, $message, $isInternal, $now, $markPublicFaq);
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $messageId;
        } catch (Exception $e) {
            $this->rollbackIfOwned($ownsTx);
            throw $e;
        }
    }

    public function toggleFaq(
        int $inquiryId,
        bool $isPublicFaq,
        ?string $publicAnswer = null,
        ?int $sourceMessageId = null
    ): bool {
        if ($this->pdo === null || $inquiryId <= 0) {
            return false;
        }

        $resolvedAnswer = $this->resolveFaqAnswerText($inquiryId, $isPublicFaq, $publicAnswer, $sourceMessageId);
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_inquiries_records');
        $params = [
            ':faq' => $isPublicFaq ? 1 : 0,
            ':now' => gmdate(self::DATETIME_FORMAT),
            ':id'  => $inquiryId,
        ];
        $answerClause = '';
        if ($resolvedAnswer !== null) {
            $answerClause = ', `public_answer` = :ans';
            $params[':ans'] = $resolvedAnswer;
        }

        $stmt = $this->pdo->prepare(
            "UPDATE {$table} SET `is_public_faq` = :faq{$answerClause}, `updated_at` = :now "
            . self::WHERE_ACTIVE_ID
        );

        return $stmt !== false && $stmt->execute($params);
    }

    /**
     * @param array{
     *     inquiry_id: int,
     *     normalized_type: string,
     *     sender_name: string,
     *     sender_user_id: ?int,
     *     message: string,
     *     is_internal: bool,
     *     sync_uuid: ?string,
     *     now: string
     * } $rowData
     */
    private function insertMessageRow(array $rowData): int
    {
        $msgTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_inquiry_messages_records');
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$msgTable} "
            . '(`inquiry_id`, `sender_type`, `sender_name`, `sender_user_id`, `message`, '
            . '`is_internal`, `is_read_by_customer`, `sync_uuid`, `created_at`) '
            . 'VALUES (:inq, :stype, :sname, :suid, :msg, :internal, :read_cust, :uuid, :now)'
        );
        if ($stmt === false) {
            return 0;
        }

        $trimmedUuid = $rowData['sync_uuid'] !== null ? trim($rowData['sync_uuid']) : '';
        $trimmedSender = trim($rowData['sender_name']);
        $normalizedType = $rowData['normalized_type'];
        $senderUserId = $rowData['sender_user_id'];
        $stmt->execute([
            ':inq'       => $rowData['inquiry_id'],
            ':stype'     => $normalizedType,
            ':sname'     => mb_substr($trimmedSender !== '' ? $trimmedSender : 'Workspace Agent', 0, 128),
            ':suid'      => ($senderUserId !== null && $senderUserId > 0) ? $senderUserId : null,
            ':msg'       => $rowData['message'],
            ':internal'  => $rowData['is_internal'] ? 1 : 0,
            ':read_cust' => ($normalizedType === 'customer' || $rowData['is_internal']) ? 1 : 0,
            ':uuid'      => $trimmedUuid !== '' ? $trimmedUuid : self::generateUuidV4(),
            ':now'       => $rowData['now'],
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function updateHeaderAfterMessage(
        int $inquiryId,
        string $senderType,
        string $message,
        bool $isInternal,
        string $now,
        ?bool $markPublicFaq
    ): void {
        if ($isInternal || $senderType !== 'agent') {
            return;
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_inquiries_records');
        $faqClause = $markPublicFaq === true ? ', `is_public_faq` = 1' : '';
        $answerSql = $markPublicFaq === true
            ? ', `public_answer` = :public_answer'
            : ", `public_answer` = COALESCE(NULLIF(`public_answer`, ''), :public_answer)";

        $sql = "UPDATE {$table} SET "
            . '`first_response_at` = COALESCE(`first_response_at`, :now_resp), '
            . "`inquiry_status` = CASE WHEN `inquiry_status` IN ('new', 'in_progress') "
            . "THEN 'answered' ELSE `inquiry_status` END, "
            . '`updated_at` = :now_upd' . $answerSql . $faqClause . ' '
            . self::WHERE_ACTIVE_ID;

        $stmt = $this->pdo->prepare($sql);
        if ($stmt !== false) {
            $stmt->execute([
                ':now_resp'      => $now,
                ':now_upd'       => $now,
                ':public_answer' => $message,
                ':id'            => $inquiryId,
            ]);
        }
    }

    private function resolveFaqAnswerText(
        int $inquiryId,
        bool $isPublicFaq,
        ?string $publicAnswer,
        ?int $sourceMessageId
    ): ?string {
        $resolved = null;
        if ($publicAnswer !== null && trim($publicAnswer) !== '') {
            $resolved = trim($publicAnswer);
        } elseif ($sourceMessageId !== null && $sourceMessageId > 0) {
            $resolved = $this->findMessageBodyById($inquiryId, $sourceMessageId);
        } elseif ($isPublicFaq) {
            $header = $this->findInquiryHeader($inquiryId);
            if ($header !== null && trim((string) ($header['public_answer'] ?? '')) === '') {
                $resolved = $this->findLatestPublicAgentMessage($inquiryId);
            }
        }

        return $resolved;
    }

    private function findMessageBodyById(int $inquiryId, int $messageId): ?string
    {
        $msgTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_inquiry_messages_records');
        $stmt = $this->pdo->prepare(
            "SELECT `message` FROM {$msgTable} "
            . "WHERE `id` = :mid AND `inquiry_id` = :inq AND `is_internal` = 0 AND `sender_type` = 'agent' LIMIT 1"
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->execute([':mid' => $messageId, ':inq' => $inquiryId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && trim((string) $val) !== '') ? trim((string) $val) : null;
    }

    private function findLatestPublicAgentMessage(int $inquiryId): ?string
    {
        $msgTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_inquiry_messages_records');
        $stmt = $this->pdo->prepare(
            "SELECT `message` FROM {$msgTable} "
            . "WHERE `inquiry_id` = :inq AND `sender_type` = 'agent' AND `is_internal` = 0 "
            . 'ORDER BY `id` DESC LIMIT 1'
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->execute([':inq' => $inquiryId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && trim((string) $val) !== '') ? trim((string) $val) : null;
    }

    private function rollbackIfOwned(bool $ownsTx): void
    {
        if ($ownsTx && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
