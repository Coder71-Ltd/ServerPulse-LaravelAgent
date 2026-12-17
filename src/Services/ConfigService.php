<?php

namespace ServerPulse\Agent\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class ConfigService
{
    /**
     * Minimum number of seconds between two conditional config requests.
     *
     * The report runs every minute, so in practice each run revalidates. The
     * short guard only prevents two runs in the same process from hitting the
     * API twice.
     */
    private const REVALIDATE_INTERVAL = 30;

    /**
     * @var array<string, mixed>
     */
    private array $fallbackDefaults = [
        'enabled' => true,
        'blocked' => false,
        'log_channels' => [],
        'log_paths' => [],
        'git_paths' => [],
        'collect' => [
            'server' => true,
            'web' => true,
            'php' => true,
            'database' => true,
            'git' => true,
            'logs' => true,
            'security' => true,
            'laravel' => true,
            'domain' => true,
        ],
    ];

    private bool $resolved = false;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $resolvedConfig = null;

    public function __construct(
        private readonly ?string $cachePath = null,
    ) {}

    private function resolveCachePath(): string
    {
        if ($this->cachePath !== null) {
            return $this->cachePath;
        }

        if (function_exists('storage_path')) {
            return storage_path('framework/cache/serverpulse/.sp_cache');
        }

        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'.sp_cache';
    }

    /**
     * Return the agent configuration, revalidating it on every run.
     *
     * The cache is a fallback, not a freshness gate: a conditional request is
     * sent whenever the last check is older than a few seconds. This means a
     * channel selection or a project change applies on the next report instead
     * of up to five minutes later.
     *
     * @return array<string, mixed>
     */
    public function get(): array
    {
        if ($this->resolved) {
            return $this->stripMetaKeys($this->resolvedConfig ?? $this->fallbackDefaults);
        }

        $cached = $this->readStaleCache();

        if ($cached !== null && $this->validatedRecently($cached)) {
            return $this->remember($cached);
        }

        try {
            $response = $this->requestConfig($this->cachedEtag($cached));
        } catch (\Throwable $e) {
            return $this->remember($this->staleOrDefault($cached));
        }

        return $this->remember($this->applyResponse($response, $cached));
    }

    /**
     * @param  array<string, mixed>|null  $cached
     */
    private function applyResponse(Response $response, ?array $cached): array
    {
        $status = $response->status();

        if ($status === 304 && $cached !== null) {
            unset($cached['api_key']);
            $cached['__validated_at'] = time();
            $this->writeCache($cached);

            return $cached;
        }

        if ($status === 200) {
            $body = $response->json();

            if (! is_array($body)) {
                return $this->staleOrDefault($cached);
            }

            $config = $this->normalizeConfig($body);

            // Never cache a configuration belonging to another project. With
            // the key removed this is only a safety net; the server resolves
            // by the reported domain.
            if ($this->domainMismatch($config)) {
                return $this->staleOrDefault($this->matchingCache($cached));
            }

            $this->writeCache($this->withMeta($config, $response->header('ETag')));

            return $config;
        }

        if ($status === 410) {
            $config = ['enabled' => false];
            $this->writeCache($this->withMeta($config, null));

            return $config;
        }

        // A transient error (429, 5xx, 202 with no project, ...) must not
        // disable log collection. Keep using the last known configuration.
        return $this->staleOrDefault($cached);
    }

