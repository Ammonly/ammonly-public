<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for `POST /shop/s/{envelope}/submit` (`quote_sign`, `submit_form`,
 * `newsletter_confirm`, `newsletter_manage`, and `inquiry_reply`).
 *
 * @package App\Modules\Cms\Start\Settings\Application\DTO
 */
final readonly class CmsSharedGrantSubmitDto
{
    public const array ALLOWED_ACTIONS = [
        'quote_sign',
        'submit_form',
        'newsletter_confirm',
        'newsletter_manage',
        'inquiry_reply',
    ];
    public const array ALLOWED_DECISIONS = ['accepted', 'rejected'];

    /**
     * @param array<string, mixed> $answers
     * @param list<string>         $campaigns
     */
    public function __construct(
        #[In(values: self::ALLOWED_ACTIONS, message: 'Unsupported shared grant action.')]
        public string $action = 'submit_form',
        #[In(values: self::ALLOWED_DECISIONS, message: 'Invalid quote decision.')]
        public string $decision = 'accepted',
        #[Length(max: 160, skipOnEmpty: true)]
        public string $signerName = '',
        #[Count(max: 100, greaterThanMaxMessage: 'Too many form fields submitted.')]
        public array $answers = [],
        #[Length(max: 256, skipOnEmpty: true)]
        public string $website = '',
        #[Length(max: 4000, skipOnEmpty: true)]
        public string $message = '',
        public bool $unsubscribeAll = false,
        #[Count(max: 50, greaterThanMaxMessage: 'Too many newsletter campaigns selected.')]
        public array $campaigns = [],
    ) {
    }
}
