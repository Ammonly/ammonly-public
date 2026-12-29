<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentAttachment;
use App\Modules\Workspace\Start\Comments\Infrastructure\Hydrator\CommentRelationHydrator;
use PDO;

/**
 * SQL Repository for comment file attachment persistence and lookup across tiers (p_, h_, c_, s_).
 *
 * @package App\Modules\Workspace\Start\Comments\Infrastructure\Repository
 */
final readonly class SqlCommentAttachmentRepository
{
    private const string SQL_WHERE_ID = ' WHERE id = :id';

    private string $safeTableAttachments;

    public function __construct(
        private PDO $pdo,
        private CommentRelationHydrator $hydrator,
        ?string $tablePrefix = null
    ) {
        $prefix = ($tablePrefix !== null && $tablePrefix !== '')
            ? $tablePrefix
            : (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix('comments');
        $this->safeTableAttachments = SqlIdentifierValidator::quote($prefix . 'mod_comment_attachments_records');
    }

    private function getSelectAttachmentsBase(): string
    {
        return 'SELECT id, comment_id, file_name, file_path, file_size, '
            . 'file_extension, mime_type, token, created_by, created_at '
            . 'FROM ' . $this->safeTableAttachments;
    }

    /** Persists new comment attachment. */
    public function saveAttachment(CommentAttachment $attachment): int
    {
        $sql = 'INSERT INTO ' . $this->safeTableAttachments . ' ('
            . 'comment_id, file_name, file_path, file_size, '
            . 'file_extension, mime_type, token, created_by, created_at'
            . ') VALUES ('
            . ':comment_id, :file_name, :file_path, :file_size, '
            . ':file_extension, :mime_type, :token, :created_by, :created_at'
            . ')';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':comment_id'     => $attachment->commentId,
            ':file_name'      => $attachment->fileName,
            ':file_path'      => $attachment->filePath,
            ':file_size'      => $attachment->fileSize,
            ':file_extension' => $attachment->fileExtension,
            ':mime_type'      => $attachment->mimeType,
            ':token'          => $attachment->token,
            ':created_by'     => $attachment->createdBy,
            ':created_at'     => $attachment->createdAt,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** Finds attachment by primary key ID. */
    public function findAttachmentById(int $attachmentId): ?CommentAttachment
    {
        $stmt = $this->pdo->prepare($this->getSelectAttachmentsBase() . self::SQL_WHERE_ID);
        $stmt->execute([':id' => $attachmentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrator->hydrateAttachment($row) : null;
    }

    /** Finds attachment by unique public token using timing-safe exact comparison. */
    public function findAttachmentByToken(string $token): ?CommentAttachment
    {
        if ($token === '') {
            return null;
        }

        $stmt = $this->pdo->prepare($this->getSelectAttachmentsBase() . ' WHERE token = :token');
        $stmt->execute([':token' => $token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !hash_equals((string) ($row['token'] ?? ''), $token)) {
            return null;
        }

        return $this->hydrator->hydrateAttachment($row);
    }

    /** Deletes attachment record from database. */
    public function deleteAttachment(int $attachmentId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM ' . $this->safeTableAttachments . self::SQL_WHERE_ID);

        return $stmt->execute([':id' => $attachmentId]);
    }
}
