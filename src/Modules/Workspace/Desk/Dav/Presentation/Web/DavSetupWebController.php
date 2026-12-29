<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavAccountResolver;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavDeviceOnboardingService;
use App\Modules\Workspace\Desk\Dav\Domain\Model\DavDevice;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Config\AppleMobileConfigGenerator;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Http\ContentDispositionHeader;

/**
 * Web Controller for Mobile DAV Device Onboarding and Apple Profile Download.
 *
 * Serves the mobile landing page when scanning QR codes and downloads .mobileconfig profiles.
 */
final readonly class DavSetupWebController
{
    private const string ENCODING_UTF8 = 'UTF-8';
    private const string ERR_USER_UNAVAILABLE = 'User account was not found.';

    public function __construct(
        private DavDeviceOnboardingService $onboardingService,
        private AppleMobileConfigGenerator $configGenerator,
        private Psr17Factory $psr17Factory,
        private string $davHost = '',
        private ?DavAccountResolver $accountResolver = null,
        private ?TwigEnvironment $twig = null,
    ) {
    }

    public function withTwig(?TwigEnvironment $twig): self
    {
        return new self(
            $this->onboardingService,
            $this->configGenerator,
            $this->psr17Factory,
            $this->davHost,
            $this->accountResolver,
            $twig
        );
    }

    /**
     * Serves mobile setup landing page when scanning QR code with smartphone (read-only, zero DB write amplification).
     */
    public function setupPage(string $token): ResponseInterface
    {
        $resolved = $this->resolveAuthorizedDeviceAndEmail($token, 'Invalid or expired QR code / sync token.');
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }

        [$device, $email] = $resolved;
        $html = $this->renderSetupHtml($device->deviceName, $email, $token);

        $response = $this->psr17Factory->createResponse(200)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
        $response->getBody()->write($html);

        return $response;
    }

    /**
     * Downloads Apple .mobileconfig profile for native iOS / iPadOS / macOS configuration.
     */
    public function downloadAppleProfile(string $token): ResponseInterface
    {
        $resolved = $this->resolveAuthorizedDeviceAndEmail($token, 'Invalid or expired configuration profile.');
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }

        [$device, $email] = $resolved;
        $this->onboardingService->touchDeviceSyncIfDue($device);

        $displayName = sprintf('Ammonly (%s)', $device->deviceName);
        $host = $this->resolveDavHost();
        $xml = $host !== ''
            ? $this->configGenerator->generate($email, $displayName, $host)
            : $this->configGenerator->generate($email, $displayName);

        $response = $this->psr17Factory->createResponse(200)
            ->withHeader('Content-Type', 'application/x-apple-aspen-config; charset=utf-8')
            ->withHeader('Content-Disposition', ContentDispositionHeader::attachment('ammonly.mobileconfig'))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
        $response->getBody()->write($xml);

        return $response;
    }

    private function resolveDavHost(): string
    {
        $configured = trim($this->davHost);
        if ($configured !== '') {
            return $configured;
        }

        return $this->accountResolver?->resolveConfiguredHost() ?? '';
    }

    /**
     * @return ResponseInterface|array{0: DavDevice, 1: string}
     */
    private function resolveAuthorizedDeviceAndEmail(
        string $token,
        string $invalidTokenMessage
    ): ResponseInterface|array {
        $result = $this->onboardingService->verifyDeviceToken($token);
        if ($result['status'] === DavDeviceOnboardingService::STATUS_USER_UNAVAILABLE) {
            return $this->renderError(self::ERR_USER_UNAVAILABLE, 404);
        }
        if ($result['status'] === DavDeviceOnboardingService::STATUS_INVALID_TOKEN || $result['device'] === null) {
            return $this->renderError($invalidTokenMessage, 404);
        }

        return [$result['device'], $result['email']];
    }

    private function renderSetupHtml(string $deviceName, string $email, string $token): string
    {
        $maskedEmail = $this->maskEmailForPublicDisplay($email);
        $profileUrl = '/dav/profile/' . rawurlencode($token) . '.mobileconfig';
        $davx5Url = 'davx5://login';
        if ($this->twig !== null && $this->twig->getLoader()->exists('dav/setup.twig')) {
            return $this->twig->render('dav/setup.twig', [
                'pageTitle'    => 'Mobile Device Synchronization',
                'device_name'  => $deviceName,
                'masked_email' => $maskedEmail,
                'profile_url'  => $profileUrl,
                'davx5_url'    => $davx5Url,
            ]);
        }
        $safeName = htmlspecialchars($deviceName, ENT_QUOTES, self::ENCODING_UTF8);
        $safeEmail = htmlspecialchars($maskedEmail, ENT_QUOTES, self::ENCODING_UTF8);
        $safeProfile = htmlspecialchars($profileUrl, ENT_QUOTES, self::ENCODING_UTF8);

        return sprintf(
            '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Mobile Sync</title></head>'
            . '<body class="container-tight py-4"><h1>Ammonly Groupware</h1>'
            . '<p>Device: %s | Account: <strong>%s</strong></p>'
            . '<a href="%s">Download iOS Configuration Profile</a> '
            . '<a href="%s">Open in DAVx5 App</a></body></html>',
            $safeName,
            $safeEmail,
            $safeProfile,
            $davx5Url
        );
    }

    private function maskEmailForPublicDisplay(string $email): string
    {
        $parts = explode('@', trim($email), 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return '***';
        }
        [$local, $domain] = $parts;
        if (strlen($local) <= 2) {
            return substr($local, 0, 1) . '***@' . $domain;
        }

        return substr($local, 0, 1) . '***' . substr($local, -1) . '@' . $domain;
    }

    private function renderError(string $message, int $status): ResponseInterface
    {
        $tier = (new TierPrefixResolver())->resolveTier();
        $dashPath = $tier->baseUri() . ($tier->hasCapability('cms') ? '/account' : '/dashboard');
        if ($this->twig !== null && $this->twig->getLoader()->exists('dav/error.twig')) {
            $html = $this->twig->render('dav/error.twig', [
                'pageTitle'      => 'Error',
                'status_code'    => $status,
                'error_message'  => $message,
                'dashboard_href' => $dashPath,
            ]);
        } else {
            $safeMsg = htmlspecialchars($message, ENT_QUOTES, self::ENCODING_UTF8);
            $safeDash = htmlspecialchars($dashPath, ENT_QUOTES, self::ENCODING_UTF8);
            $html = sprintf(
                '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Error</title></head>'
                . '<body><h1>Not Found</h1><p>%s</p><a href="%s">Return to Application</a></body></html>',
                $safeMsg,
                $safeDash
            );
        }

        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Frame-Options', 'DENY');
        $response->getBody()->write($html);

        return $response;
    }
}
