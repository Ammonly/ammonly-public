<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Attribute;
use Yiisoft\Hydrator\ArrayData;
use Yiisoft\Hydrator\Attribute\Data\DataAttributeInterface;
use Yiisoft\Hydrator\Attribute\Data\DataAttributeResolverInterface;
use Yiisoft\Hydrator\DataInterface;

/**
 * Pre-hydration normalizer mapping `new_password` / `password` and `confirm_password` into
 * `CmsPasswordResetConfirmDto` constructor properties.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class NormalizeCmsPasswordResetConfirmData implements
    DataAttributeInterface,
    DataAttributeResolverInterface
{
    public function getResolver(): DataAttributeResolverInterface
    {
        return $this;
    }

    public function prepareData(DataAttributeInterface $attribute, DataInterface $data): DataInterface
    {
        $token = trim(self::readString($data, ['token']));
        $newPassword = self::readString($data, ['newPassword', 'new_password', 'password']);
        $confirmPassword = self::readOptionalString($data, ['confirmPassword', 'confirm_password']);

        return new ArrayData([
            'token'           => $token,
            'newPassword'     => $newPassword,
            'confirmPassword' => $confirmPassword,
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
    private static function readOptionalString(DataInterface $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            $res = $data->getValue($key);
            if ($res->isResolved()) {
                $val = $res->getValue();
                if (is_string($val)) {
                    return $val;
                }
            }
        }

        return null;
    }
}
