<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Middleware\ApiExceptionMiddleware;
use App\Core\Api\Middleware\ApiExtractionQuotaMiddleware;
use App\Core\Api\Middleware\ApiLoggingMiddleware;
use App\Core\Api\Middleware\ApiPayloadGuardMiddleware;
use App\Core\Api\Middleware\ApiTokenMiddleware;
use App\Core\Api\Middleware\CorsMiddleware;
use App\Core\Api\Middleware\IdempotencyMiddleware;
use App\Core\Api\Middleware\RequestIdMiddleware;
use App\Core\Api\Middleware\StepUpSudoMiddleware;
use App\Core\Api\Middleware\ThreePlaneGatewayMiddleware;
use App\Core\Api\Middleware\TierApiGatewayMiddleware;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Security\Middleware\InputSanitizerMiddleware;
use App\Core\Security\Middleware\QueryParameterGuardMiddleware;
use App\Core\Security\Middleware\RateLimiterMiddleware;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Builds and executes middleware pipeline chains for REST API request processing.
 *
 * @package App\Core\Api\Presentation
 */
final readonly class ApiMiddlewarePipelineBuilder
{
    /**
     * ApiMiddlewarePipelineBuilder constructor.
     */
    public function __construct(
        private RequestIdMiddleware $requestIdMiddleware,
        private CorsMiddleware $corsMiddleware,
        private ApiPayloadGuardMiddleware $apiPayloadGuardMiddleware,
        private RateLimiterMiddleware $apiLimiter,
        private IdempotencyMiddleware $idempotency,
        private CsrfMiddleware $csrf,
        private ApiTokenMiddleware $tokenMiddleware,
        private ?ApiLoggingMiddleware $apiLoggingMiddleware = null,
        private ?InputSanitizerMiddleware $sanitizerMiddleware = null,
        private ?QueryParameterGuardMiddleware $queryGuardMiddleware = null,
        private ?TierApiGatewayMiddleware $tierGatewayMiddleware = null,
        private ?ThreePlaneGatewayMiddleware $threePlaneGatewayMiddleware = null,
        private ?StepUpSudoMiddleware $stepUpSudoMiddleware = null,
        private ?ApiExtractionQuotaMiddleware $extractionQuotaMiddleware = null,
        private ApiExceptionMiddleware $exceptionMiddleware = new ApiExceptionMiddleware(),
    ) {
    }

    /**
     * Builds and executes the outer dispatch pipeline (RequestId -> Cors -> Payload -> Logger -> 3Plane -> Sanitizer).
     */
    public function buildDispatchPipeline(
        ApiDispatcher $dispatcher,
        string $path,
        ServerRequestInterface $request,
        ?\Closure $domainFallback = null,
    ): ResponseInterface {
        $guardHandler = new class($dispatcher, $path, $domainFallback) implements RequestHandlerInterface {
            public function __construct(
                private ApiDispatcher $dispatcher,
                private string $path,
                private ?\Closure $domainFallback,
            ) {
            }

            public function handle(ServerRequestInterface $r): ResponseInterface
            {
                return $this->dispatcher->runPipeline($this->path, $r, $this->domainFallback);
            }
        };

        $queryGuard = $this->queryGuardMiddleware ?? new QueryParameterGuardMiddleware();
        $queryHandler = new class($queryGuard, $guardHandler) implements RequestHandlerInterface {
            public function __construct(
                private QueryParameterGuardMiddleware $queryGuard,
                private RequestHandlerInterface $next
            ) {
            }

            public function handle(ServerRequestInterface $r): ResponseInterface
            {
                return $this->queryGuard->process($r, $this->next);
            }
        };

        $sanitizer = $this->sanitizerMiddleware ?? new InputSanitizerMiddleware();
        $sanitizerHandler = new class($sanitizer, $queryHandler) implements RequestHandlerInterface {
            public function __construct(
                private InputSanitizerMiddleware $sanitizer,
                private RequestHandlerInterface $next
            ) {
            }

            public function handle(ServerRequestInterface $r): ResponseInterface
            {
                return $this->sanitizer->process($r, $this->next);
            }
        };

        $payloadGuardHandler = new class(
            $this->apiPayloadGuardMiddleware,
            $sanitizerHandler
        ) implements RequestHandlerInterface {
            public function __construct(
                private ApiPayloadGuardMiddleware $guard,
                private RequestHandlerInterface $next
            ) {
            }

            public function handle(ServerRequestInterface $r): ResponseInterface
            {
                return $this->guard->process($r, $this->next);
            }
        };

        $planeGatewayHandler = $this->threePlaneGatewayMiddleware !== null
            ? new class($this->threePlaneGatewayMiddleware, $payloadGuardHandler) implements RequestHandlerInterface {
                public function __construct(
                    private ThreePlaneGatewayMiddleware $planeGateway,
                    private RequestHandlerInterface $next,
                ) {
                }

                public function handle(ServerRequestInterface $r): ResponseInterface
                {
                    return $this->planeGateway->process($r, $this->next);
                }
            }
            : $payloadGuardHandler;

        $exceptionHandler = new class($this->exceptionMiddleware, $planeGatewayHandler) implements
            RequestHandlerInterface {
            public function __construct(
                private ApiExceptionMiddleware $exceptionBoundary,
                private RequestHandlerInterface $next,
            ) {
            }

            public function handle(ServerRequestInterface $r): ResponseInterface
            {
                return ApiJsonResponder::withCurrentRequest(
                    $r,
                    fn(): ResponseInterface => $this->exceptionBoundary->process($r, $this->next)
                );
            }
        };

        $corsHandler = $this->apiLoggingMiddleware !== null
            ? new class($this->apiLoggingMiddleware, $exceptionHandler) implements RequestHandlerInterface {
                public function __construct(
                    private ApiLoggingMiddleware $logger,
                    private RequestHandlerInterface $next
                ) {
                }

                public function handle(ServerRequestInterface $r): ResponseInterface
                {
                    return $this->logger->process($r, $this->next);
                }
            }
            : $exceptionHandler;

        $requestIdHandler = new class($this->corsMiddleware, $corsHandler) implements RequestHandlerInterface {
            public function __construct(
                private CorsMiddleware $cors,
                private RequestHandlerInterface $next
            ) {
            }

            public function handle(ServerRequestInterface $r): ResponseInterface
            {
                return $this->cors->process($r, $this->next);
            }
        };

        return $this->requestIdMiddleware->process($request, $requestIdHandler);
    }

    /**
     * Builds and executes the authenticated route pipeline (RateLimiter -> TokenAuth -> TierGateway -> Idempotency).
     */
    public function buildAuthenticatedPipeline(
        ApiDispatcher $dispatcher,
        string $path,
        ServerRequestInterface $req,
        ?\Closure $domainFallback = null,
    ): ResponseInterface {
        $innerHandler = new class($dispatcher, $path, $domainFallback) implements RequestHandlerInterface {
            public function __construct(
                private ApiDispatcher $dispatcher,
                private string $path,
                private ?\Closure $domainFallback,
            ) {
            }

            public function handle(ServerRequestInterface $r): ResponseInterface
            {
                return $this->dispatcher->routeAuthenticatedEndpoint($this->path, $r, null, $this->domainFallback);
            }
        };

        $quotaWrapped = $this->extractionQuotaMiddleware !== null
            ? new class($this->extractionQuotaMiddleware, $innerHandler) implements RequestHandlerInterface {
                public function __construct(
                    private ApiExtractionQuotaMiddleware $quota,
                    private RequestHandlerInterface $next,
                ) {
                }

                public function handle(ServerRequestInterface $r): ResponseInterface
                {
                    return $this->quota->process($r, $this->next);
                }
            }
            : $innerHandler;

        $sudoWrapped = $this->stepUpSudoMiddleware !== null
            ? new class($this->stepUpSudoMiddleware, $quotaWrapped) implements RequestHandlerInterface {
                public function __construct(
                    private StepUpSudoMiddleware $sudo,
                    private RequestHandlerInterface $next,
                ) {
                }

                public function handle(ServerRequestInterface $r): ResponseInterface
                {
                    return $this->sudo->process($r, $this->next);
                }
            }
            : $quotaWrapped;

        $idempotencyHandler = new class($this->idempotency, $sudoWrapped) implements RequestHandlerInterface {
            public function __construct(
                private IdempotencyMiddleware $idempotency,
                private RequestHandlerInterface $next
            ) {
            }

            public function handle(ServerRequestInterface $r): ResponseInterface
            {
                return $this->idempotency->process($r, $this->next);
            }
        };

        $gatewayHandler = $this->tierGatewayMiddleware !== null
            ? new class($this->tierGatewayMiddleware, $idempotencyHandler) implements RequestHandlerInterface {
                public function __construct(
                    private TierApiGatewayMiddleware $gateway,
                    private RequestHandlerInterface $next
                ) {
                }

                public function handle(ServerRequestInterface $r): ResponseInterface
                {
                    return $this->gateway->process($r, $this->next);
                }
            }
            : $idempotencyHandler;

        $hasTierGateway = $this->tierGatewayMiddleware !== null;
        $tokenHandler = new class($this->tokenMiddleware, $gatewayHandler, $hasTierGateway) implements
            RequestHandlerInterface {
            public function __construct(
                private ApiTokenMiddleware $token,
                private RequestHandlerInterface $next,
                private bool $hasTierGateway,
            ) {
            }

            public function handle(ServerRequestInterface $r): ResponseInterface
            {
                $hasExplicitToken = str_starts_with($r->getHeaderLine('Authorization'), 'Bearer ')
                    || $r->getHeaderLine('X-API-Key') !== '';
                $hasInterTierSig = $this->hasTierGateway
                    && !$hasExplicitToken
                    && str_starts_with($r->getUri()->getPath(), '/api/v1/')
                    && trim($r->getHeaderLine('X-Signature')) !== ''
                    && trim($r->getHeaderLine('X-Tier-Id')) !== '';

                return $hasInterTierSig ? $this->next->handle($r) : $this->token->process($r, $this->next);
            }
        };

        return $this->apiLimiter->process($req, $tokenHandler);
    }

    /**
     * Executes CSRF middleware protection for state-modifying session-authenticated requests.
     */
    public function processSessionCsrf(
        ApiDispatcher $dispatcher,
        string $path,
        PermissionContext $context,
        ServerRequestInterface $req,
        ?\Closure $domainFallback = null,
    ): ResponseInterface {
        $csrfHandler = new class($dispatcher, $path, $context, $domainFallback) implements RequestHandlerInterface {
            public function __construct(
                private ApiDispatcher $dispatcher,
                private string $path,
                private PermissionContext $context,
                private ?\Closure $domainFallback,
            ) {
            }

            public function handle(ServerRequestInterface $r): ResponseInterface
            {
                return $this->dispatcher->dispatchAuthenticatedRoute(
                    $this->path,
                    $r,
                    $this->context,
                    $this->domainFallback
                );
            }
        };

        return $this->csrf->process($req, $csrfHandler);
    }

    /**
     * Executes rate limiting, idempotency replay protection, and extraction quotas on Guest-plane fallbacks.
     */
    public function buildGuestPipeline(
        ServerRequestInterface $req,
        \Psr\Http\Message\ResponseFactoryInterface $factory,
        ?\Closure $domainFallback = null,
    ): ResponseInterface {
        $guestTerminal = new class($factory, $domainFallback) implements RequestHandlerInterface {
            public function __construct(
                private \Psr\Http\Message\ResponseFactoryInterface $factory,
                private ?\Closure $domainFallback,
            ) {
            }

            public function handle(ServerRequestInterface $r): ResponseInterface
            {
                $res = $this->domainFallback !== null ? ($this->domainFallback)($r) : null;
                if ($res instanceof ResponseInterface) {
                    return $res;
                }
                return (new ApiJsonResponder($this->factory))->error(
                    'API endpoint not found.',
                    404,
                    null,
                    'ENDPOINT_NOT_FOUND',
                    $r
                );
            }
        };

        $quotaWrapped = $this->extractionQuotaMiddleware !== null
            ? new class($this->extractionQuotaMiddleware, $guestTerminal) implements RequestHandlerInterface {
                public function __construct(
                    private ApiExtractionQuotaMiddleware $quota,
                    private RequestHandlerInterface $next,
                ) {
                }

                public function handle(ServerRequestInterface $r): ResponseInterface
                {
                    return $this->quota->process($r, $this->next);
                }
            }
            : $guestTerminal;

        $idempotencyHandler = new class($this->idempotency, $quotaWrapped) implements RequestHandlerInterface {
            public function __construct(
                private IdempotencyMiddleware $idempotency,
                private RequestHandlerInterface $next,
            ) {
            }

            public function handle(ServerRequestInterface $r): ResponseInterface
            {
                return $this->idempotency->process($r, $this->next);
            }
        };

        return $this->apiLimiter->process($req, $idempotencyHandler);
    }
}