    /**
     * @param  array<string, mixed>|null  $cached
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function staleOrDefault(?array $cached): array
    {
        return $cached ?? $this->fallbackDefaults;
    }

    /**
     * @param  array<string, mixed>|null  $cached
     * @return array<string, mixed>|null
     */
    private function matchingCache(?array $cached): ?array
    {
        if ($cached === null || $this->domainMismatch($cached)) {
            return null;
        }

        return $cached;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function normalizeConfig(array $config): array
    {
        if (isset($config['api_base_url']) && is_string($config['api_base_url'])) {
            $config['__api_base_url'] = $config['api_base_url'];
            unset($config['api_base_url']);
        }

        // The API key is server-side only. Ignore and strip it if an older
        // server or a legacy cache still carries one.
        unset($config['api_key']);

        return $config;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function withMeta(array $config, ?string $etag): array
    {
        $config['__validated_at'] = time();

        if (is_string($etag) && $etag !== '') {
            $config['__etag'] = $etag;
        }

        return $config;
    }

    /**
     * @param  array<string, mixed>|null  $cached
     */
    private function cachedEtag(?array $cached): ?string
    {
        $etag = $cached['__etag'] ?? null;

        return is_string($etag) && $etag !== '' ? $etag : null;
    }

    /**
     * @param  array<string, mixed>  $cached
     */
    private function validatedRecently(array $cached): bool
    {
        $validatedAt = (int) ($cached['__validated_at'] ?? 0);

        return $validatedAt > 0 && (time() - $validatedAt) < self::REVALIDATE_INTERVAL;
    }

    private function requestConfig(?string $etag): Response
    {
        $headers = [
            'X-Agent-Version' => '1.1',
            'X-Agent-Domain' => $this->resolveAgentDomain(),
        ];

        if ($etag !== null) {
            $headers['If-None-Match'] = $etag;
        }

        return Http::withHeaders($headers)->get($this->resolveApiBase().'/v1/agent/config');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function domainMismatch(array $config): bool
    {
        $actual = $this->normalizeDomain($config['domain'] ?? null);
        $expected = $this->normalizeDomain($this->configuredDomain());

        if ($actual === null || $expected === null) {
            return false;
        }

        // Loopback and internal hostnames are not public identities; enforcing
        // them would trigger a keyless retry on every run for `localhost`
        // APP_URLs and similar development setups.
        if (
            ! str_contains($expected, '.')
            || in_array($expected, ['localhost', '127.0.0.1', '0.0.0.0', '[::1]'], true)
        ) {
            return false;
        }

        return $actual !== $expected;
    }

    /**
     * The domain the host app explicitly knows about.
     *
     * The machine hostname is deliberately excluded: it usually differs from
     * the public domain and would look like a mismatch on every run.
     */
    private function configuredDomain(): ?string
    {
        $appUrlHost = $this->resolveAppUrlHost();

        if ($appUrlHost !== null) {
            return $appUrlHost;
        }

        if (! empty($_SERVER['HTTP_HOST'])) {
            return (string) $_SERVER['HTTP_HOST'];
        }

        return null;
    }

    private function normalizeDomain(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $value = trim($value);
        $host = parse_url(str_contains($value, '://') ? $value : 'https://'.$value, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            $host = $value;
        }

        $host = strtolower(rtrim($host, '.'));

        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        $host = preg_replace('/:\d+$/', '', $host) ?? $host;

        return $host === '' ? null : $host;
    }

    public function resolveApiBase(): string
    {
        $cached = $this->readStaleCache();

        if ($cached !== null && isset($cached['__api_base_url'])) {
            return $cached['__api_base_url'];
        }

        return config('services.serverpulse.api_base', 'https://api.serverpulse.io');
    }

    public function resolveAgentDomain(): string
    {
        $appUrlHost = $this->resolveAppUrlHost();

        if ($appUrlHost !== null) {
            return $appUrlHost;
        }

        if (! empty($_SERVER['HTTP_HOST'])) {
            return $_SERVER['HTTP_HOST'];
        }

        $hostname = gethostname();

        if ($hostname !== false && $hostname !== '') {
            return $hostname;
        }

        return 'unknown';
    }

    /**
     * Derive the primary identifier host from the host app's configured URL.
     */
    private function resolveAppUrlHost(): ?string
    {
        $appUrl = config('app.url');

        if (! is_string($appUrl) || $appUrl === '') {
            return null;
        }

        $host = parse_url($appUrl, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return null;
        }

        return $host;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function stripMetaKeys(array $config): array
    {
        unset($config['api_key']);

        return array_filter(
            $config,
            static fn (mixed $value, int|string $key): bool => ! is_string($key) || ! str_starts_with($key, '__'),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    public function markDisabled(): void
    {
        $this->writeCache($this->withMeta(['enabled' => false], null));
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function remember(array $config): array
    {
        $this->resolved = true;
        $this->resolvedConfig = $config;

        return $this->stripMetaKeys($config);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readStaleCache(): ?array
    {
        $path = $this->resolveCachePath();

        if (! file_exists($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        $decoded = json_decode($contents, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function deleteCache(): void
    {
        $path = $this->resolveCachePath();

        if (file_exists($path)) {
            @unlink($path);
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function writeCache(array $config): void
    {
        unset($config['api_key']);

        $path = $this->resolveCachePath();
        $dir = dirname($path);

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $tempPath = $path.'.tmp';
        file_put_contents($tempPath, json_encode($config, JSON_UNESCAPED_SLASHES));
        rename($tempPath, $path);
    }
}
