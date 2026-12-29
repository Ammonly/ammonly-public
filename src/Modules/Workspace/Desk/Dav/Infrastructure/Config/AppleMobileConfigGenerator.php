<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Infrastructure\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Closure;

/**
 * Apple Mobile Configuration (.mobileconfig) Profile Generator.
 *
 * Generates an XML plist configuration profile for Apple iOS, iPadOS, and macOS
 * containing native CalDAV and CardDAV account definitions.
 *
 * @package App\Modules\Workspace\Desk\Dav\Infrastructure\Config
 */
final readonly class AppleMobileConfigGenerator
{
    private const string DEFAULT_HOST = '';
    private const int DEFAULT_PORT = 443;
    private const string ENCODING_UTF8 = 'UTF-8';
    private const string KEY_CALDAV_DESC = 'dav.apple_caldav_description';
    private const string KEY_CARDDAV_DESC = 'dav.apple_carddav_description';
    private const string DEFAULT_CALDAV_DESC = 'Ammonly Calendar';
    private const string DEFAULT_CARDDAV_DESC = 'Ammonly Contacts';

    /**
     * @param (Closure(string, string): string)|null $translator Optional translator `(key, default) => label`.
     */
    public function __construct(
        private ?Closure $translator = null,
    ) {
    }

    /**
     * Generates standard Apple .mobileconfig XML profile string.
     */
    public function generate(
        string $userEmail,
        string $displayName = 'Ammonly Groupware',
        string $host = self::DEFAULT_HOST,
        int $port = self::DEFAULT_PORT
    ): string {
        $profileUuid = $this->generateUuid();
        $caldavUuid = $this->generateUuid();
        $carddavUuid = $this->generateUuid();

        $safeEmail = htmlspecialchars($userEmail, ENT_XML1, self::ENCODING_UTF8);
        $safeName = htmlspecialchars($displayName, ENT_XML1, self::ENCODING_UTF8);
        $safeHost = htmlspecialchars($host, ENT_XML1, self::ENCODING_UTF8);
        $safeCaldavDesc = htmlspecialchars(
            $this->translateLabel(self::KEY_CALDAV_DESC, self::DEFAULT_CALDAV_DESC),
            ENT_XML1,
            self::ENCODING_UTF8
        );
        $safeCarddavDesc = htmlspecialchars(
            $this->translateLabel(self::KEY_CARDDAV_DESC, self::DEFAULT_CARDDAV_DESC),
            ENT_XML1,
            self::ENCODING_UTF8
        );
        $principalUrl = sprintf('/SOGo/dav/%s/', $safeEmail);

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" '
            . '"http://www.apple.com/DTDs/PropertyList-1.0.dtd">' . "\n";
        $xml .= '<plist version="1.0">' . "\n";
        $xml .= '<dict>' . "\n";
        $xml .= "    <key>PayloadDisplayName</key>\n";
        $xml .= "    <string>{$safeName}</string>\n";
        $xml .= "    <key>PayloadIdentifier</key>\n";
        $xml .= "    <string>com.ammonly.profile.{$profileUuid}</string>\n";
        $xml .= "    <key>PayloadType</key>\n";
        $xml .= "    <string>Configuration</string>\n";
        $xml .= "    <key>PayloadUUID</key>\n";
        $xml .= "    <string>{$profileUuid}</string>\n";
        $xml .= "    <key>PayloadVersion</key>\n";
        $xml .= "    <integer>1</integer>\n";
        $xml .= "    <key>PayloadContent</key>\n";
        $xml .= "    <array>\n";

        $xml .= "        <dict>\n";
        $xml .= "            <key>PayloadType</key>\n";
        $xml .= "            <string>com.apple.caldav.account</string>\n";
        $xml .= "            <key>PayloadVersion</key>\n";
        $xml .= "            <integer>1</integer>\n";
        $xml .= "            <key>PayloadIdentifier</key>\n";
        $xml .= "            <string>com.ammonly.caldav.{$caldavUuid}</string>\n";
        $xml .= "            <key>PayloadUUID</key>\n";
        $xml .= "            <string>{$caldavUuid}</string>\n";
        $xml .= "            <key>CalDAVHostName</key>\n";
        $xml .= "            <string>{$safeHost}</string>\n";
        $xml .= "            <key>CalDAVPortNumber</key>\n";
        $xml .= "            <integer>{$port}</integer>\n";
        $xml .= "            <key>CalDAVUseSSL</key>\n";
        $xml .= "            <true/>\n";
        $xml .= "            <key>CalDAVPrincipalURL</key>\n";
        $xml .= "            <string>{$principalUrl}</string>\n";
        $xml .= "            <key>CalDAVAccountDescription</key>\n";
        $xml .= "            <string>{$safeCaldavDesc}</string>\n";
        $xml .= "            <key>CalDAVUsername</key>\n";
        $xml .= "            <string>{$safeEmail}</string>\n";
        $xml .= "        </dict>\n";

        $xml .= "        <dict>\n";
        $xml .= "            <key>PayloadType</key>\n";
        $xml .= "            <string>com.apple.carddav.account</string>\n";
        $xml .= "            <key>PayloadVersion</key>\n";
        $xml .= "            <integer>1</integer>\n";
        $xml .= "            <key>PayloadIdentifier</key>\n";
        $xml .= "            <string>com.ammonly.carddav.{$carddavUuid}</string>\n";
        $xml .= "            <key>PayloadUUID</key>\n";
        $xml .= "            <string>{$carddavUuid}</string>\n";
        $xml .= "            <key>CardDAVHostName</key>\n";
        $xml .= "            <string>{$safeHost}</string>\n";
        $xml .= "            <key>CardDAVPortNumber</key>\n";
        $xml .= "            <integer>{$port}</integer>\n";
        $xml .= "            <key>CardDAVUseSSL</key>\n";
        $xml .= "            <true/>\n";
        $xml .= "            <key>CardDAVPrincipalURL</key>\n";
        $xml .= "            <string>{$principalUrl}</string>\n";
        $xml .= "            <key>CardDAVAccountDescription</key>\n";
        $xml .= "            <string>{$safeCarddavDesc}</string>\n";
        $xml .= "            <key>CardDAVUsername</key>\n";
        $xml .= "            <string>{$safeEmail}</string>\n";
        $xml .= "        </dict>\n";

        $xml .= "    </array>\n";
        $xml .= "</dict>\n";
        $xml .= "</plist>\n";

        return $xml;
    }

    private function translateLabel(string $key, string $default): string
    {
        if ($this->translator === null) {
            return $default;
        }

        $translated = trim((string) ($this->translator)($key, $default));

        return $translated !== '' && $translated !== $key ? $translated : $default;
    }

    private function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
