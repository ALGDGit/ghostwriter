<?php

declare(strict_types=1);

namespace App\Service;

use Anthropic\Client as AnthropicClient;
use JsonException;
use Predis\Client as RedisClient;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class AIService
{
    private const CACHE_KEY_PREFIX = 'ghostwriter:ai_content:';

    private const CACHE_TTL_SECONDS = 43_200;

    private ?RedisClient $redis = null;

    private bool $redisInitialized = false;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire(env: 'AI_DRY_RUN')]
        private readonly string $aiDryRun,
        #[Autowire(env: 'AI_PROVIDER')]
        private readonly string $aiProvider,
        #[Autowire(env: 'OPENAI_API_KEY')]
        private readonly string $openaiApiKey,
        #[Autowire(env: 'OPENAI_MODEL')]
        private readonly string $openaiModel,
        #[Autowire(env: 'ANTHROPIC_API_KEY')]
        private readonly string $anthropicApiKey,
        #[Autowire(env: 'ANTHROPIC_MODEL')]
        private readonly string $anthropicModel,
        #[Autowire(env: 'OLLAMA_BASE_URL')]
        private readonly string $ollamaBaseUrl,
        #[Autowire(env: 'OLLAMA_MODEL')]
        private readonly string $ollamaModel,
        #[Autowire(env: 'REDIS_URL')]
        private readonly string $redisUrl,
    ) {
    }

    /**
     * @return array{seoDescription: string, socialPosts: array<string, string>}
     */
    public function generateSeoAndSocialFromContent(string $content): array
    {
        $trimmed = trim($content);
        if ($trimmed === '') {
            throw new RuntimeException('El contenido está vacío; no se puede generar la descripción SEO.');
        }

        if ($this->isDryRun()) {
            return [
                'seoDescription' => $this->buildDryRunSeoDescription($trimmed),
                'socialPosts' => $this->buildDryRunSocialPosts(),
            ];
        }

        $cacheKey = $this->cacheKeyForContent($trimmed);
        $redis = $this->getRedis();
        if ($redis !== null) {
            $cached = $redis->get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                try {
                    return $this->hydrateCachedPayload($cached);
                } catch (JsonException|RuntimeException) {
                    // regenerar si el valor en caché es inválido
                }
            }
        }

        $prompt = <<<'PROMPT'
