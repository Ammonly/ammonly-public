<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Router\Route;

/**
 * Resolves and executes generic `[Controller::class, 'method']` or `Closure` actions on FastRoute `Route`s.
 *
 * @package App\Core\Bootstrap\Dispatcher
 */
final readonly class FastRouteActionInvoker
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(
        private Psr17Factory $psr17Factory,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private ?ContainerInterface $container = null,
        private ?PDO $pdo = null,
        private ?TwigEnvironment $twig = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?CsrfMiddleware $csrfMiddleware = null,
    ) {
    }

    public function invoke(?Route $route, ServerRequestInterface $request): ?ResponseInterface
    {
        $middlewares = ($route !== null && $route->getData('hasMiddlewares'))
            ? $route->getData('enabledMiddlewares')
            : [];
        $actionKey = $middlewares !== [] ? array_key_last($middlewares) : null;
        $callable = $actionKey !== null ? $this->resolveActionCallable($middlewares[$actionKey]) : null;
        if ($callable === null) {
            return null;
        }

        $declared = array_slice($middlewares, 0, -1);
        $chainOrError = $this->resolveMiddlewareChain($declared, $request);
        if ($chainOrError instanceof ResponseInterface) {
            return $chainOrError;
        }

        $runner = fn(ServerRequestInterface $req): ?ResponseInterface
            => $this->executeCallable($callable, $this->withPermissionContext($req));

        return $chainOrError === []
            ? $runner($request)
            : $this->executeMiddlewareChain($chainOrError, $request, $runner);
    }

    /**
     * Gives routed actions the same `permission_context` attribute `PermissionContextMiddleware` sets on the other
     * pipelines. Without it, controllers that read the attribute fail closed with 401 for a signed-in user. An
     * already authenticated context is kept; a missing or anonymous one is resolved from the session.
     */
    private function withPermissionContext(ServerRequestInterface $request): ServerRequestInterface
    {
        $current = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);
        if ($this->contextFactory === null || ($current instanceof PermissionContext && $current->isAuthenticated())) {
            return $request;
        }

        return $request->withAttribute(
            PermissionContextMiddleware::REQUEST_ATTRIBUTE,
            $this->contextFactory->createFromRequest($request)
        );
    }

    /**
     * @param list<mixed> $declared
     * @return list<MiddlewareInterface>|ResponseInterface
     */
    private function resolveMiddlewareChain(array $declared, ServerRequestInterface $request): array|ResponseInterface
    {
        $resolved = [];
        $hasCsrf = false;
        foreach ($declared as $definition) {
            $instance = $this->resolveMiddlewareInstance($definition);
            if ($instance === null) {
                return $this->buildMiddlewareFailureResponse();
            }
            if ($instance instanceof CsrfMiddleware) {
                $hasCsrf = true;
            }
            $resolved[] = $instance;
        }

        if (!$hasCsrf && $this->shouldEnforceAutomaticCsrf($request)) {
            $autoCsrf = $this->resolveMiddlewareInstance(CsrfMiddleware::class);
            if ($autoCsrf !== null) {
                $resolved[] = $autoCsrf;
            }
        }

        return $resolved;
    }

    private function resolveMiddlewareInstance(mixed $definition): ?MiddlewareInterface
    {
        $direct = match (true) {
            $definition instanceof MiddlewareInterface => $definition,
            $definition === AuthenticatedOnlyMiddleware::class => $this->authMiddleware,
            $definition === CsrfMiddleware::class && $this->csrfMiddleware !== null => $this->csrfMiddleware,
            default => null,
        };
        $canLookup = is_string($definition) && $this->container !== null && $this->container->has($definition);
        if ($direct !== null || !$canLookup) {
            return $direct;
        }
        $candidate = $this->container->get($definition);

        return $candidate instanceof MiddlewareInterface ? $candidate : null;
    }

    private function shouldEnforceAutomaticCsrf(ServerRequestInterface $request): bool
    {
        if (in_array(strtoupper($request->getMethod()), self::SAFE_METHODS, true)) {
            return false;
        }
        if (str_starts_with($request->getUri()->getPath(), '/api/v1/')) {
            return false;
        }
        $hasStatelessAuth = str_starts_with(trim($request->getHeaderLine('Authorization')), 'Bearer ')
            || trim($request->getHeaderLine('X-API-Key')) !== ''
            || trim($request->getHeaderLine('X-Signature')) !== '';

        return !$hasStatelessAuth && $request->getAttribute('internal_subrequest') !== true;
    }

    private function buildMiddlewareFailureResponse(): ResponseInterface
    {
        $res = $this->psr17Factory->createResponse(403)->withHeader('Content-Type', 'application/json');
        $res->getBody()->write(
            '{"status":false,"message":"Forbidden: Required route security middleware unavailable."}'
        );

        return $res;
    }

    /**
     * @param list<MiddlewareInterface> $chain
     * @param Closure(ServerRequestInterface): ?ResponseInterface $runner
     */
    private function executeMiddlewareChain(
        array $chain,
        ServerRequestInterface $request,
        Closure $runner
    ): ResponseInterface {
        $handler = new class($runner, $this->psr17Factory) implements RequestHandlerInterface {
            /** @param Closure(ServerRequestInterface): ?ResponseInterface $fn */
            public function __construct(private Closure $fn, private Psr17Factory $psr17)
            {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return ($this->fn)($req) ?? $this->psr17->createResponse(404);
            }
        };

        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $mw = $chain[$i];
            $next = $handler;
            $handler = new class($mw, $next) implements RequestHandlerInterface {
                public function __construct(private MiddlewareInterface $mw, private RequestHandlerInterface $next)
                {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->mw->process($req, $this->next);
                }
            };
        }

        return $handler->handle($request);
    }

    /**
     * @return array{0: Closure(mixed...): mixed, 1: ReflectionFunctionAbstract}|null
     */
    private function resolveActionCallable(mixed $action): ?array
    {
        if ($action instanceof Closure) {
            return [$action, new ReflectionFunction($action)];
        }
        $isPair = is_array($action)
            && count($action) === 2
            && is_string($action[0])
            && is_string($action[1])
            && class_exists($action[0])
            && method_exists($action[0], $action[1]);
        if (!$isPair) {
            return null;
        }
        /** @var class-string $cls */
        $cls = $action[0];
        $method = (string) $action[1];
        $instance = $this->instantiateController($cls);
        $refMethod = $instance !== null ? new ReflectionMethod($instance, $method) : null;

        return ($instance !== null && $refMethod !== null && $refMethod->isPublic())
            ? [static fn(mixed ...$args): mixed => $refMethod->invokeArgs($instance, $args), $refMethod]
            : null;
    }

    /**
     * @param class-string $className
     */
    private function instantiateController(string $className): ?object
    {
        if ($this->container !== null && $this->container->has($className)) {
            $resolved = $this->container->get($className);
            return is_object($resolved) ? $resolved : null;
        }
        $isCoreModule = str_starts_with($className, 'App\\Modules\\') || str_starts_with($className, 'App\\Core\\');
        $ref = !$isCoreModule ? new ReflectionClass($className) : null;
        if ($ref === null || !$ref->isInstantiable()) {
            return null;
        }
        $ctor = $ref->getConstructor();
        $ctorArgs = ($ctor === null || $ctor->getNumberOfParameters() === 0)
            ? []
            : $this->resolveConstructorArguments($ctor->getParameters());

        return $ctorArgs !== null ? $ref->newInstanceArgs($ctorArgs) : null;
    }

    /**
     * @param list<ReflectionParameter> $params
     * @return list<mixed>|null
     */
    private function resolveConstructorArguments(array $params): ?array
    {
        $args = [];
        foreach ($params as $param) {
            $type = $param->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : '';
            $dep = $this->resolveKnownService($typeName);
            if ($dep !== null) {
                $args[] = $dep;
            } elseif ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } elseif ($param->allowsNull()) {
                $args[] = null;
            } else {
                return null;
            }
        }

        return $args;
    }

    private function resolveKnownService(string $typeName): ?object
    {
        if ($typeName === '') {
            return null;
        }
        if ($this->container !== null && $this->container->has($typeName)) {
            $svc = $this->container->get($typeName);
            if (is_object($svc)) {
                return $svc;
            }
        }

        return match ($typeName) {
            PDO::class => $this->pdo,
            TwigEnvironment::class => $this->twig,
            Psr17Factory::class, ResponseFactoryInterface::class => $this->psr17Factory,
            PermissionContextFactory::class => $this->contextFactory,
            PermissionGuard::class => $this->permissionGuard,
            AuthenticatedOnlyMiddleware::class => $this->authMiddleware,
            default => null,
        };
    }

    /**
     * @param array{0: Closure(mixed...): mixed, 1: ReflectionFunctionAbstract} $resolved
     */
    private function executeCallable(array $resolved, ServerRequestInterface $request): ?ResponseInterface
    {
        [$fn, $ref] = $resolved;
        $args = $this->resolveMethodArguments($ref->getParameters(), $request);
        if ($args === null) {
            return null;
        }
        $result = $fn(...$args);

        return $result instanceof ResponseInterface ? $result : null;
    }

    /**
     * @param list<ReflectionParameter> $params
     * @return list<mixed>|null
     */
    private function resolveMethodArguments(array $params, ServerRequestInterface $request): ?array
    {
        $args = [];
        foreach ($params as $param) {
            [$ok, $val] = $this->resolveSingleMethodArg($param, $request);
            if (!$ok) {
                return null;
            }
            $args[] = $val;
        }

        return $args;
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function resolveSingleMethodArg(ReflectionParameter $param, ServerRequestInterface $request): array
    {
        $type = $param->getType();
        $typeName = $type instanceof ReflectionNamedType ? $type->getName() : '';
        $attr = $request->getAttribute($param->getName());
        $result = [false, null];
        if ($typeName === ServerRequestInterface::class || ($typeName !== '' && is_a($request, $typeName))) {
            $result = [true, $request];
        } elseif ($typeName === PermissionContext::class) {
            $ctx = $this->contextFactory?->createFromRequest($request) ?? PermissionContext::anonymous('127.0.0.1');
            $result = [true, $ctx];
        } elseif ($attr !== null) {
            $result = [true, match ($typeName) {
                'int' => (int) $attr,
                'string' => (string) $attr,
                default => $attr,
            }];
        } elseif ($param->isDefaultValueAvailable() || $param->allowsNull()) {
            $result = [true, $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null];
        }

        return $result;
    }
}
