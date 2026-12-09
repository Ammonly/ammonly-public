<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Builds canonical HTTP 403 JSON responses and `HX-Trigger` headers for declarative Profile MFA step-up.
 *
 * Centralizes response serialization across REST API v1 controllers, SudoModeMiddleware, and HTMX
 * web dispatchers so every surface triggers the frontend step-up or MFA enrollment modal consistently.
 *
 * @package App\Core\Security\StepUp\Http
 */
final readonly class MfaStepUpResponseBuilder
{
    public const int WINDOW_SECONDS = 300;

    public static function buildFromException(
        ResponseFactoryInterface $responseFactory,
        MfaStepUpRequiredException $exception,
        ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        return self::build($responseFactory, $exception->isEnrolled, $request);
    }

    public static function build(
        ResponseFactoryInterface $responseFactory,
        bool $enrolled,
        ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        $response = $responseFactory->createResponse(403)
            ->withHeader('Content-Type', 'application/json');

        if ($request !== null && $request->hasHeader('HX-Request')) {
            $hxEvent = $enrolled ? '{"requireMfaStepUp":true}' : '{"requireMfaEnrollment":true}';
            $response = $response->withHeader('HX-Trigger', $hxEvent);
        }

        $payload = $enrolled
            ? [
                'status'              => false,
                'success'             => false,
                'error'               => MfaStepUpRequiredException::CODE_STEP_UP_REQUIRED,
                'message'             => 'Enter your one-time MFA verification code to confirm this operation.',
                'require_sudo'        => true,
                'require_mfa_step_up' => true,
                'window_seconds'      => self::WINDOW_SECONDS,
            ]
            : [
                'status'                 => false,
                'success'                => false,
                'error'                  => MfaStepUpRequiredException::CODE_ENROLLMENT_REQUIRED,
                'message'                => 'This operation requires Multi-Factor Authentication (MFA). '
                    . 'Enable MFA in your account security settings first.',
                'require_mfa_enrollment' => true,
            ];

        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response->getBody()->write($encoded !== false ? $encoded : '{"error":"MFA_STEP_UP_REQUIRED"}');

        return $response;
    }
}
