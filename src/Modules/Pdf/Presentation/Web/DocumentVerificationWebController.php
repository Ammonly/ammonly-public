<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Pdf\Domain\Repository\DocumentVerificationRepositoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Web Controller for Public Digital Document Verification (/verify/{hash}).
 *
 * Checks document authenticity against cryptographic SHA-256 hash stored
 * in the database and renders verification certificate details.
 *
 * @package App\Modules\Pdf\Presentation\Web
 */
final readonly class DocumentVerificationWebController
{
    /**
     * DocumentVerificationWebController constructor.
     *
     * @param ResponseFactoryInterface                        $responseFactory        PSR-17 response factory.
     * @param TwigEnvironment|null                            $twig                   Twig template engine.
     * @param DocumentVerificationRepositoryInterface|null    $verificationRepository Verification repository.
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?TwigEnvironment $twig = null,
        private ?DocumentVerificationRepositoryInterface $verificationRepository = null,
    ) {
    }

    /**
     * Handles public document verification requests: GET /verify/{hash}
     *
     * @param string $hash Document verification hash.
     * @return ResponseInterface Rendered verification certificate page.
     */
    public function verify(string $hash): ResponseInterface
    {
        $cleanHash = trim((string) preg_replace('/[^0-9a-fA-F]/', '', $hash));
        $verificationData = $this->lookupVerification($cleanHash);

        $context = [
            'hash'         => $cleanHash,
            'is_valid'     => $verificationData !== null,
            'verification' => $verificationData,
            'verified_at'  => date('Y-m-d H:i:s'),
            'app_name'     => RuntimeSettingResolver::getString('app_name', null, null, 'Ammonly'),
        ];

        if ($this->twig !== null) {
            try {
                $html = $this->twig->render('modules/pdf_templates/verify.twig', $context);
            } catch (\Exception $e) {
                error_log('Failed to render Twig document verification template: ' . $e->getMessage());
                $html = $this->renderFallbackHtml($context);
            }
        } else {
            $html = $this->renderFallbackHtml($context);
        }

        $statusCode = $verificationData !== null ? 200 : 404;
        $response = $this->responseFactory->createResponse($statusCode)
            ->withHeader('Content-Type', 'text/html; charset=UTF-8')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');

        $response->getBody()->write($html);

        return $response;
    }

    /**
     * Queries repository for verification record and updates audit counters.
     *
     * @param string $hash Sanitized document verification hash.
     * @return array<string, mixed>|null Verification record dictionary or null.
     */
    private function lookupVerification(string $hash): ?array
    {
        if ($hash === '' || $this->verificationRepository === null) {
            return null;
        }

        return $this->verificationRepository->findByHashAndTouch($hash);
    }

    /**
     * Fallback standalone HTML template if Twig view is unavailable.
     *
     * @param array<string, mixed> $context Verification context data.
     * @return string Standalone HTML document.
     */
    private function renderFallbackHtml(array $context): string
    {
        $isValid = (bool) $context['is_valid'];
        $hash = htmlspecialchars((string) $context['hash'], ENT_QUOTES, 'UTF-8');
        $statusClass = $isValid ? 'text-success' : 'text-danger';
        $statusTitle = $isValid ? 'Authentic Document' : 'Unverified Document';
        $statusIcon = $isValid ? '&#10004;' : '&#10008;';

        $detailsHtml = '';
        if ($isValid && isset($context['verification']) && is_array($context['verification'])) {
            $v = $context['verification'];
            $filename = htmlspecialchars((string) ($v['filename'] ?? ''), ENT_QUOTES, 'UTF-8');
            $module = htmlspecialchars((string) ($v['module_name'] ?? ''), ENT_QUOTES, 'UTF-8');
            $recId = (int) ($v['record_id'] ?? 0);
            $sha256 = htmlspecialchars((string) ($v['checksum_sha256'] ?? ''), ENT_QUOTES, 'UTF-8');
            $created = htmlspecialchars((string) ($v['created_at'] ?? ''), ENT_QUOTES, 'UTF-8');

            $detailsHtml = <<<HTML
            <table class="table table-bordered mt-3 text-start">
                <tr><th>File:</th><td>{$filename}</td></tr>
                <tr><th>Source Module:</th><td>{$module} (ID: {$recId})</td></tr>
                <tr><th>SHA-256 Checksum:</th><td><code class="text-break">{$sha256}</code></td></tr>
                <tr><th>Generated:</th><td>{$created}</td></tr>
            </table>
            HTML;
        }

        return <<<HTML
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Document Authenticity Certificate</title>
            <link rel="stylesheet" href="/assets/css/tabler.min.css">
        </head>
        <body class="d-flex flex-column bg-light py-5">
            <div class="container container-tight my-auto">
                <div class="card card-md text-center p-4 shadow-sm">
                    <div class="display-3 {$statusClass} mb-2">{$statusIcon}</div>
                    <h2 class="card-title {$statusClass} mb-1">{$statusTitle}</h2>
                    <p class="text-muted">Unique Identifier: <code>{$hash}</code></p>
                    {$detailsHtml}
                    <div class="mt-4">
                        <a href="/" class="btn btn-outline-secondary">Return to Home Page</a>
                    </div>
                </div>
            </div>
        </body>
        </html>
        HTML;
    }
}
