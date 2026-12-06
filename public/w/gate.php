<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || define('AMMONLY_APP', true);

/**
 * Isolated Public Ingestion Gatekeeper (DMZ Gateway).
 *
 * Captures email click confirmations and external webhooks without
 * exposing internal database credentials or business domain logic.
 *
 * Safe methods never change state: GET / HEAD only verify the token and render a confirmation form, because mail
 * security scanners and link previewers prefetch every link in a message. The event is persisted and the
 * single-use replay lock is consumed on POST only.
 *
 * @package public/w
 */

if (!function_exists('renderGateError')) {
    function renderGateError(int $statusCode, string $title, string $message): never
    {
        http_response_code($statusCode);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . ' | Ammonly</title>'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<link rel="stylesheet" href="/assets/vendor/tabler/tabler.min.css"></head>'
            . '<body class="d-flex flex-column bg-body-tertiary justify-content-center align-items-center '
            . 'min-vh-100 p-3">'
            . '<div class="container container-tight"><div class="card shadow-sm border-0 text-center p-4">'
            . '<h2 class="text-danger mb-2">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h2>'
            . '<p class="text-secondary mb-0">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
            . '</div></div></body></html>';
        exit;
    }
}

if (!function_exists('renderGateConfirmationPrompt')) {
    function renderGateConfirmationPrompt(string $token): never
    {
        header('Cache-Control: no-store');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<title>Confirm Action | Ammonly</title>'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<link rel="stylesheet" href="/assets/vendor/tabler/tabler.min.css"></head>'
            . '<body class="d-flex flex-column bg-body-tertiary justify-content-center align-items-center '
            . 'min-vh-100 p-3">'
            . '<div class="container container-tight"><main class="card shadow-sm border-0 text-center p-4">'
            . '<h1 class="h3 fw-semibold mb-2">Confirm your response</h1>'
            . '<p class="text-secondary mb-3">Select the button below to record your response.</p>'
            . '<form method="post" action="/w/gate.php">'
            . '<input type="hidden" name="token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">'
            . '<button type="submit" class="btn btn-primary w-100">Confirm</button>'
            . '</form></main></div></body></html>';
        exit;
    }
}

if (!function_exists('isGateReplayConsumed')) {
    function isGateReplayConsumed(string $bufferDir, string $replayKey): bool
    {
        return is_file($bufferDir . '/consumed_' . hash('sha256', $replayKey) . '.lock');
    }
}

