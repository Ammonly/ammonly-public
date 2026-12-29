<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\TierDescriptor;
use DomainException;

/**
 * Validates tier descriptor bounds (`id >= 1`, `VARCHAR(16)` prefix) and enforces collision-free registration.
 */
final readonly class TierDescriptorValidator
{
    public const string PREFIX_REGEX = '/^[a-z][a-z0-9_]{0,14}_$/';

    /**
     * @param array<string, TierDescriptor> $baseline
     * @return list<string>
     */
    public static function collectReservedCoreNames(array $baseline): array
    {
        $reserved = [];
        foreach ($baseline as $desc) {
            $reserved[] = strtolower($desc->name);
            foreach ($desc->aliases as $alias) {
                $reserved[] = strtolower($alias);
            }
        }

        return array_values(array_unique($reserved));
    }

    /**
     * @param array<string, mixed> $loaded
     * @param list<string>         $coreReservedNames
     */
    public static function assertValidExtensionIdentity(
        TierDescriptor $desc,
        array $loaded,
        array $coreReservedNames,
    ): void {
        if (!isset($loaded['id']) || !is_numeric($loaded['id']) || $desc->id < 1) {
            throw new DomainException(sprintf("Tier '%s' must declare unique integer id >= 1.", $desc->name));
        }
        if (preg_match(self::PREFIX_REGEX, $desc->prefix) !== 1) {
            throw new DomainException(sprintf("Tier '%s' must declare a valid prefix.", $desc->name));
        }
        if (!$desc->isExtensionTier) {
            return;
        }
        if (in_array(strtolower($desc->name), $coreReservedNames, true)) {
            throw new DomainException(sprintf("Extension tier name '%s' collides with a core tier.", $desc->name));
        }
        foreach ($desc->aliases as $alias) {
            $cleanAlias = strtolower(trim($alias));
            if ($cleanAlias !== '' && in_array($cleanAlias, $coreReservedNames, true)) {
                throw new DomainException(sprintf(
                    "Extension tier '%s' alias '%s' collides with a core tier.",
                    $desc->name,
                    $alias
                ));
            }
        }
    }

    /** @param array<string, TierDescriptor> $descriptors */
    public static function assertNoCollisions(array $descriptors): void
    {
        $seenIds = [];
        $seenPrefixes = [];
        $seenNames = [];
        $seenRoutes = [];
        $seenFolders = [];
        $seenCookies = [];

        foreach ($descriptors as $desc) {
            if ($desc->id < 1) {
                throw new DomainException(sprintf("Tier '%s' must declare unique integer id >= 1.", $desc->name));
            }
            if (preg_match(self::PREFIX_REGEX, $desc->prefix) !== 1) {
                throw new DomainException(sprintf("Tier '%s' must declare a valid prefix.", $desc->name));
            }
            self::registerUniqueScalar($seenIds, (string) $desc->id, $desc->name, 'Tier ID');
            self::assertAndRegisterPrefix($seenPrefixes, $desc->prefix, $desc->name);
            self::assertAndRegisterNamesAndAliases($seenNames, $desc);

            $normRoute = '/' . strtolower(trim($desc->route, '/'));
            self::registerUniqueScalar($seenRoutes, $normRoute, $desc->name, 'Tier route');

            $normFolder = strtolower(trim($desc->folderName, '/\\'));
            if ($normFolder !== '') {
                self::registerUniqueScalar($seenFolders, $normFolder, $desc->name, 'Tier folder');
            }

            $normCookie = strtolower(
                (string) preg_replace('/^__(?:Host|Secure)-/i', '', trim($desc->sessionCookie))
            );
            if ($normCookie !== '') {
                self::registerUniqueScalar($seenCookies, $normCookie, $desc->name, 'Tier session cookie');
            }
        }
    }

    /** @param array<string, string> $seen */
    private static function registerUniqueScalar(
        array &$seen,
        string $value,
        string $tierName,
        string $fieldLabel,
    ): void {
        if (isset($seen[$value]) && $seen[$value] !== $tierName) {
            throw new DomainException(sprintf(
                "%s collision ('%s') between '%s' and '%s'.",
                $fieldLabel,
                $value,
                $seen[$value],
                $tierName
            ));
        }
        $seen[$value] = $tierName;
    }

    /** @param array<string, string> $seenPrefixes */
    private static function assertAndRegisterPrefix(array &$seenPrefixes, string $prefix, string $tierName): void
    {
        foreach ($seenPrefixes as $existingPrefix => $existingName) {
            if (str_starts_with($prefix, $existingPrefix) || str_starts_with($existingPrefix, $prefix)) {
                throw new DomainException(sprintf(
                    "Tier prefix collision ('%s' vs '%s') between '%s' and '%s'.",
                    $prefix,
                    $existingPrefix,
                    $tierName,
                    $existingName
                ));
            }
        }
        $seenPrefixes[$prefix] = $tierName;
    }

    /** @param array<string, string> $seenNames */
    private static function assertAndRegisterNamesAndAliases(array &$seenNames, TierDescriptor $desc): void
    {
        $tokens = [strtolower($desc->name)];
        foreach ($desc->aliases as $alias) {
            $clean = strtolower(trim($alias));
            if ($clean !== '' && !in_array($clean, $tokens, true)) {
                $tokens[] = $clean;
            }
        }
        foreach ($tokens as $token) {
            self::registerUniqueScalar($seenNames, $token, $desc->name, 'Tier name/alias');
        }
    }
}
