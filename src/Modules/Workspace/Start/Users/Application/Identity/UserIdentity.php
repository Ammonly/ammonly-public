<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\Identity;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Auth\IdentityInterface;

/**
 * User Identity Value Object implementing Yii3 IdentityInterface.
 *
 * @package App\Modules\Workspace\Start\Users\Application\Identity
 */
readonly class UserIdentity implements IdentityInterface
{
    /**
     * UserIdentity constructor.
     *
     * @param int|string $id User identifier.
     * @param string $locale User preferred locale code.
     */
    public function __construct(
        private int|string $id,
        private string $locale = 'en'
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getId(): string
    {
        return (string) $this->id;
    }

    /**
     * Gets user preferred locale.
     *
     * @return string Locale code.
     */
    public function getLocale(): string
    {
        return $this->locale;
    }
}
