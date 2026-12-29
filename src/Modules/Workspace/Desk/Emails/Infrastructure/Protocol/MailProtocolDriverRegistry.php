<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Exchange\ExchangeProtocolDriver;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\ImapProtocolDriver;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Jmap\JmapProtocolDriver;
use InvalidArgumentException;

/**
 * Mail Protocol Driver Registry.
 *
 * Dispatches protocol driver instances based on mailbox configuration type.
 *
 * @package App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol
 */
final class MailProtocolDriverRegistry implements MailProtocolDriverRegistryInterface
{
    /** @var array<string, MailProtocolDriverInterface> */
    private array $drivers = [];

    /**
     * MailProtocolDriverRegistry constructor.
     *
     * @param array<string, MailProtocolDriverInterface> $initialDrivers Optional driver map.
     */
    public function __construct(array $initialDrivers = [])
    {
        foreach ($initialDrivers as $protocol => $driver) {
            $this->registerDriver($protocol, $driver);
        }

        if (!isset($this->drivers['imap'])) {
            $this->registerDriver('imap', new ImapProtocolDriver());
        }
        if (!isset($this->drivers['jmap'])) {
            $this->registerDriver('jmap', new JmapProtocolDriver());
        }
        if (!isset($this->drivers['exchange'])) {
            $this->registerDriver('exchange', new ExchangeProtocolDriver());
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getDriver(string $protocolType): MailProtocolDriverInterface
    {
        $key = strtolower(trim($protocolType));
        if (!isset($this->drivers[$key])) {
            throw new InvalidArgumentException(sprintf('Unsupported mail protocol driver: "%s".', $protocolType));
        }

        return clone $this->drivers[$key];
    }

    /**
     * {@inheritdoc}
     */
    public function supports(string $protocolType): bool
    {
        $key = strtolower(trim($protocolType));
        return isset($this->drivers[$key]);
    }

    /**
     * {@inheritdoc}
     */
    public function registerDriver(string $protocolType, MailProtocolDriverInterface $driver): void
    {
        $this->drivers[strtolower(trim($protocolType))] = $driver;
    }
}
