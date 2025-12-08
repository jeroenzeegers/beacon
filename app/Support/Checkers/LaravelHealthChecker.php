<?php

declare(strict_types=1);

namespace App\Support\Checkers;

use App\Models\Monitor;
use App\Support\CheckResult;
use Illuminate\Support\Facades\Http;

class LaravelHealthChecker implements CheckerInterface
{
    /**
     * Expected health endpoint response format:
     * {
     *   "status": "healthy|degraded|unhealthy",
     *   "checks": {
     *     "database": { "status": "up|down", "latency_ms": 5 },
     *     "cache": { "status": "up|down", "driver": "redis" },
     *     "queue": { "status": "up|down", "pending_jobs": 10, "failed_jobs": 0 },
     *     "storage": { "status": "up|down", "free_space_mb": 1024 },
     *     "scheduler": { "status": "up|down", "last_run": "2025-12-08T10:00:00Z" },
     *     "redis": { "status": "up|down", "latency_ms": 1 }
     *   },
     *   "app": {
     *     "name": "My App",
     *     "environment": "production",
     *     "laravel_version": "12.0.0",
     *     "php_version": "8.4.0"
     *   }
     * }
     */
    public function check(Monitor $monitor): CheckResult
    {
        $options = $monitor->http_options ?? [];
        $headers = $options['headers'] ?? [];
        $authToken = $options['auth_token'] ?? null;
        $requiredChecks = $options['required_checks'] ?? [];

        if ($authToken) {
            $headers['Authorization'] = "Bearer {$authToken}";
        }

        $startTime = microtime(true);

        try {
            $response = Http::timeout($monitor->timeout)
                ->withHeaders($headers)
                ->get($monitor->target);

            $responseTime = (int) round((microtime(true) - $startTime) * 1000);
            $statusCode = $response->status();

            if ($statusCode !== 200) {
                return CheckResult::failure(
                    errorMessage: "Health endpoint returned status {$statusCode}",
                    responseTime: $responseTime,
                    statusCode: $statusCode,
                );
            }

            $data = $response->json();

            if (! is_array($data)) {
                return CheckResult::failure(
                    errorMessage: 'Invalid JSON response from health endpoint',
                    responseTime: $responseTime,
                    statusCode: $statusCode,
                );
            }

            return $this->evaluateHealthResponse($data, $responseTime, $statusCode, $requiredChecks);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $responseTime = (int) round((microtime(true) - $startTime) * 1000);

            return CheckResult::failure(
                errorMessage: 'Connection failed: '.$e->getMessage(),
                responseTime: $responseTime,
            );
        } catch (\Exception $e) {
            $responseTime = (int) round((microtime(true) - $startTime) * 1000);

            return CheckResult::failure(
                errorMessage: $e->getMessage(),
                responseTime: $responseTime,
            );
        }
    }

    public function supports(string $type): bool
    {
        return $type === Monitor::TYPE_LARAVEL_HEALTH;
    }

    private function evaluateHealthResponse(
        array $data,
        int $responseTime,
        int $statusCode,
        array $requiredChecks
    ): CheckResult {
        $overallStatus = $data['status'] ?? null;
        $checks = $data['checks'] ?? [];
        $appInfo = $data['app'] ?? [];

        $healthInfo = [
            'overall_status' => $overallStatus,
            'checks' => $this->processChecks($checks),
            'app' => $appInfo,
            'failed_checks' => [],
            'degraded_checks' => [],
        ];

        // Collect failed and degraded checks
        foreach ($checks as $name => $check) {
            $checkStatus = $check['status'] ?? 'unknown';
            if ($checkStatus === 'down' || $checkStatus === 'unhealthy') {
                $healthInfo['failed_checks'][] = $name;
            } elseif ($checkStatus === 'degraded') {
                $healthInfo['degraded_checks'][] = $name;
            }
        }

        // Check required checks if specified
        if (! empty($requiredChecks)) {
            $missingChecks = array_diff($requiredChecks, array_keys($checks));
            if (! empty($missingChecks)) {
                return CheckResult::failure(
                    errorMessage: 'Missing required checks: '.implode(', ', $missingChecks),
                    responseTime: $responseTime,
                    statusCode: $statusCode,
                    laravelHealthInfo: $healthInfo,
                );
            }

            // Check if any required check has failed
            $failedRequired = array_intersect($requiredChecks, $healthInfo['failed_checks']);
            if (! empty($failedRequired)) {
                return CheckResult::failure(
                    errorMessage: 'Required checks failed: '.implode(', ', $failedRequired),
                    responseTime: $responseTime,
                    statusCode: $statusCode,
                    laravelHealthInfo: $healthInfo,
                );
            }
        }

        // Evaluate overall status
        if ($overallStatus === 'unhealthy' || ! empty($healthInfo['failed_checks'])) {
            $failedNames = ! empty($healthInfo['failed_checks'])
                ? implode(', ', $healthInfo['failed_checks'])
                : 'unknown';

            return CheckResult::failure(
                errorMessage: "Health checks failed: {$failedNames}",
                responseTime: $responseTime,
                statusCode: $statusCode,
                laravelHealthInfo: $healthInfo,
            );
        }

        if ($overallStatus === 'degraded' || ! empty($healthInfo['degraded_checks'])) {
            $degradedNames = ! empty($healthInfo['degraded_checks'])
                ? implode(', ', $healthInfo['degraded_checks'])
                : 'unknown';

            return CheckResult::degraded(
                reason: "Health checks degraded: {$degradedNames}",
                responseTime: $responseTime,
                statusCode: $statusCode,
                laravelHealthInfo: $healthInfo,
            );
        }

        return CheckResult::success(
            responseTime: $responseTime,
            statusCode: $statusCode,
            laravelHealthInfo: $healthInfo,
        );
    }

    /**
     * @param  array<string, array>  $checks
     * @return array<string, array>
     */
    private function processChecks(array $checks): array
    {
        $processed = [];

        foreach ($checks as $name => $check) {
            $processed[$name] = [
                'status' => $check['status'] ?? 'unknown',
                'latency_ms' => $check['latency_ms'] ?? null,
                'message' => $check['message'] ?? null,
                'details' => array_diff_key($check, array_flip(['status', 'latency_ms', 'message'])),
            ];
        }

        return $processed;
    }
}
