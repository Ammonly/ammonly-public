<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Csp;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Request-scoped dynamic CSP origin and Trusted Types policy collector.
 *
 * Allows server-rendered head/telemetry plugin blocks to register strictly validated HTTPS
 * origins (`script-src`, `connect-src`, `frame-src`) and Trusted Types policy names for the
 * active HTTP response without widening baseline CSP headers globally across other routes/tiers.
 *
 * @package App\Core\Security\Csp
 */
interface CspDynamicPolicyInterface
{
    public function allowScriptOrigin(string $origin): void;

    public function allowWasmEvaluation(): void;

    /** @return list<string> */
    public function getAllowedScriptOrigins(): array;

    public function allowConnectOrigin(string $origin): void;

    /** @return list<string> */
    public function getAllowedConnectOrigins(): array;

    public function allowFrameOrigin(string $origin): void;

    /** @return list<string> */
    public function getAllowedFrameOrigins(): array;

    public function allowTrustedTypesPolicy(string $policyName): void;

    /** @return list<string> */
    public function getAllowedTrustedTypesPolicies(): array;
}
