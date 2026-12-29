<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Service\TemplateCompilerService;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfMetadataLookupRepository;
use Exception;
use PDO;

/**
 * Standardized Generator for PDF and Document Download Filenames.
 *
 * Honors `#60 pdf_templates.filename_pattern` token interpolation, `#10 system_fields` (`is_title = 1`),
 * and declarative `config/pdf/defaults.php` field resolution rules.
 */
final readonly class PdfFilenameGenerator
{
    private const string DATE_FORMAT = 'Y-m-d';
    private const string FILE_EXTENSION = '.pdf';

    /**
     * Generates a sanitized, human-readable filename for document PDF exports.
     *
     * @param array<string, mixed> $recordData
     */
    public function generate(
        string $moduleName,
        int $recordId,
        array $recordData = [],
        ?string $filenamePattern = null,
        ?PDO $pdo = null,
        ?string $tablePrefix = null
    ): string {
        $metadataRepo = new SqlPdfMetadataLookupRepository($pdo, $tablePrefix);
        $datePart = $this->resolveDatePart($recordData);
        $counterpartyPart = $this->resolveCounterpartyPart($recordData);
        $subjectPart = $this->resolveSubjectPart($moduleName, $recordId, $recordData, $metadataRepo);

        $rawFilename = $this->renderCustomPattern(
            $filenamePattern,
            $moduleName,
            $recordId,
            $recordData,
            $datePart,
            $counterpartyPart,
            $subjectPart
        );
        if ($rawFilename === '') {
            $parts = array_filter(
                [$datePart, $counterpartyPart, $subjectPart],
                static fn(string $p): bool => $p !== ''
            );
            $rawFilename = implode(' - ', $parts);
        }

        $cleanFilename = $this->sanitizeFilename($rawFilename);
        if ($cleanFilename === '') {
            $cleanFilename = $moduleName . '_' . $recordId;
        }
        if (!str_ends_with(strtolower($cleanFilename), self::FILE_EXTENSION)) {
            $cleanFilename .= self::FILE_EXTENSION;
        }

        return $cleanFilename;
    }

    /** @param array<string, mixed> $recordData */
    private function renderCustomPattern(
        ?string $filenamePattern,
        string $moduleName,
        int $recordId,
        array $recordData,
        string $datePart,
        string $counterpartyPart,
        string $subjectPart
    ): string {
        $pattern = trim((string) ($filenamePattern ?? ''));
        $legacyPatterns = SqlPdfMetadataLookupRepository::getDefaultFieldList('legacy_placeholder_patterns');
        if ($pattern === '' || in_array($pattern, $legacyPatterns, true)) {
            return '';
        }

        try {
            $rendered = (new TemplateCompilerService())->render($pattern, [
                'record'       => $recordData + ['id' => $recordData['id'] ?? $recordId],
                'date'         => $datePart,
                'counterparty' => $counterpartyPart,
                'subject'      => $subjectPart,
                'module'       => $moduleName,
                'record_id'    => $recordId,
            ]);

            return trim($rendered);
        } catch (Exception $e) {
            error_log('[PdfFilenameGenerator] filename_pattern compilation failed: ' . $e->getMessage());

            return '';
        }
    }

    /** @param array<string, mixed> $recordData */
    private function resolveDatePart(array $recordData): string
    {
        foreach (SqlPdfMetadataLookupRepository::getDefaultFieldList('date_fields') as $fieldKey) {
            $rawDate = trim((string) ($recordData[$fieldKey] ?? ''));
            if ($rawDate !== '') {
                $ts = strtotime($rawDate);
                if ($ts !== false) {
                    return date(self::DATE_FORMAT, $ts);
                }
            }
        }

        return date(self::DATE_FORMAT);
    }

    /** @param array<string, mixed> $recordData */
    private function resolveCounterpartyPart(array $recordData): string
    {
        foreach (SqlPdfMetadataLookupRepository::getDefaultFieldList('counterparty_fields') as $fieldKey) {
            $trimmed = trim((string) ($recordData[$fieldKey] ?? ''));
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return '';
    }

    /** @param array<string, mixed> $recordData */
    private function resolveSubjectPart(
        string $moduleName,
        int $recordId,
        array $recordData,
        SqlPdfMetadataLookupRepository $metadataRepo
    ): string {
        $candidates = array_values(array_unique(array_merge(
            $metadataRepo->findModuleTitleFields($moduleName),
            SqlPdfMetadataLookupRepository::getDefaultFieldList('subject_fields')
        )));

        foreach ($candidates as $fieldKey) {
            $trimmed = trim((string) ($recordData[$fieldKey] ?? ''));
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return ucfirst($moduleName) . ' #' . $recordId;
    }

    private function sanitizeFilename(string $filename): string
    {
        $cleaned = preg_replace('~[\\\\/:*?"<>|\r\n\t]+~', ' ', $filename);
        $cleaned = preg_replace('~\s+~', ' ', (string) $cleaned);

        return trim((string) $cleaned, " \t\n\r\0\x0B-.");
    }
}