Responde ÚNICAMENTE con un objeto JSON válido (UTF-8), sin texto antes ni después y sin bloques markdown.
Esquema exacto:
{"seoDescription":"string","socialPosts":{"twitter":"string","linkedin":"string","mastodon":"string"}}
Reglas:
- seoDescription: meta descripción SEO, máximo 160 caracteres, sin HTML.
- socialPosts: borradores cortos en español para cada red, sin HTML ni hashtags obligatorios.
PROMPT;

        $userMessage = $prompt."\n\nContenido del artículo:\n".$trimmed;

        $provider = $this->resolvedProvider();
        $raw = match ($provider) {
            'anthropic' => $this->callAnthropic($userMessage, 1024),
            'ollama' => $this->callOllama($userMessage),
            'openai' => $this->callOpenAI($userMessage, 1024),
        };

        $package = $this->parseSeoSocialJson($raw);
        $package['seoDescription'] = trim(preg_replace('/\s+/', ' ', $package['seoDescription']) ?? '');

        if ($package['seoDescription'] === '') {
            throw new RuntimeException('El modelo devolvió una descripción SEO vacía.');
        }

        if (strlen($package['seoDescription']) > 320) {
            $package['seoDescription'] = substr($package['seoDescription'], 0, 317).'...';
        }

        $package['socialPosts'] = $this->normalizeSocialPosts($package['socialPosts']);

        if ($redis !== null) {
            $redis->setex(
                $cacheKey,
                self::CACHE_TTL_SECONDS,
                json_encode($package, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            );
        }

        return $package;
    }

    public function generateSeoDescriptionFromContent(string $content): string
    {
        return $this->generateSeoAndSocialFromContent($content)['seoDescription'];
    }

    /**
     * @return array{seoDescription: string, socialPosts: array<string, string>}
     */
    private function hydrateCachedPayload(string $json): array
    {
        /** @var mixed $decoded */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Caché inválida.');
        }

        $seo = $decoded['seoDescription'] ?? null;
        if (!is_string($seo) || $seo === '') {
            throw new RuntimeException('Caché sin seoDescription.');
        }

        $social = $decoded['socialPosts'] ?? [];
        if (!is_array($social)) {
            $social = [];
        }

        /** @var array<string, mixed> $social */
        return [
            'seoDescription' => $seo,
            'socialPosts' => $this->normalizeSocialPosts($social),
        ];
    }

    /**
     * @param array<string, mixed> $social
     *
     * @return array<string, string>
     */
    private function normalizeSocialPosts(array $social): array
    {
        $out = [];
        foreach ($social as $k => $v) {
            if (!is_string($k) || $k === '') {
                continue;
            }
            if (is_string($v)) {
                $out[$k] = trim($v);
            } elseif (is_scalar($v)) {
                $out[$k] = trim((string) $v);
            }
        }

        return $out;
    }

    /**
     * @return array{seoDescription: string, socialPosts: array<string, string>}
     */
    private function parseSeoSocialJson(string $raw): array
    {
        $raw = trim($raw);
        if (preg_match('/```(?:json)?\s*(.*?)```/s', $raw, $m)) {
            $raw = trim($m[1]);
        }

        try {
            /** @var mixed $data */
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('El modelo no devolvió JSON válido: '.$e->getMessage(), 0, $e);
        }

        if (!is_array($data)) {
            throw new RuntimeException('El modelo devolvió JSON que no es un objeto.');
        }

        $seo = $data['seoDescription'] ?? null;
        if (!is_string($seo)) {
            throw new RuntimeException('Falta la clave string "seoDescription" en el JSON.');
        }

        $social = $data['socialPosts'] ?? [];
        if (!is_array($social)) {
            $social = [];
        }

        /** @var array<string, mixed> $social */
        return [
            'seoDescription' => $seo,
            'socialPosts' => $this->normalizeSocialPosts($social),
        ];
    }

    private function cacheKeyForContent(string $normalizedContent): string
    {
        $fingerprint = hash('sha256', implode('|', [
            $normalizedContent,
            $this->resolvedProvider(),
            $this->openaiModel,
            $this->anthropicModel,
            rtrim(trim($this->ollamaBaseUrl), '/'),
            trim($this->ollamaModel),
            'v2',
        ]));

        return self::CACHE_KEY_PREFIX.$fingerprint;
    }

    /**
     * @return 'openai'|'anthropic'|'ollama'
     */
    private function resolvedProvider(): string
    {
        $configured = strtolower(trim($this->aiProvider));

        if ($configured === 'auto' || $configured === '') {
            if (trim($this->openaiApiKey) !== '') {
                return 'openai';
            }
            if (trim($this->anthropicApiKey) !== '') {
                return 'anthropic';
            }
            if ($this->isOllamaConfigured()) {
                return 'ollama';
            }

            throw new RuntimeException(
                'Ningún proveedor de IA disponible: define OPENAI_API_KEY, ANTHROPIC_API_KEY, o OLLAMA_BASE_URL + OLLAMA_MODEL, o usa AI_DRY_RUN=1.'
            );
        }

        return match ($configured) {
            'claude', 'anthropic' => trim($this->anthropicApiKey) !== ''
                ? 'anthropic'
                : throw new RuntimeException(
                    'AI_PROVIDER=anthropic pero ANTHROPIC_API_KEY está vacía. Usa AI_PROVIDER=auto o define la clave.'
                ),
            'ollama' => $this->isOllamaConfigured()
                ? 'ollama'
                : throw new RuntimeException(
                    'AI_PROVIDER=ollama pero falta OLLAMA_BASE_URL u OLLAMA_MODEL. Usa AI_PROVIDER=auto o completa ambos.'
                ),
            'openai' => trim($this->openaiApiKey) !== ''
                ? 'openai'
                : throw new RuntimeException(
                    'AI_PROVIDER=openai pero OPENAI_API_KEY está vacía. Usa AI_PROVIDER=auto o define la clave.'
                ),
            default => throw new RuntimeException(sprintf(
                'AI_PROVIDER="%s" no válido. Usa: auto, openai, anthropic u ollama.',
                $this->aiProvider
            )),
        };
    }

    private function isOllamaConfigured(): bool
    {
        return rtrim(trim($this->ollamaBaseUrl), '/') !== '' && trim($this->ollamaModel) !== '';
    }

    private function isDryRun(): bool
    {
        $v = strtolower(trim($this->aiDryRun));

        return $v === '1' || $v === 'true' || $v === 'yes';
    }

    /**
     * Respuesta local determinística (sin OpenAI/Anthropic ni Redis).
     */
    private function buildDryRunSeoDescription(string $trimmed): string
    {
        $snippet = preg_replace('/\s+/', ' ', $trimmed) ?? '';
        $snippet = trim($snippet);
        if (function_exists('mb_substr')) {
            $snippet = mb_substr($snippet, 0, 140, 'UTF-8');
        } else {
            $snippet = substr($snippet, 0, 140);
        }

        $base = '[Prueba IA] Resumen para: '.$snippet;
        if (strlen($base) > 300) {
            $base = substr($base, 0, 297).'...';
        }

        return $base;
    }

    /**
     * @return array<string, string>
     */
    private function buildDryRunSocialPosts(): array
    {
        return [
            'twitter' => '[Prueba IA] Borrador corto para X/Twitter.',
            'linkedin' => '[Prueba IA] Borrador profesional para LinkedIn.',
            'mastodon' => '[Prueba IA] Borrador para Mastodon.',
        ];
    }

    private function getRedis(): ?RedisClient
    {
        if ($this->redisInitialized) {
            return $this->redis;
        }

        $this->redisInitialized = true;
        $url = trim($this->redisUrl);
        if ($url === '') {
            return null;
        }

        try {
            $this->redis = new RedisClient($url);
        } catch (\Throwable) {
            $this->redis = null;
        }

        return $this->redis;
    }

    private function callOpenAI(string $userMessage, int $maxTokens = 1024): string
    {
        if ($this->openaiApiKey === '') {
            throw new RuntimeException('OPENAI_API_KEY no está definida.');
        }

        $client = \OpenAI::client($this->openaiApiKey);
        $response = $client->chat()->create([
            'model' => $this->openaiModel,
            'messages' => [
                ['role' => 'user', 'content' => $userMessage],
            ],
            'max_tokens' => $maxTokens,
            'temperature' => 0.4,
        ]);

        $choice = $response->choices[0] ?? null;
        $content = $choice?->message->content;

        if (!is_string($content) || $content === '') {
            throw new RuntimeException('Respuesta inesperada de OpenAI.');
        }

        return $content;
    }

    private function callAnthropic(string $userMessage, int $maxTokens = 1024): string
    {
        if ($this->anthropicApiKey === '') {
            throw new RuntimeException('ANTHROPIC_API_KEY no está definida.');
        }

        $client = new AnthropicClient(apiKey: $this->anthropicApiKey);
        $message = $client->messages->create(
            maxTokens: $maxTokens,
            messages: [['role' => 'user', 'content' => $userMessage]],
            model: $this->anthropicModel,
        );

        return $this->flattenAnthropicContent($message->content);
    }

    /**
     * Ollama API chat (sin streaming): https://github.com/ollama/ollama/blob/main/docs/api.md
     */
    private function callOllama(string $userMessage): string
    {
        $base = rtrim(trim($this->ollamaBaseUrl), '/');
        if ($base === '') {
            throw new RuntimeException('OLLAMA_BASE_URL no está definida (ej. http://127.0.0.1:11434).');
        }

        $model = trim($this->ollamaModel);
        if ($model === '') {
            throw new RuntimeException('OLLAMA_MODEL no está definida (ej. llama3.2). Descarga el modelo con: ollama pull <nombre>');
        }

        $response = $this->httpClient->request('POST', $base.'/api/chat', [
            'json' => [
                'model' => $model,
                'messages' => [
                    ['role' => 'user', 'content' => $userMessage],
                ],
                'stream' => false,
                'options' => [
                    'temperature' => 0.4,
                    'num_predict' => 1024,
                ],
            ],
            'timeout' => 360,
        ]);

        $status = $response->getStatusCode();
        if ($status !== 200) {
            throw new RuntimeException(sprintf(
                'Ollama respondió HTTP %d. ¿Está el servicio en marcha (`ollama serve`) y existe el modelo `%s`?',
                $status,
                $model
            ));
        }

        /** @var array<string, mixed> $data */
        $data = $response->toArray(false);
        $message = $data['message'] ?? null;
        if (!is_array($message)) {
            throw new RuntimeException('Respuesta inesperada de Ollama (falta message).');
        }

        $content = $message['content'] ?? null;
        if (!is_string($content) || $content === '') {
            throw new RuntimeException('Respuesta inesperada de Ollama (content vacío).');
        }

        return $content;
    }

    /**
     * @param iterable<mixed>|mixed $content
     */
    private function flattenAnthropicContent(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        $parts = [];
        if (is_iterable($content)) {
            foreach ($content as $block) {
                if (is_object($block)) {
                    if (property_exists($block, 'text') && is_string($block->text)) {
                        $parts[] = $block->text;
                    }
                } elseif (is_array($block) && isset($block['text']) && is_string($block['text'])) {
                    $parts[] = $block['text'];
                }
            }
        }

        return trim(implode('', $parts));
    }
}
