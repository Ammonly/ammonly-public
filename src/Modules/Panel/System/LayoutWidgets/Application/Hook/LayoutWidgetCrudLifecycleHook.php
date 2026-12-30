<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\LayoutWidgets\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Plugin\Application\Service\UnifiedPluginRegistry;
use App\Core\Plugin\Application\Validator\PluginParameterValidator;
use App\Core\Plugin\Domain\Model\PluginManifest;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Enforces declarative `Config/plugin.php` parameter validation (`UITypes` + `*ParamsDto`), JSON shape integrity,
 * and allowed `display_variant` checks on `#1081 layout_widgets` Universal CRUD mutations.
 */
final readonly class LayoutWidgetCrudLifecycleHook implements RecordLifecycleHookInterface
{
    public function __construct(
        private ?UnifiedPluginRegistry $pluginRegistry = null,
        private PluginParameterValidator $parameterValidator = new PluginParameterValidator(),
    ) {
    }

    public function supportsModule(string $moduleName, string $phase): bool
    {
        return $moduleName === 'layout_widgets'
            && in_array($phase, ['before_create', 'before_update'], true);
    }

    public function handle(RecordLifecycleHookContext $context): array
    {
        $payload = $context->payload;
        $snapshot = $context->snapshot ?? [];
        $mergedRecord = array_merge($snapshot, $payload);
        $registry = $this->pluginRegistry ?? UnifiedPluginRegistry::forProject(TierRegistry::getRootDir(), null);
        $manifest = $registry->findForRecord($mergedRecord);

        if ($manifest !== null) {
            $payload = $this->applyManifestIdentityAndVariantGuard($manifest, $payload, $context->phase);
        }

        return $this->validateAndNormalizeParamsJson($manifest, $payload, $context->phase);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function applyManifestIdentityAndVariantGuard(
        PluginManifest $manifest,
        array $payload,
        string $phase,
    ): array {
        if ($phase === 'before_create') {
            if (trim((string) ($payload['widget_type'] ?? '')) === '') {
                $payload['widget_type'] = $manifest->key;
            }
            if (trim((string) ($payload['block_class'] ?? '')) === '') {
                $payload['block_class'] = $manifest->blockClass;
            }
        }

        if (array_key_exists('display_variant', $payload) && $manifest->variants !== []) {
            $variant = trim((string) ($payload['display_variant'] ?? ''));
            if ($variant !== '' && !in_array($variant, $manifest->variants, true)) {
                throw new ValidationException([
                    'display_variant' => sprintf(
                        'Display variant "%s" is not supported by plugin "%s" (allowed: %s).',
                        $variant,
                        $manifest->key,
                        implode(', ', $manifest->variants),
                    ),
                ]);
            }
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function validateAndNormalizeParamsJson(
        ?PluginManifest $manifest,
        array $payload,
        string $phase,
    ): array {
        $hasParamsField = array_key_exists('params_json', $payload);
        $requiresBootstrap = $phase === 'before_create'
            && $manifest !== null
            && ($manifest->parameters !== [] || $manifest->paramsDtoClass !== null);
        if (!$hasParamsField && !$requiresBootstrap) {
            return $payload;
        }

        $decoded = $this->decodeParamsObject($payload['params_json'] ?? null);
        if ($manifest !== null) {
            $decoded = $this->parameterValidator->validateOrThrow($manifest, $decoded);
        }

        $encoded = json_encode(
            $decoded === [] ? (object) [] : $decoded,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        $payload['params_json'] = is_string($encoded) ? $encoded : '{}';

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeParamsObject(mixed $raw): array
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return [];
        }
        if (is_array($raw)) {
            if (array_is_list($raw) && $raw !== []) {
                throw new ValidationException([
                    'params_json' => 'Field "params_json" must be a JSON key-value object.',
                ]);
            }

            return $raw;
        }
        if (!is_string($raw)) {
            throw new ValidationException(['params_json' => 'Field "params_json" must be a valid JSON string.']);
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            throw new ValidationException(['params_json' => 'Field "params_json" must contain a valid JSON object.']);
        }

        return $decoded;
    }
}
