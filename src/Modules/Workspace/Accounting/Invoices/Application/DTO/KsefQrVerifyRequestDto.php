<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for verifying KSeF 2.0 QR codes (`KOD I` + optional `KOD II`)
 * via `POST /api/v1/ksef/qr-verify`.
 */
final class KsefQrVerifyRequestDto
{
    #[Data('qr_code_i_url')]
    #[Required]
    #[Length(min: 24, max: 1024)]
    public string $qrCodeIUrl = '';

    #[Data('qr_code_ii_url')]
    #[Length(max: 2048, skipOnEmpty: true)]
    public ?string $qrCodeIIUrl = null;

    #[Data('register_offline_stub')]
    public bool $registerOfflineStub = true;
}
