<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security\Algorithm;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\SignatureAlgorithmInterface;

/**
 * Registry coordinating cryptographic signature verification algorithm implementations.
 *
 * @package App\Core\Updater\Security\Algorithm
 */
final class SignatureAlgorithmRegistry
{
    /** @var list<SignatureAlgorithmInterface> */
    private array $algorithms;

    /**
     * SignatureAlgorithmRegistry constructor.
     *
     * @param list<SignatureAlgorithmInterface>|null $algorithms Optional custom algorithms; defaults to standard set.
     */
    public function __construct(?array $algorithms = null)
    {
        $this->algorithms = $algorithms ?? [
            new Ed25519Algorithm(),
            new Ed25519MlDsa65Algorithm(),
            new RsaSha256Algorithm(),
        ];
    }

    /**
     * Resolves matching algorithm handler for specified algorithm name.
     *
     * @param string $algorithm Algorithm name (e.g. 'ed25519', 'rsa-sha256').
     */
    public function find(string $algorithm): ?SignatureAlgorithmInterface
    {
        return array_find(
            $this->algorithms,
            static fn(SignatureAlgorithmInterface $handler): bool => $handler->supports($algorithm)
        );
    }

    /**
     * Registers an additional signature verification algorithm.
     */
    public function register(SignatureAlgorithmInterface $algorithm): void
    {
        $this->algorithms[] = $algorithm;
    }
}
