<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Validated Yii3 Hydrator DTO for `POST /htmx/pdf/queue/create` batch PDF export requests.
 */
final readonly class CreatePdfBatchQueueRequestDto
{
    /**
     * @param array<int|string, mixed>|string $recordIds
     */
    public function __construct(
        public int|string $templateId = 0,
        public string $moduleName = '',
        public string $module = '',
        public array|string $recordIds = [],
    ) {
    }

    public function resolvedTemplateId(): int
    {
        return is_numeric($this->templateId) ? (int) $this->templateId : 0;
    }

    public function resolvedModuleName(): string
    {
        $candidate = trim($this->moduleName) !== '' ? $this->moduleName : $this->module;

        return strtolower(trim($candidate));
    }

    /**
     * @return list<int>
     */
    public function resolvedRecordIds(): array
    {
        $items = [];
        if (is_array($this->recordIds)) {
            $items = array_map(static fn(mixed $v): int => is_numeric($v) ? (int) $v : 0, $this->recordIds);
        } elseif (trim($this->recordIds) !== '') {
            $items = array_map('intval', explode(',', $this->recordIds));
        }

        return array_values(array_unique(array_filter($items, static fn(int $id): bool => $id > 0)));
    }
}
