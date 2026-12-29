<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Application\SsoAuthenticationOrchestrator;
use App\Modules\Workspace\Start\Users\Application\DTO\SamlSloRequestDto;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

/**
 * Browser Web controller dedicated to validated SAML 2.0 Single Logout (SLO) endpoints.
 *
 * @package App\Modules\Workspace\Start\Users\Presentation\Web
 */
final readonly class SsoLogoutWebController
{
    public function __construct(
        private SsoAuthenticationOrchestrator $orchestrator,
        private SsoWebRequestHelper $helper,
        private RequestValidationService $validationService = new RequestValidationService(),
    ) {
    }

    public function samlSlo(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $tier = $this->helper->resolveTier($request);
        $validation = $this->validationService->validateRequest($request, SamlSloRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof SamlSloRequestDto) {
            return $this->helper->redirect($this->helper->resolveLoginPath($tier, $request));
        }

        $dto = $validation->dto;
        $isRedirect = strtoupper($request->getMethod()) === 'GET';

        try {
            $res = $this->orchestrator->handleSamlSingleLogout(
                $slug,
                $dto->samlRequest,
                $dto->relayState !== '' ? $dto->relayState : null,
                $this->helper->resolveTierBaseUrl($tier, $request),
                $isRedirect,
                $dto->sigAlg !== '' ? $dto->sigAlg : null,
                $dto->signature !== '' ? $dto->signature : null,
                $request->getUri()->getQuery()
            );
            $this->helper->terminateCurrentSession($tier);

            if (is_string($res['redirect_url']) && $res['redirect_url'] !== '') {
                return $this->helper->redirect($res['redirect_url']);
            }
        } catch (RuntimeException $e) {
            error_log('[SsoLogoutWebController] SAML SLO warning: ' . $e->getMessage());
        }

        return $this->helper->redirect($this->helper->resolveLoginPath($tier, $request));
    }
}
