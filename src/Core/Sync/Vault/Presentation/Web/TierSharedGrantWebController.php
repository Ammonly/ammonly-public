<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Sync\Vault\Application\DTO\SharedGrantSubmitDto;
use App\Core\Sync\Vault\Application\DTO\SharedGrantUnlockDto;
use App\Core\Sync\Vault\Application\Service\TierSharedGrantAccessService;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;
use Yiisoft\Http\ContentDispositionHeader;
use Yiisoft\Session\SessionInterface;

/**
 * Multi-tier Presentation Controller for Dedicated Share Links (`/{tier}/s/{envelope}`)
 * across any tier declaring `shared_grants` (`quote_sign`, `document_access`, `shared_form`, `order_tracking`).
 */
final readonly class TierSharedGrantWebController
{
    private const string TEMPLATE_SHARED_GRANT = 'cms/vault/shared_grant.twig';

    public function __construct(
        private TierSharedGrantAccessService $grantService,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?PowChallengeService $powService = null,
        private bool $enforcePow = false,
    ) {
    }

    public function view(ServerRequestInterface $request, string $envelope): ResponseInterface
    {
        $state = $this->grantService->inspectGrantEnvelope($envelope, $this->session);
        $mode = $state['mode'];
        if ($mode === 'not_found') {
            return $this->renderGrantPage($request, $envelope, ['mode' => 'not_found'], 404);
        }

        $status = match ($mode) {
            'locked'                     => 423,
            'denied', 'password_invalid' => 403,
            default                      => 200,
        };

        return $this->renderGrantPage($request, $envelope, $state, $status);
    }

    public function unlock(ServerRequestInterface $request, string $envelope): ResponseInterface
    {
        $validated = $this->validationService->validateRequest($request, SharedGrantUnlockDto::class);
        $dto = $validated->isValid && $validated->dto instanceof SharedGrantUnlockDto ? $validated->dto : null;
        if ($dto === null || !$this->isPowValidForUnlock($dto)) {
            return $this->renderGrantPage($request, $envelope, ['mode' => 'password_invalid'], 422);
        }
        if ($dto->website !== '') {
            return $this->redirectToEnvelope($request, $envelope);
        }

        $result = $this->grantService->submitPasswordUnlock($envelope, $dto->password, $this->session);

        return $result['accepted']
            ? $this->redirectToEnvelope($request, $envelope)
            : $this->renderGrantPage($request, $envelope, ['mode' => 'not_found'], 404);
    }

    public function submit(ServerRequestInterface $request, string $envelope): ResponseInterface
    {
        $validated = $this->validationService->validateRequest($request, SharedGrantSubmitDto::class);
        if (!$validated->isValid || !$validated->dto instanceof SharedGrantSubmitDto) {
            return $this->renderGrantPage($request, $envelope, ['mode' => 'denied'], 422);
        }

        $ok = $this->grantService->submitGrantAction($envelope, $validated->dto, $this->session);

        return $ok
            ? $this->renderGrantPage($request, $envelope, ['mode' => 'submitted'], 200)
            : $this->renderGrantPage($request, $envelope, ['mode' => 'denied'], 403);
    }

    public function download(ServerRequestInterface $request, string $envelope): ResponseInterface
    {
        unset($request);
        $file = $this->grantService->resolveDownloadableVaultFile($envelope, $this->session);
        $bytes = $file !== null ? file_get_contents($file['path']) : false;
        if ($file === null || !is_string($bytes)) {
            return $this->applyNoStoreSecurityHeaders($this->responseFactory->createResponse(404));
        }

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', $file['mime_type'])
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader(ContentDispositionHeader::name(), ContentDispositionHeader::attachment($file['filename']))
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY');
        $response->getBody()->write($bytes);

        return $this->applyNoStoreSecurityHeaders($response);
    }

    private function isPowValidForUnlock(SharedGrantUnlockDto $dto): bool
    {
        if (!$this->enforcePow || $this->powService === null) {
            return true;
        }
        $solution = $dto->powNonce !== '' ? $dto->powNonce : $dto->powChallenge;

        return $solution !== '' && $this->powService->verifySolution($solution);
    }

    /** @param array<string, mixed> $state */
    private function renderGrantPage(
        ServerRequestInterface $request,
        string $envelope,
        array $state,
        int $statusCode,
    ): ResponseInterface {
        $tierBase = $this->resolveTierBasePrefix($request);
        $pow = ($this->enforcePow && $this->powService !== null) ? $this->powService->createChallenge() : null;
        $lease = $state['lease'] ?? null;
        $html = $this->twig->render(self::TEMPLATE_SHARED_GRANT, [
            'tier_base_path' => $tierBase,
            'shop_base'      => $tierBase,
            'envelope'       => $envelope,
            'grant_mode'     => (string) ($state['mode'] ?? 'not_found'),
            'grant_claims'   => $state['claims'] ?? [],
            'lease_uuid'     => is_object($lease) && isset($lease->leaseUuid) ? $lease->leaseUuid : null,
            'resource'       => $state['resource'] ?? null,
            'content'        => $state['content'] ?? [],
            'pow_challenge'  => $pow,
        ]);

        $response = $this->responseFactory->createResponse($statusCode)
            ->withHeader('Content-Type', 'text/html; charset=UTF-8');
        $response->getBody()->write($html);

        return $this->applyNoStoreSecurityHeaders($response);
    }

    private function redirectToEnvelope(ServerRequestInterface $request, string $envelope): ResponseInterface
    {
        $target = $this->resolveTierBasePrefix($request) . '/s/' . rawurlencode($envelope);

        return $this->applyNoStoreSecurityHeaders(
            $this->responseFactory->createResponse(303)->withHeader('Location', $target)
        );
    }

    private function resolveTierBasePrefix(ServerRequestInterface $request): string
    {
        $tier = $this->grantService->tier();
        $mount = '/' . $tier->folderName();
        $path = $request->getUri()->getPath();
        if ($path === $mount || str_starts_with($path, $mount . '/')) {
            return $mount;
        }

        return ActiveTierContext::baseUri($tier, $request);
    }

    private function applyNoStoreSecurityHeaders(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }
}
