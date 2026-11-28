<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for `POST /api/v1/engine/{module}/filters/{filterId}/columns`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class SaveFilterColumnsRequestDto
{
    /**
     * @param list<mixed>|null          $columns
     * @param array<string, mixed>|null $filters
     */
    public function __construct(
        public ?array $columns = null,
        #[Data('letter_field')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $letterField = null,
        #[Data('sort_by')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $sortBy = null,
        #[Data('sort_order')]
        #[Trim]
        #[In(['ASC', 'DESC', 'asc', 'desc'], skipOnEmpty: true)]
        public ?string $sortOrder = null,
        #[Data('per_page')]
        #[Integer(min: 1, max: 500, skipOnEmpty: true)]
        public ?int $perPage = null,
        public ?array $filters = null,
        #[Data('record_status')]
        #[Integer(min: 0, max: 3, skipOnEmpty: true)]
        public ?int $recordStatus = null,
    ) {
    }

    public function hasStateKeys(): bool
    {
        return $this->sortBy !== null
            || $this->sortOrder !== null
            || $this->perPage !== null
            || $this->filters !== null
            || $this->recordStatus !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toStateInputArray(): array
    {
        $data = [];
        if ($this->sortBy !== null) {
            $data['sort_by'] = $this->sortBy;
        }
        if ($this->sortOrder !== null) {
            $data['sort_order'] = $this->sortOrder;
        }
        if ($this->perPage !== null) {
            $data['per_page'] = $this->perPage;
        }
        if ($this->filters !== null) {
            $data['filters'] = $this->filters;
        }
        if ($this->recordStatus !== null) {
            $data['record_status'] = $this->recordStatus;
        }

        return $data;
    }
}
