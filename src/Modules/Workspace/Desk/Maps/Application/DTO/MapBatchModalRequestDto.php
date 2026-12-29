<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for HTMX Map batch modal (`/htmx/maps/batch-modal`).
 */
final class MapBatchModalRequestDto
{
    private const int MAX_IDS = 200;

    #[Data('module')]
    #[In(['companies', 'partners', 'contacts', 'leads', 'structure', 'system_structure', 'logs_auth'])]
    public string $module = 'companies';

    #[Data('ids')]
    #[Length(max: 4096, skipOnEmpty: true)]
    public string $ids = '';

    /** @return list<int> */
    public function parseIds(): array
    {
        if (trim($this->ids) === '') {
            return [];
        }
        $unique = [];
        foreach (explode(',', $this->ids) as $raw) {
            $id = (int) trim($raw);
            if ($id > 0) {
                $unique[$id] = $id;
                if (count($unique) >= self::MAX_IDS) {
                    break;
                }
            }
        }

        return array_values($unique);
    }
}
