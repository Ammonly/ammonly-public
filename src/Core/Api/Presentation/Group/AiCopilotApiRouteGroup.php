<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Presentation\Api\AiCopilotApiController;
use App\Core\Assistant\Presentation\Api\McpDiscoveryAndRpcController;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Integrations\Presentation\Api\IntegrationsDiagnosticApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Versioned REST API route group for Multi-Model AI Copilot (`/api/v1/ai/*`, `/api/v1/mcp*`,
 * `/api/v1/integrations/{id}/ai-*`, and `/api/v1/logs/ai-chat/{id}/payload`).
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class AiCopilotApiRouteGroup
{
    private const string THREAD_ROUTE_REGEX = '#^/api/v1/ai/threads/([a-zA-Z0-9-]{8,64})$#';

    private ResponseFactoryInterface $factory;

    public function __construct(
        private ?AiCopilotApiController $aiCopilotApi = null,
        ?ResponseFactoryInterface $factory = null,
        private ?IntegrationsDiagnosticApiController $integrationsDiagnosticApi = null,
        private ?McpDiscoveryAndRpcController $mcpApi = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
    }

    public function route(string $path, ServerRequestInterface $req, PermissionContext $context): ?ResponseInterface
    {
        if (!$this->hasMatchingPrefix($path)) {
            return null;
        }
        $method = strtoupper($req->getMethod());
        $direct = $this->routeMcpAndDiagnostics($path, $method, $req, $context);

        return $direct ?? $this->dispatchAiOrFallback($path, $method, $req, $context);
    }

    private function routeMcpAndDiagnostics(
        string $path,
        string $method,
        ServerRequestInterface $req,
        PermissionContext $context
    ): ?ResponseInterface {
        return match (true) {
            $path === '/api/v1/mcp/manifest' && $method === 'GET'
                => $this->mcpApi !== null ? $this->mcpApi->manifest($req, $context) : $this->unavailableResponse(),
            $path === '/api/v1/mcp' && $method === 'POST'
                => $this->mcpApi !== null ? $this->mcpApi->handleRpc($req, $context) : $this->unavailableResponse(),
            preg_match('#^/api/v1/integrations/(\d+)/test$#', $path, $m) === 1 && $method === 'POST'
                => $this->integrationsDiagnosticApi !== null
                    ? $this->integrationsDiagnosticApi->test($req, $context, (int) $m[1])
                    : $this->unavailableResponse(),
            default => null,
        };
    }

    private function dispatchAiOrFallback(
        string $path,
        string $method,
        ServerRequestInterface $req,
        PermissionContext $context
    ): ?ResponseInterface {
        if ($this->aiCopilotApi === null) {
            return $this->matchesKnownEndpoint($path) ? $this->unavailableResponse() : null;
        }

        return $this->routeChatEndpoints($path, $method, $req, $context)
            ?? $this->routeAdminEndpoints($path, $method, $req, $context);
    }

    private function hasMatchingPrefix(string $path): bool
    {
        return str_starts_with($path, '/api/v1/ai/')
            || $path === '/api/v1/mcp'
            || $path === '/api/v1/mcp/manifest'
            || str_starts_with($path, '/api/v1/integrations/')
            || str_starts_with($path, '/api/v1/logs/ai-chat/');
    }

    private function matchesKnownEndpoint(string $path): bool
    {
        return in_array(
            $path,
            ['/api/v1/ai/assistants', '/api/v1/ai/threads', '/api/v1/ai/chat/messages', '/api/v1/ai/speech/transcribe'],
            true
        )
            || preg_match(self::THREAD_ROUTE_REGEX, $path) === 1
            || preg_match('#^/api/v1/ai/proposals/([a-f0-9]{16,64})/(?:confirm|reject)$#', $path) === 1
            || preg_match('#^/api/v1/integrations/\d+/ai-(?:test|models|user|schema)$#', $path) === 1
            || preg_match('#^/api/v1/logs/ai-chat/\d+/payload$#', $path) === 1;
    }

    private function routeChatEndpoints(
        string $path,
        string $method,
        ServerRequestInterface $req,
        PermissionContext $context,
    ): ?ResponseInterface {
        assert($this->aiCopilotApi !== null);

        return match (true) {
            $path === '/api/v1/ai/assistants' && $method === 'GET'
                => $this->aiCopilotApi->listAssistants($req, $context),
            $path === '/api/v1/ai/threads' && $method === 'GET'
                => $this->aiCopilotApi->listThreads($req, $context),
            (bool) preg_match(self::THREAD_ROUTE_REGEX, $path, $m) && $method === 'GET'
                => $this->aiCopilotApi->getThread($req, $context, $m[1]),
            (bool) preg_match(self::THREAD_ROUTE_REGEX, $path, $m) && $method === 'DELETE'
                => $this->aiCopilotApi->archiveThread($req, $context, $m[1]),
            $path === '/api/v1/ai/chat/messages' && $method === 'POST'
                => $this->aiCopilotApi->sendMessage($req, $context),
            $path === '/api/v1/ai/speech/transcribe' && $method === 'POST'
                => $this->aiCopilotApi->transcribeSpeech($req, $context),
            (bool) preg_match('#^/api/v1/ai/proposals/([a-f0-9]{16,64})/confirm$#', $path, $m) && $method === 'POST'
                => $this->aiCopilotApi->confirmProposal($req, $context, $m[1]),
            (bool) preg_match('#^/api/v1/ai/proposals/([a-f0-9]{16,64})/reject$#', $path, $m) && $method === 'POST'
                => $this->aiCopilotApi->rejectProposal($req, $context, $m[1]),
            default => null,
        };
    }

    private function routeAdminEndpoints(
        string $path,
        string $method,
        ServerRequestInterface $req,
        PermissionContext $context,
    ): ?ResponseInterface {
        assert($this->aiCopilotApi !== null);

        return match (true) {
            (bool) preg_match('#^/api/v1/integrations/(\d+)/ai-test$#', $path, $m) && $method === 'POST'
                => $this->aiCopilotApi->testIntegration($req, $context, (int) $m[1]),
            (bool) preg_match('#^/api/v1/integrations/(\d+)/ai-models$#', $path, $m) && $method === 'GET'
                => $this->aiCopilotApi->discoverModels($req, $context, (int) $m[1]),
            (bool) preg_match('#^/api/v1/integrations/(\d+)/ai-user$#', $path, $m) && $method === 'POST'
                => $this->aiCopilotApi->provisionAiUser($req, $context, (int) $m[1]),
            (bool) preg_match('#^/api/v1/integrations/(\d+)/ai-schema$#', $path, $m) && $method === 'GET'
                => $this->aiCopilotApi->inspectSchema($req, $context, (int) $m[1]),
            (bool) preg_match('#^/api/v1/integrations/(\d+)/ai-schema$#', $path, $m) && $method === 'PUT'
                => $this->aiCopilotApi->updateSchema($req, $context, (int) $m[1]),
            (bool) preg_match('#^/api/v1/logs/ai-chat/(\d+)/payload$#', $path, $m) && $method === 'GET'
                => $this->aiCopilotApi->getLogPayload($req, $context, (int) $m[1]),
            default => null,
        };
    }

    private function unavailableResponse(): ResponseInterface
    {
        $res = $this->factory->createResponse(503)->withHeader('Content-Type', 'application/json');
        $res->getBody()->write('{"success":false,"error":"AI Copilot service is unavailable."}');
        $res->getBody()->rewind();

        return $res;
    }
}
