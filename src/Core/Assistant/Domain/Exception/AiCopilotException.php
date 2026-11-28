<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;
use Throwable;

/**
 * Typed domain exception for AI Copilot availability, policy, quota, circuit-breaker, and upstream errors.
 *
 * @package App\Core\Assistant\Domain\Exception
 */
final class AiCopilotException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $httpStatus = 400,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }

    public static function unavailable(string $message = 'AI Copilot is not available for this account.'): self
    {
        return new self($message, 'ai_unavailable', 403);
    }

    public static function unauthenticated(): self
    {
        return new self('Authentication is required to use AI Copilot.', 'ai_unauthenticated', 401);
    }

    public static function circuitOpen(int $retryAfterSeconds): self
    {
        return new self(
            sprintf('AI model endpoint is temporarily cooling down after errors (retry in %ds).', $retryAfterSeconds),
            'ai_circuit_open',
            503
        );
    }

    public static function concurrencyExceeded(int $maxConcurrent): self
    {
        return new self(
            sprintf('AI Copilot concurrency limit (%d active requests) reached. Please retry shortly.', $maxConcurrent),
            'ai_concurrency_exceeded',
            429
        );
    }

    public static function quotaExceeded(string $scope, int $limit): self
    {
        return new self(
            sprintf('AI Copilot %s limit (%d) has been reached.', $scope, $limit),
            'ai_quota_exceeded',
            429
        );
    }

    public static function ssrfBlocked(string $reason): self
    {
        return new self($reason, 'ai_ssrf_blocked', 422);
    }

    public static function upstreamFailed(string $reason, int $status = 502): self
    {
        return new self($reason, 'ai_upstream_failed', $status);
    }

    public static function policyDenied(string $reason, string $code = 'ai_schema_denied'): self
    {
        return new self($reason, $code, 403);
    }

    public static function proposalExpired(): self
    {
        return new self('This AI change proposal has expired or was already processed.', 'ai_proposal_expired', 410);
    }

    public static function proposalConflict(string $reason): self
    {
        return new self($reason, 'ai_proposal_conflict', 409);
    }
}
