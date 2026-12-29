<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Exception\KsefIntegrationException;
use OpenSSLAsymmetricKey;

/**
 * KSeF 2.0 cryptographic engine: AES-256-CBC (PKCS#7), RFC 8017 RSAES-OAEP-SHA256 (MGF1-SHA256),
 * and Offline Type 2 Certificate QR signing (ECDSA P-256 IEEE P1363 raw R||S & RSA-SHA256).
 */
final readonly class KsefCryptographyService
{
    private const int SHA256_LEN = 32;

    /**
     * Generates fresh CSPRNG 256-bit AES key and 128-bit IV for a KSeF 2.0 session.
     *
     * @return array{aes_key: string, iv: string}
     */
    public function generateSymmetricSessionMaterial(): array
    {
        return [
            'aes_key' => random_bytes(32),
            'iv' => random_bytes(16),
        ];
    }

    /**
     * Generates an ephemeral RSA-2048 or ECDSA P-256 keypair cross-platform (Windows & Linux OpenSSL safe).
     *
     * @return array{private_key_pem: string, public_key_pem: string}
     */
    public function generateEphemeralKeyPair(
        int $keyType = OPENSSL_KEYTYPE_RSA,
        string $curveName = 'prime256v1',
        int $bits = 2048,
    ): array {
        $cnfPath = $this->createPrivateOpenSslConfig();

        try {
            $options = [
                'private_key_type' => $keyType,
                'private_key_bits' => max(384, $bits),
                'config'           => $cnfPath,
            ];
            if ($keyType === OPENSSL_KEYTYPE_EC) {
                $options['curve_name'] = $curveName;
            }

            $res = openssl_pkey_new($options);
            if (!$res instanceof OpenSSLAsymmetricKey) {
                throw KsefIntegrationException::cryptoFailure('OpenSSL failed to generate asymmetric keypair.');
            }
            $privPem = '';
            openssl_pkey_export($res, $privPem, null, ['config' => $cnfPath]);
            $details = openssl_pkey_get_details($res);
            $pubPem = is_array($details) ? (string) ($details['key'] ?? '') : '';

            return ['private_key_pem' => $privPem, 'public_key_pem' => $pubPem];
        } finally {
            if (is_file($cnfPath)) {
                unlink($cnfPath);
            }
        }
    }

    private function createPrivateOpenSslConfig(): string
    {
        $baseDir = dirname(__DIR__, 8) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'tmp';
        if (!is_dir($baseDir) && !mkdir($baseDir, 0700, true) && !is_dir($baseDir)) {
            throw KsefIntegrationException::cryptoFailure('Unable to prepare private OpenSSL temp directory.');
        }
        $fileName = 'ammonly_ksef_ossl_' . bin2hex(random_bytes(16)) . '.cnf';
        $cnfPath = $baseDir . DIRECTORY_SEPARATOR . $fileName;
        $fp = fopen($cnfPath, 'xb');
        if ($fp === false) {
            throw KsefIntegrationException::cryptoFailure('Unable to create exclusive OpenSSL config file.');
        }
        try {
            fwrite($fp, "[ req ]\ndefault_bits = 2048\ndistinguished_name = req_dn\n[ req_dn ]\n");
        } finally {
            fclose($fp);
        }
        chmod($cnfPath, 0600);

        return $cnfPath;
    }

    /**
     * Encrypts canonical FA(3) XML with AES-256-CBC (PKCS#7) and computes KSeF 2.0 envelope metadata.
     *
     * @return array{
     *     invoiceHash: string,
     *     invoiceSize: int,
     *     encryptedInvoiceHash: string,
     *     encryptedInvoiceSize: int,
     *     encryptedInvoiceContent: string,
     *     ciphertext_raw: string
     * }
     */
    public function encryptInvoiceXmlAes256Cbc(string $xmlPlaintext, string $aesKey32, string $iv16): array
    {
        if (strlen($aesKey32) !== 32 || strlen($iv16) !== 16) {
            throw KsefIntegrationException::cryptoFailure('AES-256-CBC requires a 32-byte key and 16-byte IV.');
        }

        $ciphertext = openssl_encrypt($xmlPlaintext, 'aes-256-cbc', $aesKey32, OPENSSL_RAW_DATA, $iv16);
        if ($ciphertext === false) {
            throw KsefIntegrationException::cryptoFailure('AES-256-CBC encryption failed.');
        }

        return [
            'invoiceHash' => base64_encode(hash('sha256', $xmlPlaintext, true)),
            'invoiceSize' => strlen($xmlPlaintext),
            'encryptedInvoiceHash' => base64_encode(hash('sha256', $ciphertext, true)),
            'encryptedInvoiceSize' => strlen($ciphertext),
            'encryptedInvoiceContent' => base64_encode($ciphertext),
            'ciphertext_raw' => $ciphertext,
        ];
    }

    /**
     * Decrypts an AES-256-CBC encrypted payload (used for KSeF Subject2 export packages).
     */
    public function decryptAes256Cbc(string $ciphertextRaw, string $aesKey32, string $iv16): string
    {
        if (strlen($aesKey32) !== 32 || strlen($iv16) !== 16) {
            throw KsefIntegrationException::cryptoFailure(
                'AES-256-CBC decryption requires 32-byte key and 16-byte IV.'
            );
        }

        $plaintext = openssl_decrypt($ciphertextRaw, 'aes-256-cbc', $aesKey32, OPENSSL_RAW_DATA, $iv16);
        if ($plaintext === false) {
            throw KsefIntegrationException::cryptoFailure('AES-256-CBC decryption or PKCS#7 padding check failed.');
        }

        return $plaintext;
    }

    /**
     * Encrypts plaintext using RFC 8017 RSAES-OAEP with SHA-256 hash and MGF1-SHA256 mask generation.
     */
    public function encryptRsaOaepSha256(string $plaintext, string $publicKeyPem): string
    {
        $pubKey = openssl_pkey_get_public($publicKeyPem);
        if (!$pubKey instanceof OpenSSLAsymmetricKey) {
            throw KsefIntegrationException::cryptoFailure('Invalid RSA public key PEM.');
        }

        $details = openssl_pkey_get_details($pubKey);
        $modulusLen = isset($details['rsa']['n']) ? strlen((string) $details['rsa']['n']) : 0;
        $maxMsgLen = $modulusLen - (2 * self::SHA256_LEN) - 2;
        if ($modulusLen < 128 || strlen($plaintext) > $maxMsgLen) {
            throw KsefIntegrationException::cryptoFailure('Plaintext exceeds RSA-OAEP-SHA256 modulus capacity.');
        }

        $lHash = hash('sha256', '', true);
        $psLen = $modulusLen - strlen($plaintext) - (2 * self::SHA256_LEN) - 2;
        $db = $lHash . str_repeat("\x00", $psLen) . "\x01" . $plaintext;
        $seed = random_bytes(self::SHA256_LEN);
        $dbMask = $this->mgf1Sha256($seed, $modulusLen - self::SHA256_LEN - 1);
        $maskedDb = $db ^ $dbMask;
        $seedMask = $this->mgf1Sha256($maskedDb, self::SHA256_LEN);
        $maskedSeed = $seed ^ $seedMask;
        $encodedMessage = "\x00" . $maskedSeed . $maskedDb;

        $encrypted = '';
        $ok = openssl_public_encrypt($encodedMessage, $encrypted, $pubKey, OPENSSL_NO_PADDING);
        if (!$ok || strlen($encrypted) !== $modulusLen) {
            throw KsefIntegrationException::cryptoFailure('Raw RSA modular exponentiation failed.');
        }

        return $encrypted;
    }

    /**
     * Decrypts an RFC 8017 RSAES-OAEP-SHA256 (MGF1-SHA256) ciphertext block.
     */
    public function decryptRsaOaepSha256(string $ciphertextRaw, string $privateKeyPem): string
    {
        $privKey = openssl_pkey_get_private($privateKeyPem);
        if (!$privKey instanceof OpenSSLAsymmetricKey) {
            throw KsefIntegrationException::cryptoFailure('Invalid RSA private key PEM.');
        }

        $details = openssl_pkey_get_details($privKey);
        $modulusLen = isset($details['rsa']['n']) ? strlen((string) $details['rsa']['n']) : 0;
        if ($modulusLen < 128 || strlen($ciphertextRaw) !== $modulusLen) {
            throw KsefIntegrationException::cryptoFailure('Ciphertext length does not match RSA modulus.');
        }

        $em = '';
        $ok = openssl_private_decrypt($ciphertextRaw, $em, $privKey, OPENSSL_NO_PADDING);
        if (!$ok || strlen($em) !== $modulusLen) {
            throw KsefIntegrationException::cryptoFailure('Raw RSA private decryption failed.');
        }

        $firstByte = ord($em[0]);
        $maskedSeed = substr($em, 1, self::SHA256_LEN);
        $maskedDb = substr($em, 1 + self::SHA256_LEN);
        $seedMask = $this->mgf1Sha256($maskedDb, self::SHA256_LEN);
        $seed = $maskedSeed ^ $seedMask;
        $dbMask = $this->mgf1Sha256($seed, $modulusLen - self::SHA256_LEN - 1);
        $db = $maskedDb ^ $dbMask;

        $lHashExpected = hash('sha256', '', true);
        $lHashActual = substr($db, 0, self::SHA256_LEN);
        $bad = $firstByte | (hash_equals($lHashExpected, $lHashActual) ? 0 : 1);
        [$psBad, $sepPos] = $this->scanOaepPaddingBytes($db);

        if (($bad | $psBad) !== 0 || $sepPos < self::SHA256_LEN) {
            throw KsefIntegrationException::cryptoFailure('RSA-OAEP-SHA256 padding verification failed.');
        }

        return substr($db, $sepPos + 1);
    }

    /** @return array{0: int, 1: int} */
    private function scanOaepPaddingBytes(string $db): array
    {
        $bad = 0;
        $foundOne = 0;
        $sepPos = -1;
        $dbLen = strlen($db);
        for ($i = self::SHA256_LEN; $i < $dbLen; $i++) {
            $byte = ord($db[$i]);
            if ($foundOne === 0 && $byte === 0x01) {
                $foundOne = 1;
                $sepPos = $i;
            } elseif ($foundOne === 0) {
                $bad |= $byte;
            }
        }

        return [$bad | ($foundOne === 1 ? 0 : 1), $sepPos];
    }

    /**
     * Signs a KSeF 2.0 QR Code II verification string (without scheme or trailing slash) using Type 2 Offline key.
     *
     * Emits IEEE P1363 64-byte raw (R || S) signature for ECDSA P-256 keys, Base64URL-encoded without '='.
     */
    public function signQrVerificationPayload(string $payloadToSign, string $privateKeyPem): string
    {
        $privKey = openssl_pkey_get_private($privateKeyPem);
        if (!$privKey instanceof OpenSSLAsymmetricKey) {
            throw KsefIntegrationException::cryptoFailure('Invalid Type 2 Offline private key PEM.');
        }

        $details = openssl_pkey_get_details($privKey);
        $keyType = $details['type'] ?? -1;
        $signature = '';
        $signed = openssl_sign($payloadToSign, $signature, $privKey, OPENSSL_ALGO_SHA256);
        if (!$signed) {
            throw KsefIntegrationException::cryptoFailure('Failed to sign KSeF Offline QR payload.');
        }

        $rawSignature = $keyType === OPENSSL_KEYTYPE_EC
            ? $this->convertDerEcdsaToP1363($signature, 32)
            : $signature;

        return $this->base64UrlEncode($rawSignature);
    }

    /**
     * Verifies a KSeF 2.0 QR Code II Base64URL signature against an ECDSA P-256 or RSA public key.
     */
    public function verifyQrVerificationSignature(
        string $payloadToVerify,
        string $signatureBase64Url,
        string $publicKeyPem,
    ): bool {
        $pubKey = openssl_pkey_get_public($publicKeyPem);
        if (!$pubKey instanceof OpenSSLAsymmetricKey) {
            return false;
        }
        $rawSig = $this->base64UrlDecode($signatureBase64Url);
        $details = openssl_pkey_get_details($pubKey);
        $verifySig = ($details['type'] ?? -1) === OPENSSL_KEYTYPE_EC
            ? $this->convertP1363ToDerEcdsa($rawSig)
            : $rawSig;

        return openssl_verify($payloadToVerify, $verifySig, $pubKey, OPENSSL_ALGO_SHA256) === 1;
    }

    public function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public function base64UrlDecode(string $encoded): string
    {
        $padded = strtr($encoded, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem > 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }
        $decoded = base64_decode($padded, true);

        return $decoded !== false ? $decoded : '';
    }

    private function mgf1Sha256(string $seed, int $maskLength): string
    {
        $output = '';
        $counter = 0;
        while (strlen($output) < $maskLength) {
            $output .= hash('sha256', $seed . pack('N', $counter), true);
            $counter++;
        }

        return substr($output, 0, $maskLength);
    }

    private function convertDerEcdsaToP1363(string $der, int $partLen): string
    {
        $offset = 2;
        if (ord($der[1]) > 0x80) {
            $offset += ord($der[1]) - 0x80;
        }
        if (ord($der[$offset]) !== 0x02) {
            throw KsefIntegrationException::cryptoFailure('Invalid ASN.1 DER ECDSA R integer tag.');
        }
        $rLen = ord($der[$offset + 1]);
        $rBytes = ltrim(substr($der, $offset + 2, $rLen), "\x00");
        $sOffset = $offset + 2 + $rLen;
        if (ord($der[$sOffset]) !== 0x02) {
            throw KsefIntegrationException::cryptoFailure('Invalid ASN.1 DER ECDSA S integer tag.');
        }
        $sLen = ord($der[$sOffset + 1]);
        $sBytes = ltrim(substr($der, $sOffset + 2, $sLen), "\x00");

        return str_pad($rBytes, $partLen, "\x00", STR_PAD_LEFT)
            . str_pad($sBytes, $partLen, "\x00", STR_PAD_LEFT);
    }

    private function convertP1363ToDerEcdsa(string $p1363): string
    {
        if (strlen($p1363) !== 64) {
            return '';
        }
        $r = $this->encodeAsn1Integer(substr($p1363, 0, 32));
        $s = $this->encodeAsn1Integer(substr($p1363, 32, 32));
        $seqBody = $r . $s;

        return "\x30" . chr(strlen($seqBody)) . $seqBody;
    }

    private function encodeAsn1Integer(string $rawUnsigned): string
    {
        $trimmed = ltrim($rawUnsigned, "\x00");
        if ($trimmed === '') {
            $trimmed = "\x00";
        }
        if ((ord($trimmed[0]) & 0x80) !== 0) {
            $trimmed = "\x00" . $trimmed;
        }

        return "\x02" . chr(strlen($trimmed)) . $trimmed;
    }
}
