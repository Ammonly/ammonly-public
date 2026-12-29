<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Protocol Driver Registry Contract.
 *
 * Resolves appropriate mail protocol driver instance by protocol key ('imap', 'jmap', 'exchange').
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Contract
 */
interface MailProtocolDriverRegistryInterface
{
    /**
     * Resolves driver instance for given protocol code.
     *
     * @param string $protocolType Protocol type ('imap', 'jmap', 'exchange').
     * @return MailProtocolDriverInterface Driver instance.
     */
    public function getDriver(string $protocolType): MailProtocolDriverInterface;

    /**
     * Checks if driver is registered for protocol.
     *
     * @param string $protocolType Protocol type.
     * @return bool True if supported.
     */
    public function supports(string $protocolType): bool;

    /**
     * Registers a driver instance for protocol.
     *
     * @param string                     $protocolType Protocol type.
     * @param MailProtocolDriverInterface $driver       Driver instance.
     */
    public function registerDriver(string $protocolType, MailProtocolDriverInterface $driver): void;
}
