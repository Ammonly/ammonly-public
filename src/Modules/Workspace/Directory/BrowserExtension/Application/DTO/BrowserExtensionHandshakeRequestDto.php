<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for verifying the browser extension's mutual HMAC-SHA256 handshake proof
 * and pre-checking candidate contacts for duplicates and matching CRM companies.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Application\DTO
 */
final readonly class BrowserExtensionHandshakeRequestDto
{
    /**
     * @param list<array<string, mixed>> $candidates
     */
    public function __construct(
        #[Required]
        #[Regex(pattern: '/^bext_[a-f\d]{24}$/', message: 'Invalid pairing identifier format.')]
        public string $pairing_id = '',
        #[Required]
        #[Regex(pattern: '/^[a-f\d]{32}$/', message: 'Invalid server nonce format.')]
        public string $server_nonce = '',
        #[Required]
        #[Regex(pattern: '/^[a-f\d]{32}$/', message: 'Invalid extension nonce format.')]
        public string $ext_nonce = '',
        #[Required]
        #[Regex(pattern: '/^[a-f\d]{64}$/', message: 'Invalid batch SHA-256 digest format.')]
        public string $batch_sha256 = '',
        #[Required]
        #[Regex(pattern: '/^[a-f\d]{64}$/', message: 'Invalid client HMAC proof format.')]
        public string $client_proof_mac = '',
        #[Count(max: 50, greaterThanMaxMessage: 'Cannot inspect more than 50 candidate contacts at once.')]
        public array $candidates = [],
    ) {
    }
}
