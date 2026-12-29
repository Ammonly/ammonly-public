<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Exception raised by KSeF 2.0 safety guards, cryptography primitives, or transport operations.
 */
final class KsefIntegrationException extends RuntimeException
{
    public function __construct(
        string $message,
        int $code = 500,
        public readonly ?string $ksefExceptionCode = null,
    ) {
        parent::__construct($message, $code);
    }

    public static function productionEnvironmentBlocked(string $reason): self
    {
        return new self(
            'KSeF Safety Guard blocked operation: ' . $reason,
            403,
            'KSEF_PRODUCTION_FORBIDDEN'
        );
    }

    public static function integrationInactive(): self
    {
        return new self(
            'KSeF 2.0 integration is currently inactive. Enable a non-production profile in Integrations (#80) first.',
            409,
            'KSEF_INTEGRATION_INACTIVE'
        );
    }

    public static function personInvoiceDisabled(): self
    {
        return new self(
            'Named consumer invoice (PERS) submission to KSeF is disabled by policy '
            . '(send_person_invoices_to_ksef=false).',
            409,
            'KSEF_B2C_DISABLED'
        );
    }

    public static function cryptoFailure(string $detail): self
    {
        return new self('KSeF 2.0 cryptographic operation failed: ' . $detail, 500, 'KSEF_CRYPTO_ERROR');
    }

    public static function transportError(string $detail): self
    {
        return new self('KSeF 2.0 transport failure: ' . $detail, 502, 'KSEF_TRANSPORT_ERROR');
    }

    public static function apiProblem(int $httpStatus, string $detail, ?string $ksefCode = null): self
    {
        return new self($detail, $httpStatus >= 400 ? $httpStatus : 502, $ksefCode ?? 'KSEF_API_ERROR');
    }
}
