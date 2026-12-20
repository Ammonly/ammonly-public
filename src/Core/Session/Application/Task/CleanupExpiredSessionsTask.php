<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Session\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\ApiClientInterface;
use App\Core\Cron\Application\Contract\CronExecutionGatewayInterface;
use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\DataExchange\Application\Service\ExportStorageManager;
use App\Core\DataExchange\Domain\Exception\DataExchangeException;
use App\Core\Session\Infrastructure\Handler\SessionLifecycleArchiver;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use PDOException;

/**
 * Cleanup Expired User Sessions Background Task Service.
 *
 * Implements CronTaskInterface to purge expired user session records via REST API or direct SQL.
 *
 * @package App\Core\Session\Application\Task
 */
readonly class CleanupExpiredSessionsTask implements CronTaskInterface
{
    private const int DEFAULT_IDLE_LIFETIME_SECONDS = 900;
    private const int DEFAULT_ABSOLUTE_LIFETIME_SECONDS = 43200;

    private readonly string $tablePrefix;
    private readonly bool $hasExplicitPrefix;

    /**
     * CleanupExpiredSessionsTask constructor.
     *
     * @param CronExecutionGatewayInterface|ApiClientInterface|PDO|null $source                  Cron gateway or PDO.
     * @param string|null                                               $tablePrefix             Database table prefix.
     * @param int|null                                                  $maxLifetimeSeconds      Max idle lifetime.
     * @param SettingsRepositoryInterface|null                          $settingsRepository      Optional settings repo.
     * @param int|null                                                  $absoluteLifetimeSeconds Max absolute lifetime.
     * @param ExportStorageManager|null                                 $exportStorageManager    Export cleaner.
     */
    public function __construct(
        private readonly CronExecutionGatewayInterface|ApiClientInterface|PDO|null $source = null,
        ?string $tablePrefix = null,
        private readonly ?int $maxLifetimeSeconds = null,
        private readonly ?SettingsRepositoryInterface $settingsRepository = null,
        private readonly ?int $absoluteLifetimeSeconds = null,
        private readonly ?ExportStorageManager $exportStorageManager = null,
    ) {
        $this->hasExplicitPrefix = $tablePrefix !== null;
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = self::assertValidPrefix($resolvedPrefix);
    }

    /**
     * {@inheritdoc}
     */
    public function run(): string
    {
        $purgedExports = $this->purgeStaleExportFiles();
        $source = $this->source ?? $this->resolvePdo();
        $summary = ($this->source === null && !$this->hasExplicitPrefix && $source instanceof PDO)
            ? $this->runAcrossAllTiers($source)
            : $this->runSinglePrefix($source);

        return $purgedExports > 0
            ? sprintf('%s Purged %d stale export file(s).', $summary, $purgedExports)
            : $summary;
    }

    private function purgeStaleExportFiles(): int
    {
        try {
            return ($this->exportStorageManager ?? new ExportStorageManager())->purgeStaleExportFiles();
        } catch (DataExchangeException) {
            return 0;
        }
    }

    private function runSinglePrefix(mixed $source): string
    {
        $lifetime = $this->resolveLifetime($source, $this->tablePrefix);
        $apiResult = $this->runViaApi($source, $lifetime);
        if ($apiResult !== null) {
            return $apiResult;
        }

        if ($source instanceof PDO) {
            $absoluteLifetime = $this->resolveAbsoluteLifetime($source, $this->tablePrefix);
            [$deletedCount, $cutoff] = $this->purgePrefix($source, $this->tablePrefix, $lifetime, $absoluteLifetime);

            return sprintf(
                'Cleaned up %d expired user session(s) older than %s (Lifetime: %ds).',
                $deletedCount,
                date('Y-m-d H:i:s', $cutoff),
                $lifetime
            );
        }

        return 'Cleanup skipped: No database or API connection available.';
    }

    private function runAcrossAllTiers(PDO $pdo): string
    {
        $totalDeleted = 0;
        $localTiers = \App\Core\Tier\Application\Service\LocalHostingTierResolver::resolveLocallyHostedTiers(
            $pdo,
            null,
            'mod_user_sessions'
        );
        foreach ($localTiers as $tier) {
            $prefix = $tier->prefix();
            try {
                $lifetime = $this->resolveLifetime($pdo, $prefix);
                $absoluteLifetime = $this->resolveAbsoluteLifetime($pdo, $prefix);
                [$deletedCount] = $this->purgePrefix($pdo, $prefix, $lifetime, $absoluteLifetime);
                $totalDeleted += $deletedCount;
            } catch (PDOException $e) {
                error_log(sprintf(
                    '[CleanupExpiredSessionsTask] Purge failed for tier "%s": %s',
                    $prefix,
                    $e->getMessage()
                ));
                continue;
            }
        }

        $tierList = implode(', ', array_map(static fn(AppTier $tier): string => $tier->value, $localTiers));

        return sprintf(
            'Cleaned up %d expired user session(s) across all active tiers (%s).',
            $totalDeleted,
            $tierList
        );
    }

    private function resolveLifetime(mixed $source, string $prefix): int
    {
        if ($this->maxLifetimeSeconds !== null) {
            return $this->maxLifetimeSeconds;
        }

        $settingsRepo = $this->resolveSettingsRepository($source, $prefix);
        if ($settingsRepo === null) {
            return self::DEFAULT_IDLE_LIFETIME_SECONDS;
        }
        $idle = $settingsRepo->getInt('session_idle_timeout', 0);

        return $idle > 0
            ? $idle
            : $settingsRepo->getInt('session_lifetime_seconds', self::DEFAULT_IDLE_LIFETIME_SECONDS);
    }

    private function resolveAbsoluteLifetime(mixed $source, string $prefix): int
    {
        if ($this->absoluteLifetimeSeconds !== null) {
            return $this->absoluteLifetimeSeconds;
        }

        $settingsRepo = $this->resolveSettingsRepository($source, $prefix);

        return $settingsRepo?->getInt('session_absolute_lifetime_seconds', self::DEFAULT_ABSOLUTE_LIFETIME_SECONDS)
            ?? self::DEFAULT_ABSOLUTE_LIFETIME_SECONDS;
    }

    private function resolveSettingsRepository(mixed $source, string $prefix): ?SettingsRepositoryInterface
    {
        if ($this->settingsRepository !== null) {
            return $this->settingsRepository;
        }

        return $source instanceof PDO ? new SqlSettingsRepository($source, $prefix) : null;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function purgePrefix(PDO $pdo, string $prefix, int $lifetime, int $absoluteLifetime): array
    {
        $validatedPrefix = self::assertValidPrefix($prefix);
        $table = $validatedPrefix . 'mod_user_sessions';
        $cutoff = time() - $lifetime;
        $isSqlite = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $deletedCount = 0;
        $iterations = 0;
        do {
            $batchResult = SessionLifecycleArchiver::archiveExpired(
                $pdo,
                $table,
                $cutoff,
                $absoluteLifetime,
                $isSqlite
            );
            $batchCount = $batchResult !== false ? $batchResult : 0;
            $deletedCount += $batchCount;
            $iterations++;
        } while (!$isSqlite && $batchCount === 5000 && $iterations < 20);

        return [$deletedCount, $cutoff];
    }

    private static function assertValidPrefix(string $prefix): string
    {
        $tier = AppTier::tryFromPrefix($prefix);
        if ($tier === null || $tier->prefix() !== $prefix) {
            throw new InvalidArgumentException(sprintf('Invalid session table prefix "%s".', $prefix));
        }

        return $tier->prefix();
    }

    /**
     * Runs session cleanup via API controller or client if available.
     *
     * @param mixed $source Source handler.
     * @param int $lifetime Session max lifetime seconds.
     * @return string|null Result message or null.
     */
    private function runViaApi(mixed $source, int $lifetime): ?string
    {
        if ($source instanceof CronExecutionGatewayInterface) {
            $factory = new Psr17Factory();
            $req = $factory->createServerRequest('POST', '/api/v1/cron/tasks/cleanup-sessions')
                ->withParsedBody(['lifetime_seconds' => $lifetime]);
            $response = $source->cleanupSessions($req);
            $data = (array)json_decode((string)$response->getBody(), true);
            return (string)($data['message'] ?? 'Cleanup executed via API.');
        }

        if ($source instanceof ApiClientInterface) {
            $data = $source->post('/api/v1/cron/tasks/cleanup-sessions', [
                'lifetime_seconds' => $lifetime,
            ]);
            return (string)($data['message'] ?? 'Cleanup executed via API.');
        }

        return null;
    }

    /**
     * Resolves fallback PDO connection from installer configuration.
     */
    private function resolvePdo(): ?PDO
    {
        return FallbackPdoResolver::resolveDefaultConnection();
    }
}
