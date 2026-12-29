<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Provides print CSS stylesheets passed via `css_styles` to `ChromiumDocumentAssembler`
 * so PDF Twig templates remain free of inline `<style>` tags.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\Service
 */
final readonly class CmsPdfPrintStylesheet
{
    public static function orderInvoiceCss(): string
    {
        return <<<'CSS'
.header {
    display: flex; justify-content: space-between; align-items: flex-start;
    border-bottom: 2.5px solid #0284c7; padding-bottom: 12px; margin-bottom: 18px;
}
.brand-title { font-size: 18pt; font-weight: 800; color: #0f172a; letter-spacing: -0.4px; margin: 0; }
.brand-accent { color: #0284c7; }
.brand-sub { font-size: 7.5pt; color: #64748b; text-transform: uppercase; letter-spacing: 1px; margin-top: 2px; }
.doc-title { text-align: right; }
.doc-name { font-size: 13pt; font-weight: 800; color: #0f172a; margin: 0; }
.doc-number { font-family: 'Courier New', monospace; font-size: 10.5pt; font-weight: 700; color: #0284c7; }
.doc-meta { font-size: 8pt; color: #64748b; margin-top: 4px; }
.parties { width: 100%; margin-bottom: 18px; }
.party-box {
    width: 48%; vertical-align: top; background: #f8fafc;
    border: 1px solid #cbd5e1; border-radius: 6px; padding: 10px 12px;
}
.party-gap { width: 4%; }
.party-label {
    font-size: 7pt; text-transform: uppercase; color: #0284c7;
    font-weight: 700; margin-bottom: 4px; letter-spacing: 0.6px;
}
.party-name { font-size: 9.5pt; font-weight: 700; color: #0f172a; margin-bottom: 4px; }
.party-details { font-size: 8.5pt; color: #334155; line-height: 1.38; }
.items-table { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
.items-table th {
    background: #0f172a; color: #f8fafc; font-size: 7.5pt; font-weight: 700;
    text-align: left; padding: 7px 8px; text-transform: uppercase; letter-spacing: 0.4px;
}
.items-table td { padding: 7px 8px; border-bottom: 1px solid #e2e8f0; font-size: 8.5pt; color: #1e293b; }
.items-table .num { text-align: right; white-space: nowrap; }
.sku-note { font-size: 7.5pt; color: #64748b; }
.summary-wrap { width: 100%; margin-top: 10px; }
.tax-table { width: 54%; border-collapse: collapse; float: left; }
.tax-table th, .tax-table td { padding: 5px 8px; border: 1px solid #cbd5e1; font-size: 8pt; }
.tax-table th { background: #f1f5f9; font-weight: 700; text-align: right; }
.tax-table .left { text-align: left; }
.totals-box {
    width: 41%; float: right; background: #f8fafc; border: 1.5px solid #0284c7;
    border-radius: 6px; padding: 10px 12px; text-align: right;
}
.total-due-label { font-size: 8.5pt; font-weight: 700; color: #475569; }
.total-due-val { font-size: 14.5pt; font-weight: 800; color: #0284c7; margin-top: 2px; }
.total-vat-sub { font-size: 8pt; color: #64748b; margin-top: 4px; }
.legal-badge {
    clear: both; margin-top: 18px; background: #f0f9ff; border-left: 4px solid #0284c7;
    padding: 8px 12px; font-size: 8.5pt; color: #0369a1; font-weight: 600;
}
.payment-info {
    clear: both; margin-top: 16px; font-size: 8.5pt; color: #475569;
    border-top: 1px dashed #cbd5e1; padding-top: 10px;
}
CSS;
    }

    public static function returnStatementCss(): string
    {
        return <<<'CSS'
.header {
    display: flex; justify-content: space-between; border-bottom: 2.5px solid #0284c7;
    padding-bottom: 12px; margin-bottom: 22px;
}
.dept-sub { font-size: 8.5pt; color: #64748b; }
.company-info { font-size: 8.5pt; color: #475569; text-align: right; }
.doc-title {
    text-align: center; font-size: 15pt; font-weight: 800;
    text-transform: uppercase; margin: 18px 0 6px 0; color: #0f172a;
}
.doc-subtitle { text-align: center; font-size: 9.5pt; color: #64748b; margin-bottom: 22px; }
.section-box {
    background: #f8fafc; border: 1px solid #cbd5e1;
    border-radius: 6px; padding: 12px 16px; margin-bottom: 18px;
}
.section-title {
    font-size: 9pt; font-weight: 700; text-transform: uppercase; color: #0284c7;
    margin-bottom: 8px; border-bottom: 1px solid #e2e8f0; padding-bottom: 4px; letter-spacing: 0.4px;
}
.declaration-text { text-align: justify; margin: 14px 0; }
table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 9.5pt; }
th, td { border: 1px solid #cbd5e1; padding: 8px 10px; text-align: left; }
th { background: #0f172a; color: #f8fafc; font-weight: 700; font-size: 8.5pt; text-transform: uppercase; }
.text-end { text-align: right; }
.text-center { text-align: center; }
.total-label { font-weight: 700; }
.total-val { font-weight: 800; font-size: 11pt; color: #0284c7; }
.iban-code { font-family: 'Courier New', monospace; font-size: 10.5pt; letter-spacing: 0.8px; }
.footer-signatures { display: flex; justify-content: space-between; margin-top: 56px; }
.signature-box {
    width: 45%; border-top: 1px dashed #64748b; text-align: center;
    padding-top: 8px; font-size: 8.5pt; color: #64748b;
}
CSS;
    }
}
