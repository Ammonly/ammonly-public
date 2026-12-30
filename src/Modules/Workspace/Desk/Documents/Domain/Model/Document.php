<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain model representing a Document entity.
 *
 * @package App\Modules\Workspace\Desk\Documents\Domain\Model
 */
final readonly class Document
{
    /**
     * Document constructor.
     *
     * @param int         $id             Unique record identifier.
     * @param string      $documentName   Title or filename of the document.
     * @param string      $documentType   Document kind: internal, external, or link.
     * @param string      $documentStatus Current state: draft, verification, accepted, rejected.
     * @param string|null $expiryDate     Optional validity expiration date (YYYY-MM-DD).
     * @param string|null $extension      File extension or format tag (e.g. pdf, docx).
     * @param string|null $linkUrl        Optional external document URL.
     * @param string|null $leadIn         Executive summary or lead-in text.
     * @param string|null $description    Full document content or detailed description.
     * @param string      $currentVersion Current semantic version string (e.g. 1.0).
     * @param int|null    $companyId      Associated company identifier.
     * @param int|null    $contactId      Associated contact identifier.
     * @param int|null    $projectId      Associated project identifier.
     * @param int|null    $taskId         Associated project task identifier.
     * @param int|null    $contractId     Associated contract identifier.
     * @param int|null    $ticketId       Associated support ticket identifier.
     * @param bool        $isActive       Active state flag.
     * @param int         $createdBy      Creator user identifier.
     * @param int         $owner          Owner user identifier.
     * @param string      $createdAt      Record creation timestamp.
     * @param string      $updatedAt      Record modification timestamp.
     * @param int         $recordStatus   System record status (1=active, 0=archived).
     */
    public function __construct(
        public int $id,
        public string $documentName,
        public string $documentType = 'internal',
        public string $documentStatus = 'draft',
        public ?string $expiryDate = null,
        public ?string $extension = null,
        public ?string $linkUrl = null,
        public ?string $leadIn = null,
        public ?string $description = null,
        public string $currentVersion = '1.0',
        public ?int $companyId = null,
        public ?int $contactId = null,
        public ?int $projectId = null,
        public ?int $taskId = null,
        public ?int $contractId = null,
        public ?int $ticketId = null,
        public bool $isActive = true,
        public int $createdBy = 1,
        public int $owner = 1,
        public string $createdAt = '',
        public string $updatedAt = '',
        public int $recordStatus = 1,
    ) {
    }

    /**
     * Indicates whether the document has been approved for production use.
     *
     * @return bool True if accepted, false otherwise.
     */
    public function isAccepted(): bool
    {
        return $this->documentStatus === 'accepted';
    }

    /**
     * Indicates whether the document is still in draft state.
     *
     * @return bool True if draft, false otherwise.
     */
    public function isDraft(): bool
    {
        return $this->documentStatus === 'draft';
    }
}
