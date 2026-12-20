#!/usr/bin/env php
<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || define('AMMONLY_APP', true);

/**
 * Post-installation self-cleanup script.
 *
 * Removes installation-only entrypoints, SQL bootstrap datasets, profile installer manifests,
 * and one-shot provisioning classes while retaining all runtime-referenced Installer classes
 * required by `bin/yii`, `Updater`, `ModuleBuilder`, and multi-tier topology resolution.
 *
 * @package Ammonly\AppAdmin\Bin
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script can only be executed in CLI mode.\n");
    exit(1);
}

$targetRoot = dirname(__DIR__);
$envCleanupDir = $cleanupTargetDir ?? ($_SERVER['AMMONLY_CLEANUP_TARGET_DIR'] ?? null);
unset($_SERVER['AMMONLY_CLEANUP_TARGET_DIR']);
if (is_string($envCleanupDir) && $envCleanupDir !== '') {
    $targetRoot = $envCleanupDir;
} elseif (isset($argv[1]) && is_string($argv[1]) && $argv[1] !== '' && !str_starts_with($argv[1], '-')) {
    $targetRoot = $argv[1];
}

$targetRoot = rtrim($targetRoot, '/\\');

if (is_dir($targetRoot . '/.agents/scripts') || is_file($targetRoot . '/phpunit.xml')) {
    return;
}

$failedPaths = [];

$unlinkLinkOrFile = static function (string $path) use (&$failedPaths): bool {
    $removed = (is_link($path) && PHP_OS_FAMILY === 'Windows' && is_dir($path))
        ? rmdir($path)
        : unlink($path);
    if (!$removed) {
        $failedPaths[] = $path;
    }

    return $removed;
};

$removeEntry = static function (
    string $fullPath,
    array $keepRelative,
    callable $recurse
) use ($targetRoot, $unlinkLinkOrFile): bool {
    $relPath = ltrim(str_replace('\\', '/', substr($fullPath, strlen($targetRoot))), '/');
    if (in_array($relPath, $keepRelative, true)) {
        return false;
    }
    if (is_link($fullPath) || is_file($fullPath)) {
        return $unlinkLinkOrFile($fullPath);
    }

    return is_dir($fullPath) ? (bool) $recurse($fullPath, $keepRelative) : true;
};

$removeTree = static function (
    string $dir,
    array $keepRelative = []
) use (&$removeTree, $removeEntry, $unlinkLinkOrFile, &$failedPaths): bool {
    if (is_link($dir)) {
        return $unlinkLinkOrFile($dir);
    }
    $items = is_dir($dir) ? scandir($dir) : null;
    if (!is_array($items)) {
        return $items === null;
    }

    $keptAny = false;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        if (!$removeEntry($dir . '/' . $item, $keepRelative, $removeTree)) {
            $keptAny = true;
        }
    }

    if (!$keptAny && !rmdir($dir)) {
        $failedPaths[] = $dir;
        $keptAny = true;
    }

    return !$keptAny;
};

foreach (['install.sh', 'bin/install'] as $relFile) {
    $filePath = $targetRoot . '/' . $relFile;
    if (is_link($filePath) || is_file($filePath)) {
        $unlinkLinkOrFile($filePath);
    }
}

foreach (['database/sql', 'database/test', 'database/config', 'database/docker-init'] as $relDir) {
    $removeTree($targetRoot . '/' . $relDir);
}
$databaseDir = $targetRoot . '/database';
if (is_dir($databaseDir) && !is_link($databaseDir)) {
    $remainingDb = array_diff(scandir($databaseDir) ?: [], ['.', '..']);
    if ($remainingDb === []) {
        rmdir($databaseDir);
    }
}

$profilesDir = $targetRoot . '/profiles';
if (is_dir($profilesDir) && !is_link($profilesDir)) {
    $profileEntries = scandir($profilesDir);
    if (is_array($profileEntries)) {
        foreach ($profileEntries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $tierInstall = $profilesDir . '/' . $entry . '/install.php';
            if (is_link($tierInstall) || is_file($tierInstall)) {
                $unlinkLinkOrFile($tierInstall);
            }
        }
    }
}

$removeTree(
    $targetRoot . '/src/Core/Installer',
    [
        'src/Core/Installer/ApiSeederService.php',
        'src/Core/Installer/InstallerException.php',
        'src/Core/Installer/Contract/PostInstallHookInterface.php',
        'src/Core/Installer/Contract/ShellCommandRunnerInterface.php',
        'src/Core/Installer/Domain/Exception/SqlDatasetImportException.php',
        'src/Core/Installer/Dto/DockerTierDescriptor.php',
        'src/Core/Installer/Dto/InstallBlueprintDto.php',
        'src/Core/Installer/Dto/InstallNodeSpecDto.php',
        'src/Core/Installer/Dto/TierInstallDefinition.php',
        'src/Core/Installer/Infrastructure/NativeShellCommandRunner.php',
        'src/Core/Installer/Orchestrator/DockerNginxConfigRenderer.php',
        'src/Core/Installer/Orchestrator/NginxRateLimitPolicy.php',
        'src/Core/Installer/PostInstall/BuiltInApiAccountsPostInstallHook.php',
        'src/Core/Installer/PostInstall/ProfilePermissionsPostInstallHook.php',
        'src/Core/Installer/PostInstall/StorefrontBaselinePostInstallHook.php',
        'src/Core/Installer/PostInstall/TierApiMethodsPostInstallHook.php',
        'src/Core/Installer/PostInstall/TierUiPluginsBaselineSeeder.php',
        'src/Core/Installer/Service/DockerTierManifestResolver.php',
        'src/Core/Installer/Service/ExtensionOverlayProvisioner.php',
        'src/Core/Installer/Service/HostedModulePicklistSqlResolver.php',
        'src/Core/Installer/Service/InstallationProgressReporter.php',
        'src/Core/Installer/Service/InstallerFileSystemHelper.php',
        'src/Core/Installer/Service/InstallerLogger.php',
        'src/Core/Installer/Service/InstallerLoggerInterface.php',
        'src/Core/Installer/Service/InstallerReleaseVersionResolver.php',
        'src/Core/Installer/Service/MetadataCatalogRepairer.php',
        'src/Core/Installer/Service/MetadataCatalogSyncService.php',
        'src/Core/Installer/Service/MetadataCrmNewsletterCatalogReconciler.php',
        'src/Core/Installer/Service/MetadataCrossTierReconciler.php',
        'src/Core/Installer/Service/MetadataIdResolver.php',
        'src/Core/Installer/Service/MetadataNewsletterAndOperationalReconciler.php',
        'src/Core/Installer/Service/MetadataPicklistIdCollisionRepairer.php',
        'src/Core/Installer/Service/MetadataStorefrontAndFieldReconciler.php',
        'src/Core/Installer/Service/MetadataV006CatalogRepairer.php',
        'src/Core/Installer/Service/MetadataWorkloadIsolationRepairer.php',
        'src/Core/Installer/Service/MetadataWorkspaceAndFieldCatalogReconciler.php',
        'src/Core/Installer/Service/MetadataZeroLicenseAndRegionalRepairer.php',
        'src/Core/Installer/Service/ModuleAssetPublisher.php',
        'src/Core/Installer/Service/ModuleCompanionTableProvisioner.php',
        'src/Core/Installer/Service/ModuleDatasetResolver.php',
        'src/Core/Installer/Service/RecordScopeIndexProvisioner.php',
        'src/Core/Installer/Service/SqlDatasetImporter.php',
        'src/Core/Installer/Service/SqlPrefixTransformerService.php',
        'src/Core/Installer/Service/SqlStatementSplitter.php',
        'src/Core/Installer/Service/SystemOwnershipFieldProvisioner.php',
        'src/Core/Installer/Service/SystemSharedFieldProvisioner.php',
        'src/Core/Installer/Service/TierCatalogTableSyncHelper.php',
        'src/Core/Installer/Service/TierDatabaseCredentialConfigResolver.php',
        'src/Core/Installer/Service/TierDatabasePrivilegeProvisioner.php',
        'src/Core/Installer/Service/TierDmlPrefixGuard.php',
        'src/Core/Installer/Service/TierInstallCatalog.php',
        'src/Core/Installer/Service/TierPhysicalTableSynchronizer.php',
        'src/Core/Installer/Service/TopologyApiDomainsResolver.php',
        'src/Core/Installer/Service/TopologyManifestWriter.php',
        'src/Core/Installer/Service/WorkloadDictionarySqlApplier.php',
        'src/Core/Installer/Service/WorkspaceExtensionBridge.php',
    ]
);

$selfTarget = $targetRoot . '/bin/post-install-cleanup.php';
if (is_link($selfTarget) || is_file($selfTarget)) {
    $unlinkLinkOrFile($selfTarget);
}

if ($failedPaths !== []) {
    fwrite(STDERR, "Post-install cleanup failed to remove paths:\n");
    foreach ($failedPaths as $failedPath) {
        fwrite(STDERR, "  - {$failedPath}\n");
    }
    exit(1);
}
