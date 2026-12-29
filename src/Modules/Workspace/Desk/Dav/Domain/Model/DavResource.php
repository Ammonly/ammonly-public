<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * DAV Resource Entity / Value Object.
 *
 * Encapsulates an iCalendar (.ics) or vCard (.vcf) payload with standard RFC metadata.
 *
 * @package App\Modules\Workspace\Desk\Dav\Domain\Model
 */
final readonly class DavResource
{
    /**
     * DavResource constructor.
     *
     * @param string $uid Unique identifier (RFC 5545 UID or RFC 6350 UID).
     * @param string $etag HTTP entity tag for concurrency control.
     * @param string $content Raw text body (.ics or .vcf format).
     * @param string $contentType MIME type header (text/calendar or text/vcard).
     * @param string $url Relative or absolute resource URI path.
     */
    public function __construct(
        public string $uid,
        public string $etag,
        public string $content,
        public string $contentType,
        public string $url = ''
    ) {
    }
}
