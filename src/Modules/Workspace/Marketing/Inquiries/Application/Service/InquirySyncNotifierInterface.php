<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Inquiries\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Optional callback port notifying Shop sync subsystem when a CRM Inquiry reply or FAQ state changes.
 */
interface InquirySyncNotifierInterface
{
    public function notifyInquiryUpdated(int $crmInquiryId, ?int $crmMessageId = null): void;
}
