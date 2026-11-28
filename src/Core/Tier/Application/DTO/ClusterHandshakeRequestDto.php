<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO received by a standalone tier node during Panel cluster handshake.
 *
 * @package App\Core\Tier\Application\DTO
 */
final class ClusterHandshakeRequestDto
{
    private const array ALLOWED_ALGORITHMS = ['ed25519', 'rsa-sha256'];

    #[Required(message: 'One-time join secret is required.')]
    #[Length(min: 32, max: 256)]
    public string $joinSecret = '';

    #[Required(message: 'Panel node UUID is required.')]
    #[Length(min: 8, max: 64)]
    public string $panelNodeUuid = '';

    #[Required(message: 'Panel fingerprint is required.')]
    #[Length(min: 16, max: 128)]
    public string $panelFingerprint = '';

    #[Required(message: 'Panel public key is required.')]
    #[Length(min: 16, max: 8192)]
    public string $panelPublicKey = '';

    #[In(self::ALLOWED_ALGORITHMS, strict: true, message: 'Unsupported cluster signature algorithm.')]
    public string $panelAlgorithm = 'ed25519';

    #[Required(message: 'Panel base URL is required.')]
    #[Length(min: 8, max: 255)]
    public string $panelUrl = '';

    #[Required(message: 'Sealed cluster credentials envelope is required.')]
    #[Length(min: 24, max: 16384)]
    public string $sealedCredentials = '';

    public int $timestamp = 0;

    public function __construct(
        string $joinSecret = '',
        string $panelNodeUuid = '',
        string $panelFingerprint = '',
        string $panelPublicKey = '',
        string $panelAlgorithm = 'ed25519',
        string $panelUrl = '',
        string $sealedCredentials = '',
    ) {
        $this->joinSecret = trim($joinSecret);
        $this->panelNodeUuid = trim($panelNodeUuid);
        $this->panelFingerprint = trim($panelFingerprint);
        $this->panelPublicKey = trim($panelPublicKey);
        $this->panelAlgorithm = strtolower(trim($panelAlgorithm !== '' ? $panelAlgorithm : 'ed25519'));
        $this->panelUrl = trim($panelUrl);
        $this->sealedCredentials = trim($sealedCredentials);
    }

    public function withTimestamp(int $timestamp): self
    {
        $this->timestamp = $timestamp;

        return $this;
    }
}
