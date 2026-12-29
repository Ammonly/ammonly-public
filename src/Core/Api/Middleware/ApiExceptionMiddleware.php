<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Instance\Domain\Exception\RemoteInstanceApiException;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Modules\Panel\Identity\Structure\Domain\Exception\StructureReassignRequiredException;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Central PSR-15 REST API Domain & Security Exception Boundary (`ADR-0038`).
 *
 * Converts uncaught domain, validation, BOLA/CBAC, and MFA step-up exceptions into
 * standardized RFC 9457 JSON envelopes via `ApiJsonResponder` before leaving the API pipeline.
 */
final readonly class ApiExceptionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private ApiJsonResponder $responder = new ApiJsonResponder(new Psr17Factory()),
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (
            MfaStepUpRequiredException
            | ModuleNotFoundException
            | RecordNotFoundException
            | RemoteInstanceApiException
            | PermissionDeniedException
            | StructureReassignRequiredException
            | ValidationException
            | Exception $e
        ) {
            return $this->responder->fromException($e, $request);
        }
    }
}
