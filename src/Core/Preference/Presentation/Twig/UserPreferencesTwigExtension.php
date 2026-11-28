<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Preference\Domain\Model\PreferenceScope;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Preference\Domain\Service\ConfigurationCascadeResolverInterface;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Attribute\AsTwigFunction;
use Yiisoft\Session\SessionInterface;

/**
 * Twig Extension for accessing resolved user preferences in templates (`user_pref`, `user_prefs`).
 *
 * @package App\Core\Preference\Presentation\Twig
 */
final class UserPreferencesTwigExtension extends AbstractAttributeTwigExtension
{
    public function __construct(
        private readonly ConfigurationCascadeResolverInterface $resolver,
        private readonly UserPreferenceRepositoryInterface $repository,
        private readonly ?SessionInterface $session = null,
        private readonly ?ServerRequestInterface $request = null,
    ) {
    }

    #[AsTwigFunction('user_pref')]
    public function getUserPreference(string $key, ?string $moduleName = null, mixed $default = null): mixed
    {
        $userId = $this->getCurrentUserId();
        if ($userId <= 0) {
            return $default;
        }

        $deviceFingerprint = $this->resolveDeviceFingerprint();
        $scope = PreferenceScope::forModule($userId, $moduleName ?? '', $deviceFingerprint);

        return $this->resolver->resolve($scope, $key, $default);
    }

    private function resolveDeviceFingerprint(): ?string
    {
        $cookies = $this->request?->getCookieParams() ?? [];
        $rawCookie = $cookies['ammonly_device_fingerprint'] ?? null;
        if (is_string($rawCookie) && $rawCookie !== '') {
            return $rawCookie;
        }

        $attr = $this->request?->getAttribute('device_fingerprint');

        return is_string($attr) && $attr !== '' ? $attr : null;
    }

    /**
     * @return array<string, mixed>
     */
    #[AsTwigFunction('user_prefs')]
    public function getAllUserPreferences(?string $moduleName = null): array
    {
        $userId = $this->getCurrentUserId();
        if ($userId <= 0) {
            return [];
        }

        return $this->repository->findAllByUser($userId, $moduleName);
    }

    private function getCurrentUserId(): int
    {
        return ($this->session !== null && $this->session->has('user_id'))
            ? (int) $this->session->get('user_id')
            : 0;
    }
}
