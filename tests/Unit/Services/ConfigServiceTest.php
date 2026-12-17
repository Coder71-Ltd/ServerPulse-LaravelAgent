<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use ServerPulse\Agent\Services\ConfigService;

uses(TestCase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'services.serverpulse.api_base' => 'https://test.example.com',
    ]);
});

function writeTestCache(array $data, ?int $mtimeAgo = null): void
{
    $dir = dirname(tempCachePath());
    if (! is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    file_put_contents(tempCachePath(), json_encode($data));
    if ($mtimeAgo !== null) {
        touch(tempCachePath(), time() - $mtimeAgo);
    }
}

function cleanTestCache(): void
{
    $path = tempCachePath();
    if (file_exists($path)) {
        unlink($path);
    }
}

beforeEach(function () {
    cleanTestCache();
});

afterEach(function () {
    cleanTestCache();
});

it('returns a recently validated cache without contacting the API', function () {
    $cached = [
        'enabled' => true,
        'log_paths' => [['label' => 'app', 'path' => '/var/log/app.log']],
        'git_paths' => [],
        'collect' => ['server' => false],
        '__validated_at' => time(),
    ];
    writeTestCache($cached);

    $service = new ConfigService(tempCachePath());
    $result = $service->get();

    expect($result)->toBe([
        'enabled' => true,
        'log_paths' => [['label' => 'app', 'path' => '/var/log/app.log']],
        'git_paths' => [],
        'collect' => ['server' => false],
    ]);
    Http::assertNothingSent();
});

it('revalidates an old cache and keeps it on HTTP 304', function () {
    $cached = [
        'enabled' => true,
        'log_channels' => ['sms'],
        'log_paths' => [],
        'git_paths' => [],
        'collect' => [],
        '__validated_at' => time() - 31,
        '__etag' => '"v1"',
    ];
    writeTestCache($cached);

    Http::fake([
        'test.example.com/*' => Http::response(null, 304),
    ]);

    $service = new ConfigService(tempCachePath());
    $result = $service->get();

    expect($result['log_channels'])->toBe(['sms']);

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://test.example.com/v1/agent/config'
            && $request->header('If-None-Match')[0] === '"v1"';
    });

    $cachedContents = json_decode(file_get_contents(tempCachePath()), true);
    expect($cachedContents['__validated_at'])->toBeGreaterThan(time() - 5);
    expect($cachedContents['log_channels'])->toBe(['sms']);
});

it('fetches from the API, stores the etag and hides meta keys', function () {
    $apiResponse = [
        'enabled' => true,
        'project_id' => 'proj_1',
        'domain' => 'example.com',
        'log_channels' => ['sms'],
        'log_paths' => [['label' => 'laravel', 'path' => '/var/www/storage/logs/laravel.log']],
        'git_paths' => [['label' => 'main', 'path' => '/var/www']],
        'collect' => ['server' => true],
    ];

    Http::fake([
        'test.example.com/*' => Http::response($apiResponse, 200, ['ETag' => '"v2"']),
    ]);
    config(['app.url' => 'https://example.com']);

    $service = new ConfigService(tempCachePath());
    $result = $service->get();

    expect($result)->toBe($apiResponse);
    expect($result)->not->toHaveKey('__etag');
    expect($result)->not->toHaveKey('__validated_at');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://test.example.com/v1/agent/config'
            && $request->method() === 'GET'
            && $request->header('X-Agent-Version')[0] === '1.1'
            && is_string($request->header('X-Agent-Domain')[0] ?? null)
            && ! isset($request->header('X-API-Key')[0]);
    });

    $cachedContents = json_decode(file_get_contents(tempCachePath()), true);
    expect($cachedContents)->toMatchArray($apiResponse);
    expect($cachedContents['__etag'])->toBe('"v2"');
    expect($cachedContents['__validated_at'])->toBeInt();
});

it('ignores and strips an api_key supplied by an older server', function () {
    Http::fake([
        'test.example.com/*' => Http::response([
            'enabled' => true,
            'domain' => 'example.com',
            'api_key' => 'server_supplied_key',
            'log_channels' => ['sms'],
        ], 200),
    ]);
    config(['app.url' => 'https://example.com']);

    $service = new ConfigService(tempCachePath());
    $result = $service->get();

    expect($result)->not->toHaveKey('api_key');
    expect($result['log_channels'])->toBe(['sms']);

    $cached = json_decode(file_get_contents(tempCachePath()), true);
    expect($cached)->not->toHaveKey('api_key');
});

it('strips a legacy cached api_key on revalidation', function () {
    writeTestCache([
        'enabled' => true,
        'api_key' => 'legacy_cached_key',
        'domain' => 'example.com',
        'log_channels' => ['sms'],
        '__validated_at' => time() - 31,
        '__etag' => '"v3"',
    ]);
    config(['app.url' => 'https://example.com']);

    Http::fake([
        'test.example.com/*' => Http::response(null, 304),
    ]);

    $service = new ConfigService(tempCachePath());
    $result = $service->get();

    expect($result)->not->toHaveKey('api_key');

    $cached = json_decode(file_get_contents(tempCachePath()), true);
    expect($cached)->not->toHaveKey('api_key');
});

