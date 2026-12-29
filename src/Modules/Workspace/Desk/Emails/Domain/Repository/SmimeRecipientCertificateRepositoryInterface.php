<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for per-tier S/MIME recipient public X.509 certificates.
 */
interface SmimeRecipientCertificateRepositoryInterface
{
    public function storeCertificate(
        int $ownerUserId,
        string $rawPem,
        ?string $emailOverride = null,
        bool $allowOverwrite = true,
        bool $requireCertEmailMatch = false,
    ): bool;

    /**
     * @param list<string> $rawRecipients
     * @return array<string, string>
     */
    public function findCertificatesForRecipients(int $ownerUserId, array $rawRecipients): array;
}
