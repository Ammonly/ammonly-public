<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Pdf\Infrastructure\Driver\ChromiumRendererDriver;
use App\Modules\Pdf\Infrastructure\Driver\MinimalBinaryPdfFallbackDriver;
use App\Modules\Pdf\Infrastructure\Driver\PdfRendererDriverInterface;
use App\Modules\Shop\Customer\Domain\Exception\ShopAftersalesException;
use Twig\Environment as TwigEnvironment;

/**
 * Service generating PDF withdrawal statements (withdrawal statement form) for 14-day returns.
 *
 * @package App\Modules\Shop\Customer\Application\Service
 */
final readonly class ShopReturnPdfService
{
    private PdfRendererDriverInterface $driver;

    public function __construct(
        private ShopReturnService $returnService,
        private TwigEnvironment $twig,
        ?PdfRendererDriverInterface $driver = null
    ) {
        $this->driver = $driver ?? new ChromiumRendererDriver(new MinimalBinaryPdfFallbackDriver());
    }

    /**
     * Generates statutory contract withdrawal PDF document.
     *
     * @param int $returnId Target return record ID.
     * @param int $customerId Authenticated customer ID for anti-IDOR verification.
     * @return array{filename: string, content: string}
     * @throws ShopAftersalesException
     */
    public function generateReturnPdf(int $returnId, int $customerId): array
    {
        $returnData = $this->returnService->getReturnDetails($returnId, $customerId);
        if ($returnData === null) {
            throw new ShopAftersalesException('Return request not found or insufficient permissions.');
        }

        $html = $this->twig->render('shop/pdf/return_statement.twig', [
            'return_data' => $returnData,
        ]);

        $pdfBinary = $this->driver->renderPdf($html, [
            'paper'             => 'A4',
            'orientation'       => 'portrait',
            'marginTop'         => '15mm',
            'marginBottom'      => '15mm',
            'marginLeft'        => '15mm',
            'marginRight'       => '15mm',
            'preferCssPageSize' => true,
            'css_styles'        => ShopPdfPrintStylesheet::returnStatementCss(),
        ]);

        $filename = sprintf('Oswiadczenie_zwrotu_%s.pdf', $returnData['return_number']);

        return [
            'filename' => $filename,
            'content'  => $pdfBinary,
        ];
    }

    /**
     * Generates a durable-medium PDF withdrawal confirmation for a verified return data payload.
     *
     * @param array<string, mixed> $returnData
     * @return array{filename: string, content: string}
     */
    public function renderFromReturnData(array $returnData): array
    {
        $html = $this->twig->render('shop/pdf/return_statement.twig', [
            'return_data' => $returnData,
        ]);

        $pdfBinary = $this->driver->renderPdf($html, [
            'paper'             => 'A4',
            'orientation'       => 'portrait',
            'marginTop'         => '15mm',
            'marginBottom'      => '15mm',
            'marginLeft'        => '15mm',
            'marginRight'       => '15mm',
            'preferCssPageSize' => true,
            'css_styles'        => ShopPdfPrintStylesheet::returnStatementCss(),
        ]);

        return [
            'filename' => sprintf('Oswiadczenie_zwrotu_%s.pdf', (string) ($returnData['return_number'] ?? 'RET')),
            'content'  => $pdfBinary,
        ];
    }
}
