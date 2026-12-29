<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Presentation\Htmx\DataExchangeHtmxController;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Engine\Presentation\Api\FilterColumnsApiController;
use App\Core\Engine\Presentation\Api\MediaUploadApiControllerInterface;
use App\Core\Engine\Presentation\Api\ModuleFieldsApiController;
use App\Core\Engine\Presentation\Api\ModuleRelationsApiController;
use App\Core\Engine\Presentation\Api\PicklistValuesApiController;
use App\Core\Engine\Presentation\Api\RelationMmApiController;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Translation\Presentation\Api\LanguageTranslationsApiController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment as TwigEnvironment;

/**
 * HTMX Engine Request Handler.
 *
 * Dispatches HTMX asynchronous operations for central CRUD, picklist values,
 * module fields reordering/deletion, and module related filters & picklists.
 *
 * @package App\Core\Engine\Presentation\Web
 */
final readonly class HtmxEngineRequestHandler implements RequestHandlerInterface
{
    /**
     * HtmxEngineRequestHandler constructor.
     *
     * @param AuthenticatedOnlyMiddleware                $authMiddleware     Authentication check middleware.
     * @param string                                     $path               Requested URI path.
     * @param CentralEngineApiController                  $engineApi          Central CRUD engine API.
     * @param PicklistValuesApiController                 $picklistValuesApi  Picklist values API controller.
     * @param ModuleFieldsApiController                   $moduleFieldsApi    Module fields API controller.
     * @param ModuleRelationsApiController                $moduleRelationsApi Module relations (filters/picklists) API.
     * @param PermissionContextFactory                    $contextFactory     Factory for actor permission context.
     * @param Psr17Factory                                $factory            PSR-17 response factory.
     * @param RelationMmApiController|null                $relationMmApi      M:M relation API controller.
     * @param TwigEnvironment|null                        $twig               Twig template engine.
     * @param MediaUploadApiControllerInterface|null      $mediaUploadApi     Media upload controller.
     * @param LanguageTranslationsApiController|null      $languageTranslationsApi Translations controller.
     * @param FilterColumnsApiController|null             $filterColumnsApi   Filter columns customizer controller.
     */
    public function __construct(
        private AuthenticatedOnlyMiddleware         $authMiddleware,
        private string                              $path,
        private CentralEngineApiController          $engineApi,
        private PicklistValuesApiController         $picklistValuesApi,
        private ModuleFieldsApiController           $moduleFieldsApi,
        private ModuleRelationsApiController        $moduleRelationsApi,
        private PermissionContextFactory            $contextFactory,
        private Psr17Factory                        $factory,
        private ?RelationMmApiController            $relationMmApi = null,
        private ?TwigEnvironment                    $twig = null,
        private ?MediaUploadApiControllerInterface   $mediaUploadApi = null,
        private ?LanguageTranslationsApiController  $languageTranslationsApi = null,
        private ?DataExchangeHtmxController         $dataExchangeHtmxController = null,
        private ?FilterColumnsApiController         $filterColumnsApi = null,
    ) {
    }

    /**
     * Handles incoming request passing through authentication.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @return ResponseInterface PSR-7 response.
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->authMiddleware->process(
            $request,
            new HtmxEngineDispatchHandler($this)
        );
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getEngineApi(): CentralEngineApiController
    {
        return $this->engineApi;
    }

    public function getPicklistValuesApi(): PicklistValuesApiController
    {
        return $this->picklistValuesApi;
    }

    public function getModuleFieldsApi(): ModuleFieldsApiController
    {
        return $this->moduleFieldsApi;
    }

    public function getModuleRelationsApi(): ModuleRelationsApiController
    {
        return $this->moduleRelationsApi;
    }

    public function getContextFactory(): PermissionContextFactory
    {
        return $this->contextFactory;
    }

    public function getFactory(): Psr17Factory
    {
        return $this->factory;
    }

    public function getRelationMmApi(): ?RelationMmApiController
    {
        return $this->relationMmApi;
    }

    public function getTwig(): ?TwigEnvironment
    {
        return $this->twig;
    }

    public function getMediaUploadApi(): ?MediaUploadApiControllerInterface
    {
        return $this->mediaUploadApi;
    }

    public function getLanguageTranslationsApi(): ?LanguageTranslationsApiController
    {
        return $this->languageTranslationsApi;
    }

    public function getDataExchangeHtmxController(): ?DataExchangeHtmxController
    {
        return $this->dataExchangeHtmxController;
    }

    public function getFilterColumnsApi(): ?FilterColumnsApiController
    {
        return $this->filterColumnsApi;
    }
}
