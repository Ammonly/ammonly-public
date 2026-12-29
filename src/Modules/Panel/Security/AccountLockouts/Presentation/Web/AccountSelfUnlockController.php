<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Application\DTO\AccountUnlockRequestDto;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountUnlockService;
use App\Modules\Panel\Security\AccountLockouts\Domain\Exception\SecurityLockoutException;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Guest self-service account unlock controller (`/unlock-account`).
 *
 * Ensures safe `GET /unlock-account?token=...` requests (such as email link-scanner prefetches)
 * render a confirmation form WITHOUT consuming the single-use token, consuming the token strictly on `POST`.
 */
final readonly class AccountSelfUnlockController
{
    use ApiResponseTrait;

    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string CONTENT_TYPE_JSON = 'application/json; charset=utf-8';
    private const string TEMPLATE_UNLOCK = 'auth/unlock_account.twig';
    private const string LOGIN_PATH = '/login';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private AccountUnlockService $unlockService,
        private ?TwigEnvironment $twig = null,
        private RequestValidationService $validationService = new RequestValidationService()
    ) {
    }

    /**
     * Renders unlock confirmation page without consuming the single-use token.
     */
    public function confirmForm(ServerRequestInterface $request): ResponseInterface
    {
        $token = trim((string) (($request->getQueryParams())['token'] ?? ''));
        $basePath = $this->resolveBasePath($request);
        $isValid = $token !== '' && $this->unlockService->validateUnlockToken($token);

        $csrfToken = $this->resolveCsrfToken($request);
        if (!$isValid) {
            return $this->renderView(
                template: self::TEMPLATE_UNLOCK,
                vars: [
                    'token'     => '',
                    'is_valid'  => false,
                    'error'     => 'This account unlock link is invalid or has expired.',
                    'base_path' => $basePath,
                ],
                fallbackHtml: $this->buildFallbackHtml($basePath, '', false, 'Invalid or expired unlock link.'),
                status: 400
            );
        }

        return $this->renderView(
            template: self::TEMPLATE_UNLOCK,
            vars: [
                'token'     => $token,
                'is_valid'  => true,
                'error'     => null,
                'base_path' => $basePath,
            ],
            fallbackHtml: $this->buildFallbackHtml($basePath, $token, true, null, $csrfToken),
            status: 200
        );
    }

    /**
     * Consumes the single-use unlock token on explicit `POST /unlock-account` confirmation.
     */
    public function submitUnlock(ServerRequestInterface $request): ResponseInterface
    {
        $basePath = $this->resolveBasePath($request);
        $wantsJson = str_contains($request->getHeaderLine('Accept'), 'application/json');

        $validation = $this->validationService->validateRequest($request, AccountUnlockRequestDto::class);
        if (!$validation->isValid) {
            $err = $validation->getFirstError() ?? 'Unlock token is required.';

            return $this->renderUnlockFailure($basePath, $err, 422, $wantsJson);
        }

        /** @var AccountUnlockRequestDto $dto */
        $dto = $validation->dto;

        try {
            $this->unlockService->unlockWithToken($dto->token);
            $loginUrl = $basePath . self::LOGIN_PATH;

            return $wantsJson
                ? $this->unlockJsonResponse([
                    'status'       => true,
                    'success'      => true,
                    'message'      => 'Your account has been unlocked. You may now sign in.',
                    'redirect_url' => $loginUrl,
                ], 200)
                : $this->withSecurityHeaders(
                    $this->responseFactory->createResponse(302)->withHeader('Location', $loginUrl)
                );
        } catch (SecurityLockoutException $e) {
            $msg = $e->getMessage() !== '' ? $e->getMessage() : 'Unable to unlock account with the provided token.';

            return $this->renderUnlockFailure($basePath, $msg, 400, $wantsJson);
        }
    }

    private function renderUnlockFailure(
        string $basePath,
        string $error,
        int $status,
        bool $wantsJson
    ): ResponseInterface {
        return $wantsJson
            ? $this->unlockJsonResponse(['status' => false, 'success' => false, 'message' => $error], $status)
            : $this->renderView(
                self::TEMPLATE_UNLOCK,
                ['token' => '', 'is_valid' => false, 'error' => $error, 'base_path' => $basePath],
                $this->buildFallbackHtml($basePath, '', false, $error),
                $status
            );
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function renderView(string $template, array $vars, string $fallbackHtml, int $status): ResponseInterface
    {
        $html = ($this->twig !== null && $this->twig->getLoader()->exists($template))
            ? $this->twig->render($template, $vars)
            : $fallbackHtml;

        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);

        return $this->withSecurityHeaders($response->withHeader('Content-Type', self::CONTENT_TYPE_HTML));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function unlockJsonResponse(array $payload, int $status): ResponseInterface
    {
        $response = $this->buildJsonResponse($this->responseFactory, $payload, $status);

        return $this->withSecurityHeaders($response->withHeader('Content-Type', self::CONTENT_TYPE_JSON));
    }

    private function withSecurityHeaders(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    private function buildFallbackHtml(
        string $basePath,
        string $token,
        bool $isValid,
        ?string $error,
        string $csrfToken = ''
    ): string {
        $action = htmlspecialchars($basePath . '/unlock-account', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $loginHref = htmlspecialchars($basePath . self::LOGIN_PATH, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeToken = htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeCsrf = htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeError = $error !== null ? htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';

        if (!$isValid) {
            return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
                . '<title>Account Unlock</title></head><body><main>'
                . '<h1>Account Unlock</h1><p role="alert">' . $safeError . '</p>'
                . '<a href="' . $loginHref . '">Return to sign in</a></main></body></html>';
        }

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<title>Confirm Account Unlock</title></head><body><main>'
            . '<h1>Confirm Account Unlock</h1>'
            . '<p>Click the button below to unlock your account.</p>'
            . '<form method="post" action="' . $action . '">'
            . '<input type="hidden" name="_csrf" value="' . $safeCsrf . '">'
            . '<input type="hidden" name="token" value="' . $safeToken . '">'
            . '<button type="submit">Unlock Account</button>'
            . '</form></main></body></html>';
    }

    private function resolveCsrfToken(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('csrf_token');

        return is_string($attr) ? $attr : '';
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $baseAttr = $request->getAttribute('base_path');
        if (is_string($baseAttr)) {
            return rtrim($baseAttr, '/');
        }
        $attr = $request->getAttribute('app_tier')
            ?? $request->getAttribute('tier')
            ?? $request->getAttribute('request_tier');
        $parsedAttr = $attr instanceof AppTier ? $attr : null;
        if ($parsedAttr === null && is_string($attr) && $attr !== '') {
            $parsedAttr = AppTier::tryFromProfile($attr);
        }
        $tier = $parsedAttr ?? (new TierPrefixResolver())->resolveTier($request->getUri()->getPath());

        return rtrim($tier->baseUri($request->getUri()->getHost()), '/');
    }
}
