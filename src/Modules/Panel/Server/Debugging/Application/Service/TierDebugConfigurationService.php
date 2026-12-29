<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\Debugging\Domain\Model\TierDebugConfig;
use App\Modules\Panel\Server\Debugging\Domain\Model\TierDebugLevel;
use App\Modules\Panel\Server\Debugging\Domain\Service\Contract\TierDebugConfigurationServiceInterface;

/**
 * Enterprise Service managing dynamic tier debugging levels, safety timers, and persistence.
 *
 * Persists debug configurations into system settings repository with in-memory caching
 * and automatic safety expiration to prevent permanent debug leakage in production environments.
 *
 * @package App\Modules\Panel\Server\Debugging\Application\Service
 */
final class TierDebugConfigurationService implements TierDebugConfigurationServiceInterface
{
    private const string KEY_PREFIX = 'tier.';
    private const string KEY_LEVEL = '.debug_level';
    private const string KEY_ENABLED = '.debug_enabled';
    private const string KEY_EXPIRES = '.debug_expires_at';

    /** @var array<string, string> In-memory fallback if repository is omitted */
    private array $inMemoryStore = [];

    /**
     * TierDebugConfigurationService constructor.
     *
     * @param SettingsRepositoryInterface|null $settingsRepo Optional system settings repository.
     */
    public function __construct(
        private readonly ?SettingsRepositoryInterface $settingsRepo = null
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getConfig(AppTier $tier, ?int $now = null): TierDebugConfig
    {
        $levelStr = $this->readSetting($tier->value . self::KEY_LEVEL, TierDebugLevel::OFF->value);
        $enabledStr = $this->readSetting($tier->value . self::KEY_ENABLED, '0');
        $expiresStr = $this->readSetting($tier->value . self::KEY_EXPIRES, '0');

        $level = TierDebugLevel::fromString($levelStr);
        $enabled = ($enabledStr === '1' || strtolower($enabledStr) === 'true');
        $expiresAt = is_numeric($expiresStr) && (int) $expiresStr > 0 ? (int) $expiresStr : null;

        $config = new TierDebugConfig($tier, $level, $enabled, $expiresAt);

        // Auto-disable if expired
        if ($enabled && $config->isExpired($now)) {
            $this->writeSetting($tier->value . self::KEY_ENABLED, '0');
            $this->writeSetting($tier->value . self::KEY_EXPIRES, '0');
            return new TierDebugConfig($tier, $level, false, null);
        }

        return $config;
    }

    /**
     * {@inheritdoc}
     */
    public function getAllConfigs(?int $now = null): array
    {
        $configs = [];
        foreach (AppTier::cases() as $tier) {
            $configs[$tier->value] = $this->getConfig($tier, $now);
        }

        return $configs;
    }

    /**
     * {@inheritdoc}
     */
    public function setDebugLevel(
        AppTier $tier,
        TierDebugLevel $level,
        bool $enabled = true,
        ?int $durationSeconds = null
    ): TierDebugConfig {
        $effectiveEnabled = $level !== TierDebugLevel::OFF && $enabled;
        $now = time();
        $expiresAt = null;

        if ($effectiveEnabled && $durationSeconds !== null && $durationSeconds > 0) {
            $expiresAt = $now + $durationSeconds;
        }

        $this->writeSetting($tier->value . self::KEY_LEVEL, $level->value);
        $this->writeSetting($tier->value . self::KEY_ENABLED, $effectiveEnabled ? '1' : '0');
        $this->writeSetting($tier->value . self::KEY_EXPIRES, $expiresAt !== null ? (string) $expiresAt : '0');

        return new TierDebugConfig($tier, $level, $effectiveEnabled, $expiresAt);
    }

    /**
     * {@inheritdoc}
     */
    public function disableDebug(AppTier $tier): TierDebugConfig
    {
        return $this->setDebugLevel($tier, TierDebugLevel::OFF, false, null);
    }

    /**
     * {@inheritdoc}
     */
    public function isTierDebugActive(AppTier $tier, ?int $now = null): bool
    {
        return $this->getConfig($tier, $now)->isClientDebugAllowed($now);
    }

    /**
     * {@inheritdoc}
     */
    public function getEffectiveLevel(AppTier $tier, ?int $now = null): TierDebugLevel
    {
        return $this->getConfig($tier, $now)->effectiveLevel($now);
    }

    /**
     * Reads setting key value through repository or local in-memory fallback.
     */
    private function readSetting(string $suffix, string $default): string
    {
        $fullKey = self::KEY_PREFIX . $suffix;
        if ($this->settingsRepo !== null) {
            return $this->settingsRepo->get($fullKey, $default);
        }

        return $this->inMemoryStore[$fullKey] ?? $default;
    }

    /**
     * Writes setting key value through repository or local in-memory fallback.
     */
    private function writeSetting(string $suffix, string $value): void
    {
        $fullKey = self::KEY_PREFIX . $suffix;
        if ($this->settingsRepo !== null) {
            $this->settingsRepo->set($fullKey, $value);
            return;
        }

        $this->inMemoryStore[$fullKey] = $value;
    }
}
