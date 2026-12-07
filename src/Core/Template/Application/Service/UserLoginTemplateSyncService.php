<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Preference\Domain\Model\PreferenceScope;
use App\Core\Preference\Domain\Model\UserPreference;
use App\Core\Preference\Infrastructure\Repository\SqlUserPreferenceRepository;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Template\Infrastructure\Repository\SqlViewTemplateRepository;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use Exception;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Synchronizes the template chosen on the pre-login screen into the authenticated user's
 * DB preferences (`preferred_template_code` + `core_user_preference_records`), or restores
 * the user's previously saved template into the active session and tier cookie on login.
 *
 * @package App\Core\Template\Application\Service
 */
final readonly class UserLoginTemplateSyncService
{
    public const string PREF_KEY_TEMPLATE = 'preferred_template';
    private const string ENTITY_SHOP_CUSTOMER = 'shop_customer';
    private const string SAFE_SLUG_PATTERN = '/^[a-z0-9_.-]{2,80}$/i';

    public static function loadUserTemplate(?PDO $pdo, string $prefix, int $userId): ?string
    {
        if ($pdo === null || $userId <= 0) {
            return null;
        }
        $fromUsers = SqlViewTemplateRepository::findUserPreferredTemplateColumn($pdo, $prefix, $userId);
        if ($fromUsers !== null) {
            return $fromUsers;
        }

        $prefCols = SqlTableSchemaHelper::getTableColumns($pdo, $prefix . 'core_user_preference_records');
        $val = isset($prefCols['preference_key'])
            ? (new SqlUserPreferenceRepository($pdo, $prefix))
                ->findValue(new PreferenceScope($userId), self::PREF_KEY_TEMPLATE)
            : null;

        return (is_string($val) && preg_match(self::SAFE_SLUG_PATTERN, trim($val)) === 1) ? trim($val) : null;
    }

    public static function saveUserTemplate(?PDO $pdo, string $prefix, int $userId, string $templateCode): void
    {
        $clean = trim($templateCode);
        if ($pdo === null || $userId <= 0 || preg_match(self::SAFE_SLUG_PATTERN, $clean) !== 1) {
            return;
        }
        SqlViewTemplateRepository::saveUserPreferredTemplateColumn($pdo, $prefix, $userId, $clean);

        $prefCols = SqlTableSchemaHelper::getTableColumns($pdo, $prefix . 'core_user_preference_records');
        if (isset($prefCols['preference_key'])) {
            try {
                $prefRepo = new SqlUserPreferenceRepository($pdo, $prefix);
                $prefRepo->save(UserPreference::create(new PreferenceScope($userId), self::PREF_KEY_TEMPLATE, $clean));
            } catch (Exception $e) {
                error_log('[UserLoginTemplateSyncService] save preference record error: ' . $e->getMessage());
            }
        }
    }

    public static function loadShopCustomerTemplate(?PDO $pdo, string $prefix, int $customerId): ?string
    {
        if ($pdo === null || $customerId <= 0) {
            return null;
        }
        $prefCols = SqlTableSchemaHelper::getTableColumns($pdo, $prefix . 'core_user_preference_records');
        $scope = new PreferenceScope(userId: $customerId, entityType: self::ENTITY_SHOP_CUSTOMER);
        $val = isset($prefCols['preference_key'])
            ? (new SqlUserPreferenceRepository($pdo, $prefix))->findValue($scope, self::PREF_KEY_TEMPLATE)
            : null;

        return (is_string($val) && preg_match(self::SAFE_SLUG_PATTERN, trim($val)) === 1)
            ? trim($val)
            : self::loadUserTemplate($pdo, $prefix, $customerId);
    }

    public static function saveShopCustomerTemplate(
        ?PDO $pdo,
        string $prefix,
        int $customerId,
        string $templateCode,
    ): void {
        $clean = trim($templateCode);
        if ($pdo === null || $customerId <= 0 || preg_match(self::SAFE_SLUG_PATTERN, $clean) !== 1) {
            return;
        }
        $prefCols = SqlTableSchemaHelper::getTableColumns($pdo, $prefix . 'core_user_preference_records');
        if (isset($prefCols['preference_key'])) {
            try {
                $scope = new PreferenceScope(userId: $customerId, entityType: self::ENTITY_SHOP_CUSTOMER);
                (new SqlUserPreferenceRepository($pdo, $prefix))
                    ->save(UserPreference::create($scope, self::PREF_KEY_TEMPLATE, $clean));
            } catch (Exception $e) {
                error_log('[UserLoginTemplateSyncService] save shop customer preference error: ' . $e->getMessage());
            }
        }
    }

    public static function hasExplicitLoginChoice(
        ServerRequestInterface $request,
        ?SessionInterface $session = null,
    ): bool {
        $body = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];
        $query = $request->getQueryParams();
        $tier = UiPreferencesContract::resolveTier($request, $session);
        $cookieTheme = UiPreferencesContract::readTierCookie(
            $request->getCookieParams(),
            UiPreferencesContract::COOKIE_THEME,
            $tier
        );

        return isset($body['ui_theme'])
            || isset($body['theme'])
            || isset($query['ui_theme'])
            || isset($query['theme'])
            || ($session !== null && $session->has(UiPreferencesContract::SESSION_THEME))
            || ($cookieTheme !== null && $cookieTheme !== '');
    }

    public static function synchronizeOnLogin(
        ?TierShellTemplateResolver $shellResolver,
        int $userId,
        ServerRequestInterface $request,
        ?SessionInterface $session,
        bool $hadExplicitChoice,
        ?ResponseInterface $response = null,
    ): ?ResponseInterface {
        if ($shellResolver === null || $userId <= 0) {
            return $response;
        }

        $tier = UiPreferencesContract::resolveTier($request, $session);
        $body = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];
        $query = $request->getQueryParams();
        $chosen = trim((string) (
            $body['ui_theme']
            ?? $body['theme']
            ?? $query['ui_theme']
            ?? $query['theme']
            ?? ($session?->get(UiPreferencesContract::SESSION_THEME) ?? '')
            ?: (UiPreferencesContract::readTierCookie(
                $request->getCookieParams(),
                UiPreferencesContract::COOKIE_THEME,
                $tier
            ) ?? '')
        ));

        if ($hadExplicitChoice && $chosen !== '' && UiPreferencesContract::isValidTheme($chosen, $tier)) {
            $shellResolver->saveUserPreferredTemplate($userId, $chosen);
            $session?->set(UiPreferencesContract::SESSION_THEME, $chosen);

            return $response;
        }

        $saved = $shellResolver->loadUserPreferredTemplate($userId);
        if ($saved !== null && UiPreferencesContract::isValidTheme($saved, $tier)) {
            $session?->set(UiPreferencesContract::SESSION_THEME, $saved);
            if ($response !== null) {
                $cookie = UiPreferencesContract::buildSetCookieHeader(
                    UiPreferencesContract::COOKIE_THEME,
                    $saved,
                    ClientIpResolver::isHttps($request),
                    tier: $tier
                );
                $response = $response->withAddedHeader('Set-Cookie', $cookie);
            }
        }

        return $response;
    }
}
