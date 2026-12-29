<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * DTO for verifying WebAuthn passkey registration response.
 */
final class WebAuthnRegisterVerifyDto
{
    private const string DEFAULT_DEVICE_NAME = 'Security Key';

    #[Required(message: 'clientDataJSON is required.')]
    #[Length(min: 16, max: 8192)]
    public string $clientDataJson = '';

    #[Required(message: 'attestationObject is required.')]
    #[Length(min: 16, max: 16384)]
    public string $attestationObject = '';

    #[Length(max: 128)]
    public string $deviceName = self::DEFAULT_DEVICE_NAME;

    /** @var list<string> */
    public array $transports = [];

    #[Length(max: 256)]
    public string $password = '';

    #[Length(max: 32)]
    public string $mfaCode = '';

    /**
     * @param array<int|string, mixed> $transports
     */
    public function __construct(
        string $clientDataJson = '',
        string $attestationObject = '',
        string $deviceName = self::DEFAULT_DEVICE_NAME,
        array $transports = [],
        string $password = '',
        string $mfaCode = ''
    ) {
        $this->clientDataJson = trim($clientDataJson);
        $this->attestationObject = trim($attestationObject);
        $this->deviceName = trim($deviceName) !== '' ? trim($deviceName) : self::DEFAULT_DEVICE_NAME;
        $this->transports = array_values(array_filter(
            array_map(static fn(mixed $t): string => is_scalar($t) ? trim((string) $t) : '', $transports),
            static fn(string $t): bool => $t !== ''
        ));
        $this->password = $password;
        $this->mfaCode = trim($mfaCode);
    }
}
