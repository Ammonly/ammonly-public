<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Newsletter\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Newsletter\Domain\Service\CampaignPublicNameListParser;

/**
 * Validated DTO for authenticated Customer newsletter preference updates (`POST /shop/account/privacy/newsletter`).
 *
 * @package App\Modules\Shop\Newsletter\Application\DTO
 */
final class ShopNewsletterCustomerPreferencesDto
{
    private const array ALLOWED_RETURN_PATHS = [
        '/shop/account',
        '/shop/account#newsletter',
        '/shop/account/profile',
        '/shop/account/profile#newsletter',
        '/shop/account/privacy',
    ];

    /** @var list<string> */
    public array $campaigns = [];

    /** @var list<string> */
    public array $categories = [];

    public bool $unsubscribeAll = false;

    public bool $quickSubscribeDefault = false;

    public string $returnTo = '';

    /**
     * @param array<int, mixed>|null $categories
     * @param array<int, mixed>|null $campaigns
     */
    public function __construct(
        ?array $categories = null,
        mixed $unsubscribeAll = false,
        mixed $quickSubscribeDefault = false,
        string $returnTo = '',
        ?array $campaigns = null,
    ) {
        $parsed = CampaignPublicNameListParser::parse(array_merge($campaigns ?? [], $categories ?? []));
        $this->campaigns = $parsed;
        $this->categories = $parsed;
        $this->unsubscribeAll = self::parseBool($unsubscribeAll);
        $this->quickSubscribeDefault = self::parseBool($quickSubscribeDefault);
        $this->returnTo = trim($returnTo);
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'campaigns', 'campaign_names', 'categories' => $this->setCampaignList($value),
            'unsubscribe_all', 'unsubscribeAll' => $this->unsubscribeAll = self::parseBool($value),
            'quick_subscribe_default', 'quickSubscribeDefault' =>
                $this->quickSubscribeDefault = self::parseBool($value),
            'return_to', 'returnTo' => $this->returnTo = is_scalar($value) ? trim((string) $value) : '',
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

    public function safeReturnPath(string $fallback = '/shop/account/privacy'): string
    {
        $candidate = trim($this->returnTo);

        return in_array($candidate, self::ALLOWED_RETURN_PATHS, true) ? $candidate : $fallback;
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
