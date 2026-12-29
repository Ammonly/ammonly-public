<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\System\Pdf\Domain\Repository\DocumentVerificationRepositoryInterface;

/**
 * Application service verifying generated document authenticity by SHA-256 verification hash.
 */
final readonly class DocumentVerificationService
{
    public function __construct(private DocumentVerificationRepositoryInterface $verificationRepository)
    {
    }

    /**
     * Looks up a verification record by sanitized hash and records the verification touch.
     *
     * @return array<string, mixed>|null Verification record or null when the hash is empty or unknown.
     */
    public function verifyDocument(string $hash): ?array
    {
        if ($hash === '') {
            return null;
        }

        return $this->verificationRepository->findByHashAndTouch($hash);
    }
}
