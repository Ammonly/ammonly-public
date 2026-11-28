<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security\Algorithm;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\SignatureAlgorithmInterface;

/**
 * Signature verification strategy for RSA with SHA-256 via OpenSSL.
 *
 * @package App\Core\Updater\Security\Algorithm
 */
final class RsaSha256Algorithm implements SignatureAlgorithmInterface
{
    /** @var list<string> */
    private const array SUPPORTED = ['rsa-sha256', 'rs256', 'rsa'];

    public function supports(string $algorithm): bool
    {
        return in_array(strtolower(trim($algorithm)), self::SUPPORTED, true);
    }

    public function verify(string $payload, string $signatureBase64, string $publicKey): bool
    {
        if (!function_exists('openssl_verify')) {
            return false;
        }

        $rawSig = base64_decode(trim($signatureBase64), true);
        if ($rawSig === false || $rawSig === '') {
            return false;
        }

        $result = @openssl_verify($payload, $rawSig, trim($publicKey), OPENSSL_ALGO_SHA256);
        return $result === 1;
    }
}
