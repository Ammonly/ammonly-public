<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Pdf\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Universal PDF Rendering Engine Driver Contract.
 *
 * @package App\Core\Pdf\Contract
 */
interface PdfRendererDriverInterface
{
    /**
     * Renders HTML content into a binary PDF document string.
     *
     * @param string $html Composed HTML markup.
     * @param array<string, mixed> $options Rendering configuration options (format, orientation, margins).
     * @return string Binary PDF document string.
     */
    public function renderPdf(string $html, array $options = []): string;
}
