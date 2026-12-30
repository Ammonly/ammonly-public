<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\CostInvoices\Application\Service\CostInvoiceIntakeOrchestrator;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;

/**
 * Validated request DTO for `POST /api/v1/cost-invoices/import` (JSON base64 batch or multipart companion fields).
 */
final class CostInvoiceImportRequestDto
{
    private const int MAX_BASE64_LENGTH = 14_500_000;

    #[Data('locale')]
    #[In(['en', 'pl'], skipOnEmpty: true)]
    public string $locale = 'en';

    /** @var list<array{name?: mixed, mime_type?: mixed, data_base64?: mixed}> */
    #[Data('files')]
    #[Count(max: CostInvoiceIntakeOrchestrator::MAX_BATCH_FILES, skipOnEmpty: true)]
    #[Callback(method: 'validateFilesStructure')]
    public array $files = [];

    public static function validateFilesStructure(mixed $value): Result
    {
        $result = new Result();
        if (!is_array($value)) {
            return $result->addError('Uploaded files batch must be an array.');
        }

        foreach ($value as $idx => $item) {
            if (!is_array($item)) {
                return $result->addError('Each file entry must be an object.', valuePath: [(string) $idx]);
            }
            $name = trim((string) ($item['name'] ?? ''));
            $b64 = trim((string) ($item['data_base64'] ?? ($item['dataBase64'] ?? '')));
            if ($name === '' || mb_strlen($name, 'UTF-8') > 180) {
                $result->addError('File name must be between 1 and 180 characters.', valuePath: [(string) $idx]);
            }
            if ($b64 === '' || strlen($b64) > self::MAX_BASE64_LENGTH) {
                $result->addError('File base64 payload is empty or exceeds 10 MB.', valuePath: [(string) $idx]);
            }
        }

        return $result;
    }
}
