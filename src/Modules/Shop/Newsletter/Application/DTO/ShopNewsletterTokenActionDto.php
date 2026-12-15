<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Newsletter\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Newsletter\Domain\Service\CampaignPublicNameListParser;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for token-authenticated Double Opt-In confirmation or granular campaign unsubscribe.
 *
 * @package App\Modules\Shop\Newsletter\Application\DTO
 */
final class ShopNewsletterTokenActionDto
{
    #[Required(message: 'Verification token is required.')]
    #[Length(min: 16, max: 512, lessThanMinMessage: 'Invalid verification token.')]
    public string $token = '';

    /** @var list<string> */
    public array $campaigns = [];

    /** @var list<string> */
    public array $categories = [];

    public bool $unsubscribeAll = false;

    /**
     * @param array<int, mixed>|null $categories
     * @param array<int, mixed>|null $campaigns
     */
    public function __construct(
        string $token = '',
        ?array $categories = null,
        mixed $unsubscribeAll = false,
        ?array $campaigns = null,
    ) {
        $this->token = trim($token);
        $parsed = CampaignPublicNameListParser::parse(array_merge($campaigns ?? [], $categories ?? []));
        $this->campaigns = $parsed;
        $this->categories = $parsed;
        $this->unsubscribeAll = self::parseBool($unsubscribeAll);
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'token' => $this->token = is_scalar($value) ? trim((string) $value) : '',
            'campaigns', 'campaign_names', 'categories' => $this->setCampaignList($value),
            'unsubscribe_all', 'unsubscribeAll' => $this->unsubscribeAll = self::parseBool($value),
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    public function sanitizedCampaigns(): array
    {
        $parsed = CampaignPublicNameListParser::parse(array_merge($this->campaigns, $this->categories));
        $this->campaigns = $parsed;
        $this->categories = $parsed;

        return $parsed;
    }

    private function setCampaignList(mixed $raw): void
    {
        $parsed = is_array($raw) ? CampaignPublicNameListParser::parse($raw) : [];
        $this->campaigns = $parsed;
        $this->categories = $parsed;
    }

    private static function parseBool(mixed $value): bool
    {
        if (is_bool($value) || is_int($value)) {
            return $value === true || $value === 1;
        }

        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}
