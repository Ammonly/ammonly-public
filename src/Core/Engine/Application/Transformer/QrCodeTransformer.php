<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Format\Application\Service\QrCodeGeneratorService;

/**
 * QR Code UiType Transformer (UiType 1020 / qrcode).
 *
 * - Read: Returns pure vector SVG Data URI generated on the fly for bounded payloads.
 * - Write: Trims and enforces maximum payload length (<= 2048 chars) to prevent SVG CPU/memory DoS.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final readonly class QrCodeTransformer implements UiTypeTransformerInterface
{
    public const int MAX_PAYLOAD_LENGTH = 2048;

    private const array SUPPORTED = ['qrcode', 'qr_code', '1020'];

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED, true);
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        $payload = trim((string) $rawValue);
        if ($payload === '' || mb_strlen($payload, 'UTF-8') > self::MAX_PAYLOAD_LENGTH) {
            return '';
        }

        return QrCodeGeneratorService::generateDataUri($payload);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        $trimmed = trim((string) $inputValue);
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > self::MAX_PAYLOAD_LENGTH) {
            return null;
        }

        return $trimmed;
    }
}
