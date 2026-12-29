<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * DAV Account Value Object.
 *
 * Represents an authenticated user connection profile for CalDAV / CardDAV server.
 *
 * @package App\Modules\Workspace\Desk\Dav\Domain\Model
 */
final readonly class DavAccount
{
    /**
     * DavAccount constructor.
     *
     * @param int $userId Local CRM system user identifier.
     * @param string $email Full email address and DAV principal username.
     * @param string $password Mailbox password for HTTP Basic Authentication.
     * @param string $baseUrl Base DAV root endpoint URL.
     */
    public function __construct(
        public int $userId,
        public string $email,
        public string $password,
        public string $baseUrl = ''
    ) {
    }

    /**
     * Returns the user-specific CalDAV personal calendar collection URL.
     *
     * @return string Full calendar collection URI.
     */
    public function getCalendarUrl(): string
    {
        return sprintf('%s/%s/Calendar/personal/', rtrim($this->baseUrl, '/'), rawurlencode($this->email));
    }

    /**
     * Returns the user-specific CardDAV personal address book collection URL.
     *
     * @return string Full address book collection URI.
     */
    public function getAddressBookUrl(): string
    {
        return sprintf('%s/%s/Contacts/personal/', rtrim($this->baseUrl, '/'), rawurlencode($this->email));
    }
}