if (!function_exists('renderGateServiceUnavailableJson')) {
    function renderGateServiceUnavailableJson(string $errorMessage): never
    {
        http_response_code(503);
        header('Content-Type: application/json; charset=UTF-8');
        echo (string) json_encode([
            'success' => false,
            'error'   => $errorMessage,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (!function_exists('resolveGateSigningKey')) {
    function resolveGateSigningKey(string $rootDir): string
    {
        $dedicated = trim((string) (getenv('GATEKEEPER_SECRET') ?: ($_ENV['GATEKEEPER_SECRET'] ?? '')));
        if ($dedicated !== '') {
            return $dedicated;
        }
        $masterKey = '';
        foreach (['APP_KEY', 'AMMONLY_APP_KEY', 'AMMONLY_APP_SECRET'] as $envName) {
            $candidate = trim((string) (getenv($envName) ?: ($_ENV[$envName] ?? '')));
            if ($candidate !== '') {
                $masterKey = $candidate;
                break;
            }
        }
        if ($masterKey === '') {
            $securityFile = $rootDir . '/config/settings/security.php';
            if (is_file($securityFile)) {
                $secConfig = require $securityFile;
                $masterKey = is_array($secConfig) && isset($secConfig['app_key'])
                    ? trim((string) $secConfig['app_key'])
                    : '';
            }
        }

        return $masterKey !== ''
            ? bin2hex(hash_hkdf('sha256', $masterKey, 32, 'ammonly-public-gatekeeper-token-v1'))
            : '';
    }
}

if (!function_exists('writeGateEventAtomically')) {
    /**
     * @param array<string, mixed> $ingestRecord
     */
    function writeGateEventAtomically(string $bufferDir, array $ingestRecord, ?string $lockFile): bool
    {
        $encoded = json_encode($ingestRecord, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $baseName = 'event_' . sprintf('%.6f', microtime(true)) . '_' . bin2hex(random_bytes(4));
        $tmpFile = $bufferDir . '/.' . $baseName . '.tmp';
        $eventFile = $bufferDir . '/' . $baseName . '.json';
        $bytesWritten = $encoded !== false ? file_put_contents($tmpFile, $encoded, LOCK_EX) : false;
        $renamed = is_int($bytesWritten) && $bytesWritten > 0 && rename($tmpFile, $eventFile);
        if (!$renamed) {
            if (is_file($tmpFile)) {
                unlink($tmpFile);
            }
            if ($lockFile !== null && is_file($lockFile)) {
                unlink($lockFile);
            }
            return false;
        }

        return true;
    }
}

if (!function_exists('persistGateIngestEvent')) {
    /**
     * Persists the verified webhook/click event into writable `storage/runtime/ingest` atomically.
     *
     * @param array<string, mixed> $ingestRecord
     */
    function persistGateIngestEvent(string $bufferDir, array $ingestRecord, ?string $replayKey = null): int|bool
    {
        set_error_handler(static fn(): bool => true);
        try {
            $dirReady = (is_dir($bufferDir) || mkdir($bufferDir, 0770, true) || is_dir($bufferDir))
                && is_writable($bufferDir);
            $existingEvents = $dirReady ? glob($bufferDir . '/event_*.json') : false;
            if (!$dirReady || (is_array($existingEvents) && count($existingEvents) >= 5000)) {
                return false;
            }
            $expTs = isset($ingestRecord['payload']['exp']) ? (int) $ingestRecord['payload']['exp'] : (time() + 86400);
            $replayResult = acquireGateReplayLock($bufferDir, $replayKey, $expTs);
            if ($replayResult !== true) {
                return $replayResult;
            }
            $lockFile = ($replayKey !== null && $replayKey !== '')
                ? $bufferDir . '/consumed_' . hash('sha256', $replayKey) . '.lock'
                : null;

            return writeGateEventAtomically($bufferDir, $ingestRecord, $lockFile);
        } finally {
            restore_error_handler();
        }
    }
}

if (!function_exists('acquireGateReplayLock')) {
    function acquireGateReplayLock(string $bufferDir, ?string $replayKey, int $expiresAt = 0): int|bool
    {
        if ($replayKey === null || $replayKey === '') {
            return true;
        }
        $now = time();
        $locks = glob($bufferDir . '/consumed_*.lock');
        if (is_array($locks) && count($locks) > 200) {
            foreach (array_slice($locks, 0, 50) as $candidateLock) {
                $expRaw = (int) trim((string) @file_get_contents($candidateLock));
                if ($expRaw > 0 && $expRaw < $now) {
                    @unlink($candidateLock);
                }
            }
        }
        $lockFile = $bufferDir . '/consumed_' . hash('sha256', $replayKey) . '.lock';
        $lockFp = fopen($lockFile, 'x');
        if ($lockFp === false) {
            return is_file($lockFile) ? 409 : false;
        }
        $lockExp = $expiresAt > $now ? $expiresAt : ($now + 86400);
        fwrite($lockFp, (string) $lockExp);
        fclose($lockFp);

        return true;
    }
}

if (!function_exists('resolveGateClientIp')) {
    function resolveGateClientIp(array $server): string
    {
        $remoteAddr = trim((string) ($server['REMOTE_ADDR'] ?? '127.0.0.1'));
        if (filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
            return '127.0.0.1';
        }
        $resolvedIp = $remoteAddr;
        $trustedRaw = trim((string) (getenv('AMMONLY_TRUSTED_PROXIES') ?: ''));
        $trustedList = $trustedRaw !== '' ? array_filter(array_map('trim', explode(',', $trustedRaw))) : [];
        if (in_array($remoteAddr, $trustedList, true)) {
            $xff = trim((string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''));
            $firstIp = $xff !== '' ? trim(explode(',', $xff, 2)[0]) : '';
            if ($firstIp !== '' && filter_var($firstIp, FILTER_VALIDATE_IP) !== false) {
                $resolvedIp = $firstIp;
            }
        }

        return $resolvedIp;
    }
}

if (PHP_SAPI === 'cli' && defined('AMMONLY_GATE_FUNCTIONS_ONLY')) {
    return;
}

header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('X-XSS-Protection: 0');
header('Referrer-Policy: no-referrer');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
$permissionsPolicy = implode(', ', [
    'accelerometer=()', 'autoplay=()', 'camera=()', 'geolocation=()',
    'microphone=()', 'payment=()', 'usb=()',
]);
header('Permissions-Policy: ' . $permissionsPolicy);

$gateCsp = implode('; ', [
    "default-src 'self'", "style-src 'self'", "font-src 'self' data:", "img-src 'self' data:",
    "frame-ancestors 'none'", "base-uri 'self'", "form-action 'self'", "upgrade-insecure-requests",
    "report-uri /api/v1/logs/csp-violation", "report-to csp-endpoint",
]);
header('Content-Security-Policy: ' . $gateCsp);
header('Reporting-Endpoints: csp-endpoint="/api/v1/logs/csp-violation"');
header('Content-Type: text/html; charset=UTF-8');

$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($requestMethod, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    renderGateError(405, 'Method Not Allowed', 'This link accepts GET and POST requests only.');
}

$token = (string) ($_POST['token'] ?? $_GET['token'] ?? $_GET['t'] ?? '');
if ($token === '' || strlen($token) > 4096) {
    renderGateError(400, 'Missing verification token', 'The link is incomplete or invalid.');
}

$parts = explode('.', $token, 2);
if (count($parts) !== 2) {
    renderGateError(403, 'Invalid link signature', 'Cryptographic verification failed.');
}

[$encodedPayload, $signature] = $parts;
$secretKey = resolveGateSigningKey(dirname(__DIR__, 2));
if ($secretKey === '') {
    renderGateError(500, 'Configuration Error', 'Gatekeeper secret key is not configured.');
}
$expectedSignature = hash_hmac('sha256', $encodedPayload, $secretKey);
if (!hash_equals($expectedSignature, $signature)) {
    renderGateError(403, 'Authorization Error', 'Invalid link signature.');
}

$decodedJson = base64_decode(strtr($encodedPayload, '-_', '+/'), true);
$payload = $decodedJson !== false ? json_decode($decodedJson, true) : null;
if (!is_array($payload) || !isset($payload['exp']) || (int) $payload['exp'] < time()) {
    renderGateError(410, 'Link Expired', 'The action deadline has elapsed.');
}
if (array_key_exists('wid', $payload) && (!is_int($payload['wid']) || $payload['wid'] <= 0)) {
    renderGateError(400, 'Invalid Payload', 'The workflow identifier is invalid.');
}

$configuredIngestDir = trim((string) (getenv('AMMONLY_GATE_INGEST_DIR') ?: ''));
$bufferDir = $configuredIngestDir !== ''
    ? $configuredIngestDir
    : dirname(__DIR__, 2) . '/storage/runtime/ingest';

$replayId = isset($payload['nonce']) && is_string($payload['nonce']) && $payload['nonce'] !== ''
    ? $payload['nonce']
    : $encodedPayload;
if ($requestMethod !== 'POST') {
    if (isGateReplayConsumed($bufferDir, $replayId)) {
        renderGateError(409, 'Already Processed', 'This confirmation link has already been used.');
    }
    renderGateConfirmationPrompt($token);
}

$rawUa = (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown');
$safeUa = substr((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $rawUa), 0, 256);
$ingestRecord = [
    'received_at' => date('c'),
    'ip'          => resolveGateClientIp($_SERVER),
    'user_agent'  => $safeUa !== '' ? $safeUa : 'Unknown',
    'payload'     => $payload,
];
$persisted = persistGateIngestEvent($bufferDir, $ingestRecord, $replayId);
if ($persisted === 409) {
    renderGateError(409, 'Already Processed', 'This confirmation link has already been used.');
}
if ($persisted !== true) {
    renderGateServiceUnavailableJson('Webhook ingestion storage unavailable.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Event Confirmation | Ammonly</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="/assets/vendor/tabler/tabler.min.css">
</head>
<body class="d-flex flex-column bg-body-tertiary justify-content-center align-items-center min-vh-100 p-3">
    <div class="container container-tight">
        <main class="card shadow-sm border-0 text-center p-4">
            <div class="mb-3 text-success">
                <svg xmlns="http://www.w3.org/2000/svg" class="icon icon-lg" width="48" height="48"
                     viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none">
                    <path stroke="none" d="M0 0h24v24H0z" fill="none"/>
                    <path d="M5 12l5 5l10 -10" />
                </svg>
            </div>
            <h1 class="h3 fw-semibold mb-2">Thank you!</h1>
            <p class="text-secondary mb-3">
                Your response has been successfully recorded and processed by the system.
            </p>
            <div class="small text-muted">You can now safely close this browser tab.</div>
        </main>
    </div>
</body>
</html>
