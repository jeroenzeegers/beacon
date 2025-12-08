<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Monitor;
use App\Support\Checkers\LaravelHealthChecker;
use App\Support\CheckResult;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LaravelHealthCheckerTest extends TestCase
{
    private LaravelHealthChecker $checker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->checker = new LaravelHealthChecker;
    }

    public function test_supports_laravel_health_type(): void
    {
        $this->assertTrue($this->checker->supports(Monitor::TYPE_LARAVEL_HEALTH));
        $this->assertFalse($this->checker->supports(Monitor::TYPE_HTTP));
        $this->assertFalse($this->checker->supports(Monitor::TYPE_HTTPS));
        $this->assertFalse($this->checker->supports(Monitor::TYPE_TCP));
        $this->assertFalse($this->checker->supports(Monitor::TYPE_PING));
        $this->assertFalse($this->checker->supports(Monitor::TYPE_SSL_EXPIRY));
    }

    public function test_check_returns_success_for_healthy_response(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'healthy',
                'checks' => [
                    'database' => ['status' => 'up', 'latency_ms' => 5],
                    'cache' => ['status' => 'up', 'driver' => 'redis'],
                    'queue' => ['status' => 'up', 'pending_jobs' => 0],
                ],
                'app' => [
                    'name' => 'Test App',
                    'environment' => 'production',
                    'laravel_version' => '12.0.0',
                ],
            ], 200),
        ]);

        $monitor = $this->createMockMonitor();

        $result = $this->checker->check($monitor);

        $this->assertInstanceOf(CheckResult::class, $result);
        $this->assertTrue($result->isSuccessful());
        $this->assertNotNull($result->laravelHealthInfo);
        $this->assertEquals('healthy', $result->laravelHealthInfo['overall_status']);
        $this->assertEmpty($result->laravelHealthInfo['failed_checks']);
    }

    public function test_check_returns_failure_for_unhealthy_response(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'unhealthy',
                'checks' => [
                    'database' => ['status' => 'down', 'message' => 'Connection refused'],
                    'cache' => ['status' => 'up'],
                ],
            ], 200),
        ]);

        $monitor = $this->createMockMonitor();

        $result = $this->checker->check($monitor);

        $this->assertFalse($result->isSuccessful());
        $this->assertNotNull($result->errorMessage);
        $this->assertStringContainsString('database', $result->errorMessage);
        $this->assertContains('database', $result->laravelHealthInfo['failed_checks']);
    }

    public function test_check_returns_degraded_for_degraded_response(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'degraded',
                'checks' => [
                    'database' => ['status' => 'up'],
                    'cache' => ['status' => 'degraded', 'message' => 'High latency'],
                ],
            ], 200),
        ]);

        $monitor = $this->createMockMonitor();

        $result = $this->checker->check($monitor);

        $this->assertTrue($result->isDegraded());
        $this->assertContains('cache', $result->laravelHealthInfo['degraded_checks']);
    }

    public function test_check_returns_failure_for_non_200_status(): void
    {
        Http::fake([
            '*' => Http::response(['error' => 'Unauthorized'], 401),
        ]);

        $monitor = $this->createMockMonitor();

        $result = $this->checker->check($monitor);

        $this->assertFalse($result->isSuccessful());
        $this->assertStringContainsString('401', $result->errorMessage);
    }

    public function test_check_returns_failure_for_invalid_json(): void
    {
        Http::fake([
            '*' => Http::response('not json', 200),
        ]);

        $monitor = $this->createMockMonitor();

        $result = $this->checker->check($monitor);

        $this->assertFalse($result->isSuccessful());
        $this->assertStringContainsString('Invalid JSON', $result->errorMessage);
    }

    public function test_check_sends_auth_token_in_header(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'healthy',
                'checks' => [],
            ], 200),
        ]);

        $monitor = $this->createMockMonitor([
            'http_options' => [
                'auth_token' => 'secret-token-123',
                'required_checks' => [],
            ],
        ]);

        $this->checker->check($monitor);

        Http::assertSent(function ($request) {
            return $request->hasHeader('Authorization', 'Bearer secret-token-123');
        });
    }

    public function test_check_fails_when_required_checks_are_missing(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'healthy',
                'checks' => [
                    'database' => ['status' => 'up'],
                ],
            ], 200),
        ]);

        $monitor = $this->createMockMonitor([
            'http_options' => [
                'auth_token' => null,
                'required_checks' => ['database', 'cache', 'queue'],
            ],
        ]);

        $result = $this->checker->check($monitor);

        $this->assertFalse($result->isSuccessful());
        $this->assertStringContainsString('Missing required checks', $result->errorMessage);
        $this->assertStringContainsString('cache', $result->errorMessage);
        $this->assertStringContainsString('queue', $result->errorMessage);
    }

    public function test_check_fails_when_required_check_is_down(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'degraded',
                'checks' => [
                    'database' => ['status' => 'up'],
                    'cache' => ['status' => 'down'],
                    'queue' => ['status' => 'up'],
                ],
            ], 200),
        ]);

        $monitor = $this->createMockMonitor([
            'http_options' => [
                'auth_token' => null,
                'required_checks' => ['database', 'cache'],
            ],
        ]);

        $result = $this->checker->check($monitor);

        $this->assertFalse($result->isSuccessful());
        $this->assertStringContainsString('Required checks failed', $result->errorMessage);
        $this->assertStringContainsString('cache', $result->errorMessage);
    }

    public function test_check_captures_app_info(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'healthy',
                'checks' => [],
                'app' => [
                    'name' => 'My Laravel App',
                    'environment' => 'production',
                    'laravel_version' => '12.5.0',
                    'php_version' => '8.4.0',
                ],
            ], 200),
        ]);

        $monitor = $this->createMockMonitor();

        $result = $this->checker->check($monitor);

        $this->assertTrue($result->isSuccessful());
        $this->assertEquals('My Laravel App', $result->laravelHealthInfo['app']['name']);
        $this->assertEquals('production', $result->laravelHealthInfo['app']['environment']);
        $this->assertEquals('12.5.0', $result->laravelHealthInfo['app']['laravel_version']);
    }

    public function test_check_handles_connection_failure(): void
    {
        Http::fake([
            '*' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
            },
        ]);

        $monitor = $this->createMockMonitor();

        $result = $this->checker->check($monitor);

        $this->assertFalse($result->isSuccessful());
        $this->assertStringContainsString('Connection failed', $result->errorMessage);
    }

    public function test_check_processes_check_details(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'healthy',
                'checks' => [
                    'database' => [
                        'status' => 'up',
                        'latency_ms' => 15,
                        'connection' => 'mysql',
                        'database' => 'app_production',
                    ],
                    'queue' => [
                        'status' => 'up',
                        'pending_jobs' => 42,
                        'failed_jobs' => 3,
                        'driver' => 'redis',
                    ],
                ],
            ], 200),
        ]);

        $monitor = $this->createMockMonitor();

        $result = $this->checker->check($monitor);

        $this->assertTrue($result->isSuccessful());

        $dbCheck = $result->laravelHealthInfo['checks']['database'];
        $this->assertEquals('up', $dbCheck['status']);
        $this->assertEquals(15, $dbCheck['latency_ms']);
        $this->assertEquals('mysql', $dbCheck['details']['connection']);

        $queueCheck = $result->laravelHealthInfo['checks']['queue'];
        $this->assertEquals(42, $queueCheck['details']['pending_jobs']);
        $this->assertEquals(3, $queueCheck['details']['failed_jobs']);
    }

    public function test_check_includes_response_time(): void
    {
        Http::fake([
            '*' => Http::response([
                'status' => 'healthy',
                'checks' => [],
            ], 200),
        ]);

        $monitor = $this->createMockMonitor();

        $result = $this->checker->check($monitor);

        $this->assertNotNull($result->responseTime);
        $this->assertGreaterThanOrEqual(0, $result->responseTime);
    }

    public function test_laravel_health_type_exists_in_available_types(): void
    {
        $types = Monitor::getAvailableTypes();

        $this->assertArrayHasKey(Monitor::TYPE_LARAVEL_HEALTH, $types);
        $this->assertEquals('Laravel Health', $types[Monitor::TYPE_LARAVEL_HEALTH]);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createMockMonitor(array $overrides = []): Monitor
    {
        $defaults = [
            'target' => 'https://example.com/health',
            'timeout' => 30,
            'type' => Monitor::TYPE_LARAVEL_HEALTH,
            'http_options' => [
                'auth_token' => null,
                'required_checks' => [],
            ],
        ];

        $attributes = array_merge($defaults, $overrides);

        $monitor = new Monitor;
        $monitor->forceFill($attributes);

        return $monitor;
    }
}
