<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Dav\Domain\Model\DavAccount;
use App\Modules\Workspace\Desk\Dav\Domain\Model\DavResource;

/**
 * DAV Client Contract Interface.
 *
 * Defines standard transport operations for CalDAV and CardDAV collections.
 *
 * @package App\Modules\Workspace\Desk\Dav\Domain\Repository
 */
interface DavClientInterface
{
    /**
     * Fetches all resources within a collection URL using PROPFIND / REPORT.
     *
     * @param DavAccount $account Authenticated user profile.
     * @param string $collectionUrl Target collection endpoint URL.
     * @param string $resourceType Content type filter (calendar or addressbook).
     * @return array<string, DavResource> Map of resource URL / UID to DavResource.
     */
    public function listResources(
        DavAccount $account,
        string $collectionUrl,
        string $resourceType
    ): array;

    /**
     * Retrieves the raw content of a specific resource.
     *
     * @param DavAccount $account Authenticated user profile.
     * @param string $resourceUrl Full URL to the remote resource.
     * @return DavResource Fetched resource object.
     */
    public function getResource(DavAccount $account, string $resourceUrl): DavResource;

    /**
     * Publishes or updates a resource via HTTP PUT.
     *
     * @param DavAccount $account Authenticated user profile.
     * @param string $resourceUrl Target resource URL.
     * @param DavResource $resource Resource payload containing body and content type.
     * @return string Updated ETag returned from server.
     */
    public function putResource(
        DavAccount $account,
        string $resourceUrl,
        DavResource $resource
    ): string;

    /**
     * Deletes a remote resource via HTTP DELETE.
     *
     * @param DavAccount $account Authenticated user profile.
     * @param string $resourceUrl Target resource URL.
     * @param string $etag Optional ETag for concurrency check.
     * @return bool True if successfully deleted or already absent.
     */
    public function deleteResource(
        DavAccount $account,
        string $resourceUrl,
        string $etag = ''
    ): bool;
}
