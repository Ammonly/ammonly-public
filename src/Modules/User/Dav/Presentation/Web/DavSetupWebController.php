<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dav\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Dav\Application\Service\DavAccountResolver;
use App\Modules\Dav\Domain\Model\DavDevice;
use App\Modules\Dav\Domain\Repository\DavDeviceRepositoryInterface;
use App\Modules\Dav\Infrastructure\Config\AppleMobileConfigGenerator;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use BackedEnum;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Yiisoft\Http\ContentDispositionHeader;

/**
 * Web Controller for Mobile DAV Device Onboarding and Apple Profile Download.
 *
 * Serves the mobile landing page when scanning QR codes and downloads .mobileconfig profiles.
 */
final readonly class DavSetupWebController
{
    private const int TOUCH_SYNC_DEBOUNCE_SECONDS = 300;
    private const string ENCODING_UTF8 = 'UTF-8';
    private const string ERR_USER_UNAVAILABLE = 'User account was not found.';

    public function __construct(
        private DavDeviceRepositoryInterface $deviceRepo,
        private UserRepositoryInterface $userRepo,
        private AppleMobileConfigGenerator $configGenerator,
        private Psr17Factory $psr17Factory,
        private string $davHost = '',
        private ?DavAccountResolver $accountResolver = null,
    ) {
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
        if ($this->shouldTouchDeviceSync($device)) {
            $this->deviceRepo->touchSync($device->id);
        }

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
        $device = $token !== '' ? $this->deviceRepo->findByToken($token) : null;
        if ($device === null || !$device->isActive || !hash_equals($device->syncToken, $token)) {
            return $this->renderError($invalidTokenMessage, 404);
        }

        $user = $this->userRepo->findById($device->userId);
        if ($user === null || !$this->isUserActiveForDav($user)) {
            return $this->renderError(self::ERR_USER_UNAVAILABLE, 404);
        }

        return [$device, $user->getEmail()];
    }

    private function shouldTouchDeviceSync(DavDevice $device): bool
    {
        if ($device->lastSyncAt === null) {
            return true;
        }

        return (time() - $device->lastSyncAt->getTimestamp()) >= self::TOUCH_SYNC_DEBOUNCE_SECONDS;
    }

    private function isUserActiveForDav(object $user): bool
    {
        if (method_exists($user, 'isAiAgent') && $user->isAiAgent()) {
            return false;
        }
        $status = method_exists($user, 'getStatus')
            ? strtolower(trim((string) $user->getStatus()))
            : '';
        if ($status !== '' && $status !== 'active') {
            return false;
        }

        return $this->isEntitySpecialAccessAvailable($user, $status);
    }

    private function isEntitySpecialAccessAvailable(object $user, string $status): bool
    {
        unset($status);
        if (method_exists($user, 'getSpecialAccess')) {
            $raw = $user->getSpecialAccess();
            $access = $raw instanceof BackedEnum ? (int) $raw->value : (int) $raw;
            return $access === 1;
        }
        if (property_exists($user, 'specialAccess')) {
            $raw = $user->specialAccess;
            $access = $raw instanceof BackedEnum ? (int) $raw->value : (int) $raw;
            return $access === 1;
        }

        return false;
    }

    private function renderSetupHtml(string $deviceName, string $email, string $token): string
    {
        $safeName = htmlspecialchars($deviceName, ENT_QUOTES, self::ENCODING_UTF8);
        $maskedEmail = $this->maskEmailForPublicDisplay($email);
        $safeEmail = htmlspecialchars($maskedEmail, ENT_QUOTES, self::ENCODING_UTF8);
        $safeToken = htmlspecialchars($token, ENT_QUOTES, self::ENCODING_UTF8);

        $profileUrl = '/dav/profile/' . $safeToken . '.mobileconfig';
        $davx5Url = 'davx5://login';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mobile Device Synchronization - Ammonly</title>
    <link rel="stylesheet" href="/assets/vendor/tabler/tabler.min.css">
    <link rel="stylesheet" href="/assets/vendor/bootstrap-icons/bootstrap-icons.min.css">
</head>
<body class="bg-dark text-white min-vh-100 d-flex flex-column justify-content-center py-4">
    <div class="container-tight px-3">
        <div class="text-center mb-4">
            <span class="avatar avatar-lg rounded-circle bg-primary-lt text-primary shadow mb-3">
                <i class="bi bi-phone-fill fs-1"></i>
            </span>
            <h1 class="h2 mb-1">Ammonly Groupware</h1>
            <p class="text-secondary mb-0">Calendar and Contacts Synchronization</p>
        </div>

        <div class="card card-stacked shadow-sm bg-dark-subtle border-secondary mb-3">
            <div class="card-body">
                <h3 class="card-title text-white mb-2">
                    <i class="bi bi-check2-circle text-success me-1"></i> Device: {$safeName}
                </h3>
                <p class="text-secondary small mb-3">Account: <strong>{$safeEmail}</strong></p>

                <div class="mb-4 p-3 rounded bg-dark border border-secondary">
                    <div class="d-flex align-items-center mb-2">
                        <i class="bi bi-apple fs-2 text-white me-2"></i>
                        <div>
                            <h4 class="mb-0 text-white">Apple iPhone / iPad</h4>
                            <small class="text-secondary">Automatic configuration profile</small>
                        </div>
                    </div>
                    <a href="{$profileUrl}" class="btn btn-primary w-100 mb-2">
                        <i class="bi bi-download me-1"></i> Download iOS Configuration Profile
                    </a>
                    <ol class="small text-secondary ps-3 mb-0">
                        <li>Click the button above and select <strong>Allow</strong>.</li>
                        <li>Go to: <em>Settings &gt; Profile Downloaded &gt; Install</em>.</li>
                        <li>Enter your device passcode and mail account password.</li>
                    </ol>
                </div>

                <div class="p-3 rounded bg-dark border border-secondary">
                    <div class="d-flex align-items-center mb-2">
                        <i class="bi bi-android2 fs-2 text-success me-2"></i>
                        <div>
                            <h4 class="mb-0 text-white">Android Smartphone</h4>
                            <small class="text-secondary">DAVx⁵ or Exchange ActiveSync</small>
                        </div>
                    </div>
                    <a href="{$davx5Url}" class="btn btn-outline-success w-100 mb-2">
                        <i class="bi bi-box-arrow-up-right me-1"></i> Open in DAVx⁵ App
                    </a>
                    <p class="small text-secondary mb-0">
                        Or add an <strong>Exchange</strong> account in Gmail / Mail app using login:
                        <code>{$safeEmail}</code>.
                    </p>
                </div>
            </div>
        </div>

        <div class="text-center text-secondary small">
            &copy; 2026 Ammonly CRM. Secure SSL/TLS encrypted transmission.
        </div>
    </div>
</body>
</html>
HTML;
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
        $safeMsg = htmlspecialchars($message, ENT_QUOTES, self::ENCODING_UTF8);
        $tier = (new TierPrefixResolver())->resolveTier();
        $dashPath = $tier->baseUri() . ($tier->isShop() ? '/account' : '/dashboard');
        $safeDashHref = htmlspecialchars($dashPath, ENT_QUOTES, self::ENCODING_UTF8);
        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Error - Ammonly</title>
    <link rel="stylesheet" href="/assets/vendor/tabler/tabler.min.css">
</head>
<body class="bg-dark text-white min-vh-100 d-flex flex-column justify-content-center py-4">
    <div class="container-tight px-3 text-center">
        <h1 class="text-danger mb-2">Not Found</h1>
        <p class="text-secondary">{$safeMsg}</p>
        <a href="{$safeDashHref}" class="btn btn-secondary">Return to Application</a>
    </div>
</body>
</html>
HTML;

        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Frame-Options', 'DENY');
        $response->getBody()->write($html);

        return $response;
    }
}
