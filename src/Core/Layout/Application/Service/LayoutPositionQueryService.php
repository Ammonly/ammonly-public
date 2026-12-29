<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\LayoutBlockProviderInterface;
use App\Core\Layout\Domain\Contract\LayoutRepositoryInterface;
use App\Core\Layout\Infrastructure\Repository\SqlLayoutRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;

/**
 * Application query service resolving layout position blocks and UI/CMS plugin assignments.
 */
final readonly class LayoutPositionQueryService implements LayoutBlockProviderInterface
{
    private const string IDENTIFIER_REGEX = '/^[\w-]{1,64}$/';

    public function __construct(
        private LayoutRepositoryInterface $repository,
    ) {
    }

    public static function fromSource(object $source, ?string $tablePrefix = null): self
    {
        if ($source instanceof self) {
            return $source;
        }
        if ($source instanceof LayoutRepositoryInterface) {
            return new self($source);
        }
        if ($source instanceof PDO) {
            $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();

            return new self(new SqlLayoutRepository($source, $prefix));
        }

        throw new InvalidArgumentException('Unsupported layout position source object.');
    }

    /**
     * Validates position code and theme identifier, returning an error message on failure.
     */
    public function validatePositionParams(string $code, mixed $rawTheme): ?string
    {
        if (preg_match(self::IDENTIFIER_REGEX, $code) !== 1) {
            return 'Invalid position code parameter.';
        }
        if (!is_string($rawTheme) || preg_match(self::IDENTIFIER_REGEX, $rawTheme) !== 1) {
            return 'Invalid theme parameter.';
        }

        return null;
    }

    /** {@inheritdoc} */
    public function fetchPositionBlocksFromDb(string $positionCode, string $themeName): array
    {
        return $this->repository->findBlocksForPosition($positionCode, $themeName);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchPositionPluginsFromDb(string $positionCode, string $themeName = '*'): array
    {
        return $this->repository->findPluginsForPosition($positionCode, $themeName);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchPluginByKeyFromDb(string $widgetKey): ?array
    {
        return $this->repository->findPluginByKey($widgetKey);
    }

    public function hasConfiguredPluginsInDb(): bool
    {
        return $this->repository->hasConfiguredWidgets();
    }
}
