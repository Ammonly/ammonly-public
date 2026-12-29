<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Presentation\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Modules\Panel\Automation\Checklist\Application\Service\ChecklistDesignerService;
use App\Modules\Panel\Automation\Checklist\Application\Service\ChecklistToggleService;
use App\Modules\Panel\Automation\Checklist\Infrastructure\Repository\SqlChecklistModuleCatalogQuery;
use App\Modules\Panel\Automation\Checklist\Infrastructure\Repository\SqlChecklistRepository;
use App\Modules\Panel\Automation\Checklist\Presentation\Api\ChecklistApiController;
use App\Modules\Panel\Automation\Checklist\Presentation\Api\ChecklistCrossTierProxy;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;

/**
 * Presentation factory assembling `ChecklistApiController` with its Application services
 * and SQL repositories so the controller itself remains isolated from raw PDO and `Sql*` classes.
 *
 * @package App\Modules\Panel\Automation\Checklist\Presentation\Factory
 */
final readonly class ChecklistApiControllerFactory
{
    public static function fromEngineApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory
    ): ?ChecklistApiController {
        $pdo = $engineApi?->getPdo();
        if ($engineApi === null || $pdo === null) {
            return null;
        }
        $crud = $engineApi->getCrudService();
        $guard = $crud->getPermissionGuard();
        $repo = new SqlChecklistRepository($pdo);
        $psr17 = $factory instanceof Psr17Factory ? $factory : new Psr17Factory();

        return new ChecklistApiController(
            new ChecklistToggleService($repo, $crud, $crud->getMetadataRepository(), $guard),
            new ChecklistDesignerService($repo, new SqlChecklistModuleCatalogQuery($pdo), $crud, $guard),
            $psr17,
            null,
            new ChecklistCrossTierProxy(guard: $guard)
        );
    }
}
