<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Inquiries\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Attribute;
use Yiisoft\Hydrator\ArrayData;
use Yiisoft\Hydrator\Attribute\Data\DataAttributeInterface;
use Yiisoft\Hydrator\Attribute\Data\DataAttributeResolverInterface;
use Yiisoft\Hydrator\DataInterface;

/**
 * Pre-hydration normalizer mapping PDP product inquiry and live-chat fields into `CmsProductInquiryPayloadDto`.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class NormalizeCmsProductInquiryPayload implements DataAttributeInterface, DataAttributeResolverInterface
{
    public function getResolver(): DataAttributeResolverInterface
    {
        return $this;
    }

    public function prepareData(DataAttributeInterface $attribute, DataInterface $data): DataInterface
    {
        $first = trim(self::readString($data, ['firstName', 'first_name']));
        $last = trim(self::readString($data, ['lastName', 'last_name']));
        $fullName = trim(self::readString($data, ['name']));
        if ($first === '' && $last === '' && $fullName !== '') {
            [$first, $last] = self::splitFullName($fullName);
        }

        $privacy = self::readOptionalBool($data, ['privacyAccepted', 'privacy_accepted']);
        $trap = trim(self::readString($data, ['websiteUrl', 'website_url', 'honeypot']));

        return new ArrayData([
            'firstName'       => $first,
            'lastName'        => $last,
            'email'           => strtolower(trim(self::readString($data, ['email']))),
            'message'         => trim(self::readString($data, ['message'])),
            'privacyAccepted' => $privacy,
            'honeypot'        => $trap,
            'extras'          => [
                'phone'     => trim(self::readString($data, ['phone'])),
                'subject'   => trim(self::readString($data, ['subject'])),
                'variantId' => self::readPositiveInt($data, ['variantId', 'variant_id']),
                'source'    => trim(self::readString($data, ['source'])),
            ],
        ]);
    }

    /** @param list<string> $keys */
    private static function readString(DataInterface $data, array $keys): string
    {
        foreach ($keys as $key) {
            $res = $data->getValue($key);
            if ($res->isResolved()) {
                $val = $res->getValue();
                if (is_scalar($val) && (string) $val !== '') {
                    return (string) $val;
                }
            }
        }

        return '';
    }

    /** @param list<string> $keys */
    private static function readOptionalBool(DataInterface $data, array $keys): ?bool
    {
        foreach ($keys as $key) {
            $res = $data->getValue($key);
            if ($res->isResolved() && $res->getValue() !== null) {
                $val = $res->getValue();

                return is_bool($val)
                    ? $val
                    : (is_scalar($val) && in_array(strtolower(trim((string) $val)), ['1', 'true', 'yes', 'on'], true));
            }
        }

        return null;
    }

    /** @param list<string> $keys */
    private static function readPositiveInt(DataInterface $data, array $keys): ?int
    {
        foreach ($keys as $key) {
            $res = $data->getValue($key);
            if ($res->isResolved()) {
                $val = $res->getValue();
                if (is_numeric($val) && (int) $val > 0) {
                    return (int) $val;
                }
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string} */
    private static function splitFullName(string $name): array
    {
        $clean = preg_replace('/\s+/', ' ', trim($name)) ?? '';
        $parts = explode(' ', $clean, 2);

        return [$parts[0], trim($parts[1] ?? '')];
    }
}
