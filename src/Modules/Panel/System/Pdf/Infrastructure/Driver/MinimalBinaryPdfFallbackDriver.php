<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Infrastructure\Driver;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure-PHP PDF 1.4 binary fallback renderer (`%PDF-1.4` ... `%%EOF`).
 *
 * Ensures endpoints serving `Content-Type: application/pdf` always emit a valid binary PDF
 * document with structured text pagination even when neither Gotenberg nor headless Chromium
 * is reachable in the runtime environment.
 *
 * @package App\Modules\Panel\System\Pdf\Infrastructure\Driver
 */
final class MinimalBinaryPdfFallbackDriver implements PdfRendererDriverInterface
{
    private const int LINES_PER_PAGE = 50;
    private const int WRAP_WIDTH = 92;

    private const array DIACRITIC_MAP = [
        "\u{0105}" => 'a', "\u{0107}" => 'c', "\u{0119}" => 'e', "\u{0142}" => 'l', "\u{0144}" => 'n',
        "\u{00F3}" => 'o', "\u{015B}" => 's', "\u{017A}" => 'z', "\u{017C}" => 'z',
        "\u{0104}" => 'A', "\u{0106}" => 'C', "\u{0118}" => 'E', "\u{0141}" => 'L', "\u{0143}" => 'N',
        "\u{00D3}" => 'O', "\u{015A}" => 'S', "\u{0179}" => 'Z', "\u{017B}" => 'Z',
        "\u{00E4}" => 'ae', "\u{00F6}" => 'oe', "\u{00FC}" => 'ue', "\u{00DF}" => 'ss',
        "\u{00C4}" => 'Ae', "\u{00D6}" => 'Oe', "\u{00DC}" => 'Ue',
        "\u{00E9}" => 'e', "\u{00E8}" => 'e', "\u{00EA}" => 'e', "\u{00E1}" => 'a', "\u{00E0}" => 'a',
        "\u{00FA}" => 'u', "\u{00ED}" => 'i',
        "\u{2014}" => '-', "\u{2013}" => '-', "\u{2022}" => '*', "\u{20AC}" => 'EUR', "\u{00A0}" => ' ',
    ];

    /**
     * {@inheritDoc}
     */
    public function renderPdf(string $html, array $options = []): string
    {
        $lines = $this->extractPrintableLines($html, (string) ($options['title'] ?? ''));
        $pages = array_chunk($lines !== [] ? $lines : ['Document'], self::LINES_PER_PAGE);

        return $this->assemblePdfBinary($pages);
    }

    /**
     * @return list<string>
     */
    private function extractPrintableLines(string $html, string $fallbackTitle): array
    {
        $strippedBlocks = (string) preg_replace('#<(style|script|svg)\b[^>]*>.*?</\1>#is', '', $html);
        $cellSpaced = (string) preg_replace('#</t[dh]>#i', ' | ', $strippedBlocks);
        $lineBroken = (string) preg_replace(
            '#<(?:br\s*/?|/p|/div|/tr|/li|/h[1-6]|/section|/header|/footer|/table)>#i',
            "\n",
            $cellSpaced
        );
        $plain = html_entity_decode(strip_tags($lineBroken), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $ascii = strtr($plain, self::DIACRITIC_MAP);
        $ascii = (string) preg_replace('/[^\x0A\x20-\x7E]/', '', $ascii);

        $out = [];
        if ($fallbackTitle !== '') {
            $cleanTitle = trim((string) preg_replace('/[^\x20-\x7E]/', '', strtr($fallbackTitle, self::DIACRITIC_MAP)));
            if ($cleanTitle !== '') {
                $out[] = $cleanTitle;
                $out[] = str_repeat('=', min(self::WRAP_WIDTH, strlen($cleanTitle)));
            }
        }

        $prevBlank = false;
        foreach (explode("\n", $ascii) as $rawLine) {
            $norm = trim((string) preg_replace('/[ \t]+/', ' ', $rawLine), " |\t\r");
            if ($norm === '') {
                if (!$prevBlank && $out !== []) {
                    $out[] = '';
                    $prevBlank = true;
                }
                continue;
            }
            $prevBlank = false;
            foreach (explode("\n", wordwrap($norm, self::WRAP_WIDTH, "\n", true)) as $wrapped) {
                $out[] = $wrapped;
            }
        }

        return $out;
    }

    /**
     * @param list<list<string>> $pages
     */
    private function assemblePdfBinary(array $pages): string
    {
        $pageCount = count($pages);
        $kidsRefs = [];
        for ($i = 0; $i < $pageCount; $i++) {
            $kidsRefs[] = sprintf('%d 0 R', 4 + ($i * 2));
        }

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', $kidsRefs), $pageCount),
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        foreach ($pages as $idx => $pageLines) {
            $pageObjId = 4 + ($idx * 2);
            $streamObjId = $pageObjId + 1;
            $stream = $this->buildPageContentStream($pageLines, $idx + 1, $pageCount);
            $objects[$pageObjId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] '
                . '/Resources << /Font << /F1 3 0 R >> >> /Contents %d 0 R >>',
                $streamObjId
            );
            $objects[$streamObjId] = sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($stream), $stream);
        }

        $buf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($buf);
            $buf .= sprintf("%d 0 obj\n%s\nendobj\n", $id, $body);
        }

        $xrefOffset = strlen($buf);
        $totalObjs = count($objects) + 1;
        $buf .= sprintf("xref\n0 %d\n0000000000 65535 f \n", $totalObjs);
        foreach ($offsets as $offset) {
            $buf .= sprintf("%010d 00000 n \n", $offset);
        }
        $buf .= sprintf(
            "trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n",
            $totalObjs,
            $xrefOffset
        );

        return $buf;
    }

    /**
     * @param list<string> $lines
     */
    private function buildPageContentStream(array $lines, int $pageNo, int $pageCount): string
    {
        $ops = ['BT', '/F1 9.5 Tf', '40 798 Td', '14 TL'];
        foreach ($lines as $line) {
            $ops[] = '(' . $this->escapePdfLiteral($line) . ') Tj';
            $ops[] = 'T*';
        }
        $ops[] = sprintf('(Page %d / %d) Tj', $pageNo, $pageCount);
        $ops[] = 'ET';

        return implode("\n", $ops);
    }

    private function escapePdfLiteral(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
