<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Interface contract for resolving tier-isolated cache, session, and physical storage directory paths.
 *
 * Ensures complete physical and logical separation across Panel ('panel'), Helpdesk ('helpdesk'),
 * and CRM ('crm') tiers in accordance with multi-tier architecture guidelines.
 *
 * @package App\Core\Tier\Application\Service\Contract
 */
interface TierStoragePathResolverInterface
{
    /**
     * Resolves the current active architectural tier from context or execution environment.
     *
     * @param string|null $context Optional path, module name, or profile identifier.
     * @return AppTier Current active application tier.
     */
    public function resolveTier(?string $context = null): AppTier;

    /**
     * Resolves the dedicated Twig template cache path for the given tier.
     *
     * @param string $basePath Project root filesystem path.
     * @param AppTier|null $tier Optional explicit application tier.
     * @param string|null $profile Optional profile fallback ('admin' or 'user').
     * @return string Isolated absolute directory path for compiled Twig templates.
     */
    public function getTwigCachePath(string $basePath, ?AppTier $tier = null, ?string $profile = null): string;

    /**
     * Resolves the dedicated i18n translation cache path for the given tier.
     *
     * @param string $basePath Project root filesystem path.
     * @param AppTier|null $tier Optional explicit application tier.
     * @return string Isolated absolute directory path for compiled translation dictionaries.
     */
    public function getTranslationsCachePath(string $basePath, ?AppTier $tier = null): string;

    /**
     * Resolves the dedicated Yii3 framework runtime metadata cache path for the given tier.
     *
     * @param string $basePath Project root filesystem path.
     * @param AppTier|null $tier Optional explicit application tier.
     * @return string Isolated absolute directory path for runtime container and config caches.
     */
    public function getRuntimeCachePath(string $basePath, ?AppTier $tier = null): string;

    /**
     * Resolves the dedicated document records storage directory path for the given tier.
     *
     * @param string $basePath Project root filesystem path.
     * @param int|null $documentId Optional specific document record ID.
     * @param AppTier|null $tier Optional explicit application tier.
     * @return string Isolated absolute directory path for document file storage.
     */
    public function getDocumentsPath(string $basePath, ?int $documentId = null, ?AppTier $tier = null): string;

    /**
     * Resolves the dedicated comment attachments storage directory path for the given tier.
     *
     * @param string $basePath Project root filesystem path.
     * @param int|null $commentId Optional specific comment record ID.
     * @param AppTier|null $tier Optional explicit application tier.
     * @return string Isolated absolute directory path for comment attachment file storage.
     */
    public function getCommentsAttachmentPath(string $basePath, ?int $commentId = null, ?AppTier $tier = null): string;

    /**
     * Resolves the dedicated application log directory path for the given tier.
     *
     * @param string $basePath Project root filesystem path.
     * @param AppTier|null $tier Optional explicit application tier.
     * @return string Isolated absolute directory path for log files.
     */
    public function getLogsPath(string $basePath, ?AppTier $tier = null): string;

    /**
     * Resolves the dedicated uploads directory path for the given tier.
     *
     * @param string $basePath Project root filesystem path.
     * @param AppTier|null $tier Optional explicit application tier.
     * @return string Isolated absolute directory path for uploaded assets.
     */
    public function getUploadsPath(string $basePath, ?AppTier $tier = null): string;

    /**
     * Resolves the root storage directory path dedicated to the given tier.
     *
     * @param string $basePath Project root filesystem path.
     * @param AppTier|null $tier Optional explicit application tier.
     * @return string Isolated absolute root directory path for the tier.
     */
    public function getTierStorageRoot(string $basePath, ?AppTier $tier = null): string;

    /**
     * Resolves the dedicated avatars directory path for the given tier.
     *
     * @param string $basePath Project root filesystem path.
     * @param AppTier|null $tier Optional explicit application tier.
     * @return string Isolated absolute directory path for user avatars.
     */
    public function getAvatarsPath(string $basePath, ?AppTier $tier = null): string;

    /**
     * Resolves the dedicated i18n translation overrides directory path for the given tier.
     *
     * @param string $basePath Project root filesystem path.
     * @param AppTier|null $tier Optional explicit application tier.
     * @return string Isolated absolute directory path for translation overrides.
     */
    public function getTranslationOverridesPath(string $basePath, ?AppTier $tier = null): string;
}

