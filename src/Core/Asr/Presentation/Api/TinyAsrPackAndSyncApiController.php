<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Asr\Application\DTO\TinyAsrSystemSyncPackDto;
use App\Core\Asr\Application\Service\TinyAsrManagementService;
use App\Core\Asr\Domain\Catalog\TinyAsrPackCatalog;
use App\Core\Asr\Domain\Exception\TinyAsrException;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Pure Presentation REST API controller for:
 * 1. System-Plane `Panel -> Tier` S2S pack & config receiver (`POST /api/v1/system/asr/sync-pack`),
 * 2. Same-origin sandboxed runtime model download (`GET /api/v1/guest/asr/packs/{fileName}`).
 *
 * @package App\Core\Asr\Presentation\Api
 */
final readonly class TinyAsrPackAndSyncApiController
{
    use ApiResponseTrait;

    public function __construct(
        private TinyAsrManagementService $service,
        private ResponseFactoryInterface $factory,
        private ?SessionInterface $session = null,
        private RequestValidationService $validator = new RequestValidationService(),
    ) {
    }

    public function receiveSystemSync(ServerRequestInterface $req): ResponseInterface
    {
        $validation = $this->validator->validateRequest($req, TinyAsrSystemSyncPackDto::class);
        if (!$validation->isValid() || !$validation->getDto() instanceof TinyAsrSystemSyncPackDto) {
            return $this->buildJsonResponse($this->factory, [
                'success' => false,
                'error'   => 'Validation failed.',
                'errors'  => $validation->getErrors(),
            ], 422);
        }
        /** @var TinyAsrSystemSyncPackDto $dto */
        $dto = $validation->getDto();
        $localTier = $this->resolveLocalTier($req);

        try {
            $result = $this->service->handleSystemSync($localTier, $dto);

            return $this->buildJsonResponse($this->factory, ['success' => true, 'data' => $result]);
        } catch (TinyAsrException $e) {
            return $this->buildJsonResponse($this->factory, [
                'success'    => false,
                'error'      => $e->getMessage(),
                'error_code' => $e->errorCode,
            ], $e->httpStatus);
        }
    }

    public function serveRuntimePack(ServerRequestInterface $req, string $fileName): ResponseInterface
    {
        $localTier = $this->resolveLocalTier($req);
        $isBackofficeUser = (int) ($this->session?->get('user_id') ?? 0) > 0;
        $isCmsCustomer = (int) ($this->session?->get('cms_customer_id') ?? 0) > 0;

        try {
            $path = $this->service->resolveRuntimePackForDownload(
                $localTier,
                $fileName,
                $isBackofficeUser,
                $isCmsCustomer,
            );
        } catch (TinyAsrException $e) {
            return $this->buildJsonResponse($this->factory, [
                'success'    => false,
                'error'      => $e->getMessage(),
                'error_code' => $e->errorCode,
            ], $e->httpStatus);
        }

        $meta = TinyAsrPackCatalog::findPack($fileName);
        $etag = '"' . ($meta['sha256'] ?? sha1_file($path)) . '"';
        $ifNoneMatch = trim($req->getHeaderLine('If-None-Match'));
        if ($ifNoneMatch !== '' && hash_equals($etag, $ifNoneMatch)) {
            return $this->applySandboxedDownloadHeaders(
                $this->factory->createResponse(304)->withHeader('ETag', $etag)
            );
        }

        return $this->streamPackFileResponse($path, $etag);
    }

    private function streamPackFileResponse(string $path, string $etag): ResponseInterface
    {
        $fp = fopen($path, 'rb');
        if (!is_resource($fp)) {
            return $this->buildJsonResponse($this->factory, [
                'success' => false,
                'error'   => 'Unable to read ASR pack stream.',
            ], 500);
        }

        $response = $this->factory->createResponse(200)
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Length', (string) filesize($path))
            ->withHeader('Cache-Control', 'private, max-age=31536000, immutable')
            ->withHeader('ETag', $etag)
            ->withBody(Stream::create($fp));

        return $this->applySandboxedDownloadHeaders($response);
    }

    private function applySandboxedDownloadHeaders(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    private function resolveLocalTier(ServerRequestInterface $req): AppTier
    {
        $attrTier = $req->getAttribute('active_tier');
        if ($attrTier instanceof AppTier) {
            return $attrTier;
        }
        if (is_string($attrTier) && $attrTier !== '') {
            $parsed = AppTier::tryFromProfile($attrTier);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return (new TierPrefixResolver())->resolveTier($req->getUri()->getPath());
    }
}
