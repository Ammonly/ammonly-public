<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable operational storefront parameters hydrated from `#8` (`s_core_settings_records`),
 * enforcing statutory floors (`returnWindowDays >= 14`, `passwordMinLength >= 12`).
 */
final readonly class StorefrontOperationalPolicy
{
    public const int STATUTORY_RETURN_WINDOW_FLOOR_DAYS = 14;
    public const int MIN_PASSWORD_LENGTH_FLOOR = 12;

    public function __construct(
        public bool $loyaltyEnabled = true,
        public float $loyaltyMinOrderGross = 10.0,
        public float $loyaltyPointsDivisor = 10.0,
        public float $loyaltyCashbackRate = 0.01,
        public int $ewalletEscrowDays = 14,
        public float $returnEwalletBonusRate = 0.10,
        public int $orderGraceWindowMinutes = 20,
        public int $calendarCheckoutHoldMinutes = 15,
        public int $defaultAppointmentDurationMinutes = 60,
        public int $returnWindowDays = self::STATUTORY_RETURN_WINDOW_FLOOR_DAYS,
        public int $b2bRfqValidityDays = 14,
        public int $sharedCartTtlHours = 168,
        public int $catalogPerPage = 12,
        public int $ordersPerPage = 15,
        public int $passwordMinLength = self::MIN_PASSWORD_LENGTH_FLOOR,
        public int $searchBoostFeatured = 150,
        public int $searchBoostProduct = 100,
        public int $searchBoostService = 100,
        public int $searchBoostCategory = 120,
        public int $searchBoostArticle = 90,
        public int $abandonedCartMinHours = 2,
        public int $abandonedCartMaxHours = 48,
        public int $abandonedCartBatchLimit = 50,
        public bool $abandonedCartCouponEnabled = false,
        public float $abandonedCartCouponPercent = 5.0,
        public int $abandonedCartCouponTtlHours = 48,
        public int $reviewInviteMinDays = 5,
        public int $reviewInviteMaxDays = 30,
        public int $reviewInviteBatchLimit = 50,
    ) {
    }

    /**
     * @param array<string, string> $settings
     */
    public static function fromSettings(array $settings): self
    {
        $cfg = self::loadConfigSettings();
        $rawReturnDays = self::parseRawInt(
            $settings,
            'shop.return_window_days',
            (int) ($cfg['return_window_days'] ?? 14)
        );
        $rawPwdMin = self::parseRawInt(
            $settings,
            'shop.password_min_length',
            (int) ($cfg['password_min_length'] ?? 12)
        );
        $minCartHrs = self::parseBoundedInt(
            $settings,
            'shop.abandoned_cart_min_hours',
            (int) ($cfg['abandoned_cart_min_hours'] ?? 2),
            1,
            720
        );
        $maxCartHrs = max($minCartHrs, self::parseBoundedInt(
            $settings,
            'shop.abandoned_cart_max_hours',
            (int) ($cfg['abandoned_cart_max_hours'] ?? 48),
            1,
            2160
        ));
        $minRevDays = self::parseBoundedInt(
            $settings,
            'shop.review_invite_min_days',
            (int) ($cfg['review_invite_min_days'] ?? 5),
            1,
            365
        );
        $maxRevDays = max($minRevDays, self::parseBoundedInt(
            $settings,
            'shop.review_invite_max_days',
            (int) ($cfg['review_invite_max_days'] ?? 30),
            1,
            730
        ));

        return new self(
            loyaltyEnabled: self::parseBool(
                $settings, 'shop.loyalty_enabled', (bool) ($cfg['loyalty_enabled'] ?? true)
            ),
            loyaltyMinOrderGross: self::parseFloat(
                $settings, 'shop.loyalty_min_order_gross', (float) ($cfg['loyalty_min_order_gross'] ?? 10.0),
                0.0, 100000.0
            ),
            loyaltyPointsDivisor: self::parseFloat(
                $settings, 'shop.loyalty_points_divisor', (float) ($cfg['loyalty_points_divisor'] ?? 10.0),
                0.01, 100000.0
            ),
            loyaltyCashbackRate: self::parseFloat(
                $settings, 'shop.loyalty_cashback_rate', (float) ($cfg['loyalty_cashback_rate'] ?? 0.01),
                0.0, 0.50
            ),
            ewalletEscrowDays: self::parseBoundedInt(
                $settings, 'shop.ewallet_escrow_days', (int) ($cfg['ewallet_escrow_days'] ?? 14), 0, 365
            ),
            returnEwalletBonusRate: self::parseFloat(
                $settings, 'shop.return_ewallet_bonus_rate', (float) ($cfg['return_ewallet_bonus_rate'] ?? 0.10),
                0.0, 0.50
            ),
            orderGraceWindowMinutes: self::parseBoundedInt(
                $settings, 'shop.order_grace_window_minutes', (int) ($cfg['order_grace_window_minutes'] ?? 20), 1, 1440
            ),
            calendarCheckoutHoldMinutes: self::parseBoundedInt(
                $settings, 'shop.calendar_checkout_hold_minutes',
                (int) ($cfg['calendar_checkout_hold_minutes'] ?? 15), 1, 1440
            ),
            defaultAppointmentDurationMinutes: self::parseBoundedInt(
                $settings, 'shop.default_appointment_duration_minutes',
                (int) ($cfg['default_appointment_duration_minutes'] ?? 60), 5, 1440
            ),
            returnWindowDays: max(self::STATUTORY_RETURN_WINDOW_FLOOR_DAYS, min(365, $rawReturnDays)),
            b2bRfqValidityDays: self::parseBoundedInt(
                $settings, 'shop.b2b_rfq_validity_days', (int) ($cfg['b2b_rfq_validity_days'] ?? 14), 1, 365
            ),
            sharedCartTtlHours: self::parseBoundedInt(
                $settings, 'shop.shared_cart_ttl_hours', (int) ($cfg['shared_cart_ttl_hours'] ?? 168), 1, 8760
            ),
            catalogPerPage: self::parseBoundedInt(
                $settings, 'shop.catalog_per_page', (int) ($cfg['catalog_per_page'] ?? 12), 1, 100
            ),
            ordersPerPage: self::parseBoundedInt(
                $settings, 'shop.orders_per_page', (int) ($cfg['orders_per_page'] ?? 15), 1, 100
            ),
            passwordMinLength: max(self::MIN_PASSWORD_LENGTH_FLOOR, min(128, $rawPwdMin)),
            searchBoostFeatured: self::parseBoundedInt(
                $settings, 'shop.search_boost_featured', (int) ($cfg['search_boost_featured'] ?? 150), 1, 1000
            ),
            searchBoostProduct: self::parseBoundedInt(
                $settings, 'shop.search_boost_product', (int) ($cfg['search_boost_product'] ?? 100), 1, 1000
            ),
            searchBoostService: self::parseBoundedInt(
                $settings, 'shop.search_boost_service', (int) ($cfg['search_boost_service'] ?? 100), 1, 1000
            ),
            searchBoostCategory: self::parseBoundedInt(
                $settings, 'shop.search_boost_category', (int) ($cfg['search_boost_category'] ?? 120), 1, 1000
            ),
            searchBoostArticle: self::parseBoundedInt(
                $settings, 'shop.search_boost_article', (int) ($cfg['search_boost_article'] ?? 90), 1, 1000
            ),
            abandonedCartMinHours: $minCartHrs,
            abandonedCartMaxHours: $maxCartHrs,
            abandonedCartBatchLimit: self::parseBoundedInt(
                $settings, 'shop.abandoned_cart_batch_limit', (int) ($cfg['abandoned_cart_batch_limit'] ?? 50), 1, 500
            ),
            abandonedCartCouponEnabled: self::parseBool(
                $settings, 'shop.abandoned_cart_coupon_enabled',
                (bool) ($cfg['abandoned_cart_coupon_enabled'] ?? false)
            ),
            abandonedCartCouponPercent: self::parseFloat(
                $settings, 'shop.abandoned_cart_coupon_percent',
                (float) ($cfg['abandoned_cart_coupon_percent'] ?? 5.0), 0.1, 90.0
            ),
            abandonedCartCouponTtlHours: self::parseBoundedInt(
                $settings, 'shop.abandoned_cart_coupon_ttl_hours',
                (int) ($cfg['abandoned_cart_coupon_ttl_hours'] ?? 48), 1, 720
            ),
            reviewInviteMinDays: $minRevDays,
            reviewInviteMaxDays: $maxRevDays,
            reviewInviteBatchLimit: self::parseBoundedInt(
                $settings, 'shop.review_invite_batch_limit', (int) ($cfg['review_invite_batch_limit'] ?? 50), 1, 500
            ),
        );
    }

    public function searchBoostFor(string $entityType): int
    {
        return match (strtolower(trim($entityType))) {
            'featured' => $this->searchBoostFeatured,
            'service'  => $this->searchBoostService,
            'category' => $this->searchBoostCategory,
            'article'  => $this->searchBoostArticle,
            default    => $this->searchBoostProduct,
        };
    }

    /** @return array<string, bool|float|int> */
    public function toArray(): array
    {
        return [
            'loyalty_enabled'                => $this->loyaltyEnabled,
            'loyalty_min_order_gross'        => $this->loyaltyMinOrderGross,
            'loyalty_points_divisor'         => $this->loyaltyPointsDivisor,
            'loyalty_cashback_rate'          => $this->loyaltyCashbackRate,
            'ewallet_escrow_days'            => $this->ewalletEscrowDays,
            'return_ewallet_bonus_rate'      => $this->returnEwalletBonusRate,
            'order_grace_window_minutes'           => $this->orderGraceWindowMinutes,
            'calendar_checkout_hold_minutes'       => $this->calendarCheckoutHoldMinutes,
            'default_appointment_duration_minutes' => $this->defaultAppointmentDurationMinutes,
            'return_window_days'             => $this->returnWindowDays,
            'b2b_rfq_validity_days'          => $this->b2bRfqValidityDays,
            'shared_cart_ttl_hours'          => $this->sharedCartTtlHours,
            'catalog_per_page'               => $this->catalogPerPage,
            'orders_per_page'                => $this->ordersPerPage,
            'password_min_length'            => $this->passwordMinLength,
            'abandoned_cart_min_hours'       => $this->abandonedCartMinHours,
            'abandoned_cart_max_hours'       => $this->abandonedCartMaxHours,
            'abandoned_cart_batch_limit'     => $this->abandonedCartBatchLimit,
            'abandoned_cart_coupon_enabled'  => $this->abandonedCartCouponEnabled,
            'abandoned_cart_coupon_percent'  => $this->abandonedCartCouponPercent,
            'abandoned_cart_coupon_ttl_hours'=> $this->abandonedCartCouponTtlHours,
            'review_invite_min_days'         => $this->reviewInviteMinDays,
            'review_invite_max_days'         => $this->reviewInviteMaxDays,
            'review_invite_batch_limit'      => $this->reviewInviteBatchLimit,
        ];
    }

    /** @return array<string, mixed> */
    private static function loadConfigSettings(): array
    {
        $file = dirname(__DIR__, 5) . '/config/shop/defaults.php';
        $loaded = is_file($file) ? require $file : [];
        $cfg = is_array($loaded) ? ($loaded['settings'] ?? []) : [];

        return is_array($cfg) ? $cfg : [];
    }

    /** @param array<string, string> $settings */
    private static function parseBool(array $settings, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $settings) || trim($settings[$key]) === '') {
            return $default;
        }

        return in_array(strtolower(trim($settings[$key])), ['1', 'true', 'yes', 'on'], true);
    }

    /** @param array<string, string> $settings */
    private static function parseRawInt(array $settings, string $key, int $default): int
    {
        $raw = isset($settings[$key]) ? trim($settings[$key]) : '';

        return ($raw !== '' && is_numeric($raw)) ? (int) $raw : $default;
    }

    /** @param array<string, string> $settings */
    private static function parseBoundedInt(
        array $settings,
        string $key,
        int $default,
        int $min,
        int $max
    ): int {
        $raw = isset($settings[$key]) ? trim($settings[$key]) : '';
        if ($raw === '' || !is_numeric($raw)) {
            return $default;
        }
        $val = (int) $raw;

        return ($val >= $min && $val <= $max) ? $val : $default;
    }

    /** @param array<string, string> $settings */
    private static function parseFloat(
        array $settings,
        string $key,
        float $default,
        float $min,
        float $max
    ): float {
        $raw = isset($settings[$key]) ? trim($settings[$key]) : '';
        if ($raw === '' || !is_numeric($raw)) {
            return $default;
        }
        $val = round((float) $raw, 4);

        return ($val >= $min && $val <= $max) ? $val : $default;
    }
}