it('does not cache a configuration for a different domain', function () {
    Http::fake([
        'test.example.com/*' => Http::response([
            'enabled' => true,
            'domain' => 'admin.example.com',
            'log_channels' => [],
        ], 200),
    ]);
    config(['app.url' => 'https://example.com']);

    $service = new ConfigService(tempCachePath());
    $result = $service->get();

    expect($result['enabled'])->toBeTrue();
    expect($result['log_channels'])->toBe([]);
    expect(file_exists(tempCachePath()))->toBeFalse();
});

it('writes disabled config and returns it on HTTP 410', function () {
    Http::fake([
        'test.example.com/*' => Http::response(['error' => 'agent_disabled'], 410),
    ]);

    $service = new ConfigService(tempCachePath());
    $result = $service->get();

    expect($result['enabled'])->toBeFalse();

    $cached = json_decode(file_get_contents(tempCachePath()), true);
    expect($cached['enabled'])->toBeFalse();
});

it('uses stale cache when API throws a network error', function () {
    $staleCache = [
        'enabled' => true,
        'log_paths' => [['label' => 'old', 'path' => '/old/path']],
        'git_paths' => [],
        'collect' => [],
        '__validated_at' => time() - 400,
    ];
    writeTestCache($staleCache);

    Http::fake([
        'test.example.com/*' => function () {
            throw new Exception('Connection refused');
        },
    ]);

    $service = new ConfigService(tempCachePath());
    $result = $service->get();

    expect($result['log_paths'])->toBe([['label' => 'old', 'path' => '/old/path']]);
});

it('uses stale cache on a transient server error instead of empty defaults', function () {
    $staleCache = [
        'enabled' => true,
        'log_channels' => ['sms'],
        'log_paths' => [],
        'git_paths' => [],
        'collect' => [],
        '__validated_at' => time() - 400,
    ];
    writeTestCache($staleCache);

    Http::fake([
        'test.example.com/*' => Http::response(['error' => 'rate limited'], 429),
    ]);

    $service = new ConfigService(tempCachePath());
    $result = $service->get();

    expect($result['log_channels'])->toBe(['sms']);
});

it('uses fallback defaults when no cache and the API fails', function () {
    Http::fake([
        'test.example.com/*' => Http::response(null, 500),
    ]);

    $service = new ConfigService(tempCachePath());
    $result = $service->get();

    expect($result['enabled'])->toBeTrue();
    expect($result['log_channels'])->toBe([]);
    expect($result['log_paths'])->toBe([]);
    expect($result['git_paths'])->toBe([]);
    expect($result['collect'])->toHaveKeys(['server', 'web', 'php', 'database', 'git', 'logs', 'security', 'laravel', 'domain']);
});

it('revalidates the next call after the short interval', function () {
    $cached = ['enabled' => true, 'log_channels' => ['sms'], 'log_paths' => [], 'git_paths' => [], 'collect' => []];

    writeTestCache($cached + ['__validated_at' => time() - 31]);
    $first = new ConfigService(tempCachePath());

    $apiResponse = ['enabled' => true, 'domain' => 'example.com', 'log_channels' => ['sms', 'daily'], 'log_paths' => [], 'git_paths' => [], 'collect' => []];
    Http::fake([
        'test.example.com/*' => Http::response($apiResponse, 200),
    ]);
    config(['app.url' => 'https://example.com']);

    $result = $first->get();

    expect($result['log_channels'])->toBe(['sms', 'daily']);
    Http::assertSentCount(1);
});

it('marks the agent as disabled without contacting the API', function () {
    $service = new ConfigService(tempCachePath());
    $service->markDisabled();

    $cached = json_decode(file_get_contents(tempCachePath()), true);
    expect($cached['enabled'])->toBeFalse();

    $result = $service->get();
    expect($result['enabled'])->toBeFalse();
    Http::assertNothingSent();
});

it('resolves agent domain from app.url host first', function () {
    config(['app.url' => 'https://client-site.com']);
    $_SERVER['HTTP_HOST'] = 'example.com';

    $service = new ConfigService(tempCachePath());

    expect($service->resolveAgentDomain())->toBe('client-site.com');

    unset($_SERVER['HTTP_HOST']);
});

it('falls back to HTTP_HOST when app.url has no host', function () {
    config(['app.url' => null]);
    $_SERVER['HTTP_HOST'] = 'example.com';

    $service = new ConfigService(tempCachePath());

    expect($service->resolveAgentDomain())->toBe('example.com');

    unset($_SERVER['HTTP_HOST']);
});

it('never sends an api key header', function () {
    config(['services.serverpulse.api_key' => 'should_be_ignored']);

    Http::fake([
        'test.example.com/*' => Http::response(['enabled' => true], 200),
    ]);

    $service = new ConfigService(tempCachePath());
    $service->get();

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://test.example.com/v1/agent/config'
            && ! isset($request->header('X-API-Key')[0]);
    });
});
