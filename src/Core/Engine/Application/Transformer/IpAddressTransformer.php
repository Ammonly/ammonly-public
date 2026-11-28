<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * IP Address UiType Transformer.
 *
 * Handles UiType: ip_address.
 * Read: HTML-escapes IP address string for safe display.
 * Write: validates IPv4/IPv6 format; returns null for invalid input.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class IpAddressTransformer extends AbstractStringTransformer
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'ip_address';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        $ip = trim((string) $inputValue);
        $validated = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6);

        return $validated !== false ? $validated : null;
    }
}
