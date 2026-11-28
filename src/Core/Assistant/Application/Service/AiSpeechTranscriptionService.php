<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\DTO\AiSpeechTranscribeDto;
use App\Core\Assistant\Application\Security\AiChatAvailabilityGate;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiIntegrationConfig;
use App\Core\Assistant\Infrastructure\Llm\PinnedCurlJsonTransport;
use App\Core\Assistant\Infrastructure\Repository\SqlAiChatAuditLogger;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Multimodal Speech-to-Text (STT) transcription service for AI Copilot voice input fallback.
 *
 * Enforces binary audio magic-byte verification, `<= 2 MB` size bounds, per-tier AI quotas,
 * and `SsrfGuard` IP-pinned transport to Gemini (`inlineData`) or OpenAI-compatible audio models.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiSpeechTranscriptionService
{
    private const int MIN_AUDIO_BYTES = 32;
    private const int MAX_AUDIO_BYTES = 2097152;
    private const string DEFAULT_AUDIO_MIME = 'audio/webm';

    public function __construct(
        private AiChatAvailabilityGate $availabilityGate,
        private AiQuotaAndCircuitBreakerService $quotaService,
        private AiRuntimeLimitsConfig $limitsConfig = new AiRuntimeLimitsConfig(),
        private PinnedCurlJsonTransport $transport = new PinnedCurlJsonTransport(),
        private ?SqlAiChatAuditLogger $auditLogger = null,
    ) {
    }

    /**
     * @return array{text: string, locale: string, model: string, duration_ms: int}
     */
    public function transcribe(
        AppTier $currentTier,
        PermissionContext $humanContext,
        AiSpeechTranscribeDto $dto,
        string $requestId = '',
    ): array {
        [, $config] = $this->availabilityGate->assertAssistantAuthorized(
            $currentTier,
            $humanContext,
            $dto->aiUserId
        );
        $this->quotaService->assertCircuitClosed($currentTier, $config->id);
        $this->quotaService->assertQuotasAvailable($currentTier, $config, $humanContext->actorUserId);

        [$cleanBase64, $binary] = $this->decodeAndVerifyAudio($dto->audioBase64);
        $normMime = $this->normalizeAudioMime($dto->mimeType, $binary);
        $locale = preg_replace('/[^a-zA-Z_-]/', '', trim($dto->locale)) ?: 'pl';

        [$rawText, $durationMs, $tokensUsed] = match ($config->driver) {
            'gemini' => $this->transcribeViaGemini($currentTier, $config, $cleanBase64, $normMime, $locale),
            'openai', 'openai_compatible' => $this->transcribeViaOpenAiAudio(
                $currentTier,
                $config,
                $cleanBase64,
                $normMime,
                $locale
            ),
            default => throw new AiCopilotException(
                'Active AI provider does not support server-side audio transcription.',
                'ai_stt_unsupported_driver',
                422
            ),
        };

        $this->quotaService->recordSuccess($currentTier, $config->id);
        $this->quotaService->recordUsage($currentTier, $config->id, $humanContext->actorUserId, $tokensUsed);
        $cleanText = $this->sanitizeTranscript($currentTier, $rawText);
        $this->recordAudit($currentTier, $humanContext, $config, $locale, $cleanText, $durationMs, $requestId);

        return [
            'text'        => $cleanText,
            'locale'      => $locale,
            'model'       => $config->effectiveModel(),
            'duration_ms' => $durationMs,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function decodeAndVerifyAudio(string $rawInput): array
    {
        $stripped = trim($rawInput);
        if (str_starts_with($stripped, 'data:')) {
            $commaPos = strpos($stripped, ',');
            $stripped = $commaPos !== false ? substr($stripped, $commaPos + 1) : '';
        }
        $normalized = preg_replace('/\s+/', '', $stripped) ?? '';
        $binary = base64_decode($normalized, true);
        if (!is_string($binary)) {
            throw new AiCopilotException('Malformed base64 audio payload.', 'ai_invalid_audio', 422);
        }

        $len = strlen($binary);
        if ($len < self::MIN_AUDIO_BYTES || $len > self::MAX_AUDIO_BYTES) {
            throw new AiCopilotException(
                'Audio clip must be between 32 bytes and 2 MB.',
                'ai_audio_size_invalid',
                422
            );
        }
        if (!$this->hasValidAudioMagicBytes($binary)) {
            throw new AiCopilotException(
                'Uploaded stream is not a recognized audio container (WebM, Ogg, WAV, MP3, MP4/M4A, FLAC).',
                'ai_invalid_audio_signature',
                422
            );
        }

        return [base64_encode($binary), $binary];
    }

    private function hasValidAudioMagicBytes(string $bytes): bool
    {
        $head4 = substr($bytes, 0, 4);
        $isContainerMagic = in_array($head4, ["\x1A\x45\xDF\xA3", 'OggS', 'fLaC'], true)
            || ($head4 === 'RIFF' && substr($bytes, 8, 4) === 'WAVE')
            || substr($bytes, 0, 3) === 'ID3'
            || substr($bytes, 4, 4) === 'ftyp';
        if ($isContainerMagic) {
            return true;
        }
        $b0 = ord($bytes[0]);
        $b1 = ord($bytes[1]);

        return $b0 === 0xFF && ($b1 & 0xE0) === 0xE0;
    }

    private function normalizeAudioMime(string $declaredMime, string $bytes): string
    {
        $base = strtolower(trim(explode(';', $declaredMime)[0]));
        $head4 = substr($bytes, 0, 4);
        $allowedBase = [self::DEFAULT_AUDIO_MIME, 'audio/ogg', 'audio/wav', 'audio/mpeg', 'audio/mp3', 'audio/mp4'];

        return match (true) {
            $head4 === "\x1A\x45\xDF\xA3" => self::DEFAULT_AUDIO_MIME,
            $head4 === 'OggS' => 'audio/ogg',
            $head4 === 'RIFF' => 'audio/wav',
            $head4 === 'fLaC' => 'audio/flac',
            substr($bytes, 4, 4) === 'ftyp' => 'audio/mp4',
            substr($bytes, 0, 3) === 'ID3' => 'audio/mp3',
            in_array($base, $allowedBase, true) => $base,
            default => self::DEFAULT_AUDIO_MIME,
        };
    }

    /**
     * @return array{0: string, 1: int, 2: int}
     */
    private function transcribeViaGemini(
        AppTier $tier,
        AiIntegrationConfig $config,
        string $cleanBase64,
        string $mimeType,
        string $locale,
    ): array {
        $model = $config->effectiveModel();
        $endpoint = $this->resolveGeminiEndpoint($config->apiUrl, $model);
        $headers = ['x-goog-api-key' => trim($config->decryptedApiKey)];
        $instruction = sprintf(
            'Transcribe the spoken user audio accurately in locale "%s". '
            . 'Return ONLY the transcribed plain text without quotes, timestamps, or extra commentary. '
            . 'If the audio contains only silence or noise, return an empty string.',
            $locale
        );
        $payload = [
            'contents' => [[
                'role'  => 'user',
                'parts' => [
                    ['text' => $instruction],
                    ['inlineData' => ['mimeType' => $mimeType, 'data' => $cleanBase64]],
                ],
            ]],
            'generationConfig' => [
                'temperature'     => 0.0,
                'maxOutputTokens' => 1024,
                'thinkingConfig'  => ['thinkingBudget' => 0],
            ],
        ];

        $connTimeout = $this->limitsConfig->connectTimeoutSeconds($tier);
        $reqTimeout = $this->limitsConfig->requestTimeoutSeconds($tier, $config->timeoutOverrideSeconds());
        $resp = $this->transport->requestJson(
            'POST',
            $endpoint,
            $headers,
            $payload,
            $config->allowPrivateNetwork,
            $connTimeout,
            $reqTimeout
        );
        if ($resp['status'] === 400) {
            unset($payload['generationConfig']['thinkingConfig']);
            $resp = $this->transport->requestJson(
                'POST',
                $endpoint,
                $headers,
                $payload,
                $config->allowPrivateNetwork,
                $connTimeout,
                $reqTimeout
            );
        }
        if ($resp['status'] < 200 || $resp['status'] >= 300 || !is_array($resp['decoded'])) {
            throw AiCopilotException::upstreamFailed(
                sprintf('Gemini speech transcription failed with HTTP %d.', $resp['status'])
            );
        }

        $parts = $resp['decoded']['candidates'][0]['content']['parts'] ?? [];
        $texts = [];
        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (is_array($part) && empty($part['thought']) && is_string($part['text'] ?? null)) {
                    $texts[] = $part['text'];
                }
            }
        }
        $tokens = max(0, (int) ($resp['decoded']['usageMetadata']['totalTokenCount'] ?? 0));

        return [implode(' ', $texts), $resp['duration_ms'], $tokens];
    }

    /**
     * @return array{0: string, 1: int, 2: int}
     */
    private function transcribeViaOpenAiAudio(
        AppTier $tier,
        AiIntegrationConfig $config,
        string $cleanBase64,
        string $mimeType,
        string $locale,
    ): array {
        $format = str_contains($mimeType, 'wav') ? 'wav' : 'mp3';
        $endpoint = $this->resolveOpenAiAudioEndpoint($config->apiUrl);
        $headers = trim($config->decryptedApiKey) !== ''
            ? ['Authorization' => 'Bearer ' . trim($config->decryptedApiKey)]
            : [];

        $payload = [
            'model'    => $config->effectiveModel(),
            'messages' => [[
                'role'    => 'user',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => sprintf('Transcribe this audio in "%s". Output plain text only.', $locale),
                    ],
                    [
                        'type'        => 'input_audio',
                        'input_audio' => ['data' => $cleanBase64, 'format' => $format],
                    ],
                ],
            ]],
            'temperature' => 0.0,
        ];

        $resp = $this->transport->requestJson(
            'POST',
            $endpoint,
            $headers,
            $payload,
            $config->allowPrivateNetwork,
            $this->limitsConfig->connectTimeoutSeconds($tier),
            $this->limitsConfig->requestTimeoutSeconds($tier, $config->timeoutOverrideSeconds())
        );
        if ($resp['status'] < 200 || $resp['status'] >= 300 || !is_array($resp['decoded'])) {
            throw AiCopilotException::upstreamFailed(
                sprintf('Speech transcription endpoint returned HTTP %d.', $resp['status'])
            );
        }

        $text = (string) ($resp['decoded']['choices'][0]['message']['content'] ?? '');
        $tokens = max(0, (int) ($resp['decoded']['usage']['total_tokens'] ?? 0));

        return [$text, $resp['duration_ms'], $tokens];
    }

    private function resolveOpenAiAudioEndpoint(string $rawUrl): string
    {
        $cleanUrl = rtrim(trim($rawUrl), '/');
        if (str_ends_with($cleanUrl, '/chat/completions')) {
            return $cleanUrl;
        }
        if (preg_match('#/v1$#i', $cleanUrl) === 1) {
            return $cleanUrl . '/chat/completions';
        }

        return $cleanUrl . '/v1/chat/completions';
    }

    private function resolveGeminiEndpoint(string $rawUrl, string $model): string
    {
        $clean = rtrim(trim($rawUrl), '/');
        if (str_contains($clean, ':generateContent')) {
            return $clean;
        }
        $root = $clean . '/v1beta/models';
        if (str_ends_with($clean, '/models')) {
            $root = $clean;
        } elseif (preg_match('#/v1(?:beta)?$#i', $clean) === 1) {
            $root = $clean . '/models';
        }
        $safeModel = rawurlencode((string) preg_replace('#^models/#', '', $model));

        return $root . '/' . $safeModel . ':generateContent';
    }

    private function sanitizeTranscript(AppTier $tier, string $rawText): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', strip_tags(str_replace("\0", '', $rawText))) ?? '');
        $maxChars = $this->limitsConfig->maxPromptChars($tier);

        return mb_substr($clean, 0, $maxChars, 'UTF-8');
    }

    private function recordAudit(
        AppTier $tier,
        PermissionContext $ctx,
        AiIntegrationConfig $config,
        string $locale,
        string $transcript,
        int $durationMs,
        string $requestId,
    ): void {
        if ($this->auditLogger === null) {
            return;
        }
        $this->auditLogger->recordInteraction($tier, [
            'request_id'       => $requestId !== '' ? $requestId : bin2hex(random_bytes(12)),
            'human_user_id'    => $ctx->actorUserId,
            'ai_user_id'       => $config->aiUserId ?? 0,
            'integration_id'   => $config->id,
            'model_identifier' => $config->effectiveModel(),
            'schema_hash'      => $config->schemaHash(),
            'http_method'      => 'POST',
            'policy_outcome'   => 'speech_transcribe',
            'prompt'           => sprintf('[VOICE INPUT locale=%s]', $locale),
            'response'         => $transcript,
            'duration_ms'      => $durationMs,
            'ip_address'       => $ctx->actorIp,
        ]);
    }
}
