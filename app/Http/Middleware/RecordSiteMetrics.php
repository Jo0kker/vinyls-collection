<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class RecordSiteMetrics
{
    public const REDIS_KEY = 'vinyls:site:http-metrics:v1';

    public const DURATION_BUCKETS = [0.1, 0.25, 0.5, 1, 2, 5, 10, 30];

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('observability.http_enabled') || $request->is('api/internal/metrics/*')) {
            return $next($request);
        }

        $started = microtime(true);
        $queryCount = 0;
        $queryDurationMs = 0;
        $response = null;
        $exception = null;

        DB::listen(function (QueryExecuted $query) use (&$queryCount, &$queryDurationMs): void {
            $queryCount++;
            $queryDurationMs += $query->time;
        });

        try {
            $response = $next($request);

            return $response;
        } catch (Throwable $error) {
            $exception = $error;

            throw $error;
        } finally {
            $area = $this->area($request);
            $method = in_array($request->method(), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)
                ? $request->method() : 'OTHER';
            $status = $response?->getStatusCode()
                ?? ($exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500);
            $durationMs = max(0, (int) round((microtime(true) - $started) * 1000));
            $durationSeconds = $durationMs / 1000;
            $bucket = count(self::DURATION_BUCKETS);

            foreach (self::DURATION_BUCKETS as $index => $upperBound) {
                if ($durationSeconds <= $upperBound) {
                    $bucket = $index;
                    break;
                }
            }

            try {
                Redis::connection()->pipeline(function ($pipe) use (
                    $area, $method, $status, $durationMs, $bucket, $queryCount, $queryDurationMs,
                ): void {
                    $pipe->hIncrBy(self::REDIS_KEY, "requests:$area:$method:$status", 1);
                    $pipe->hIncrBy(self::REDIS_KEY, "duration_count:$area", 1);
                    $pipe->hIncrBy(self::REDIS_KEY, "duration_sum_ms:$area", $durationMs);
                    $pipe->hIncrBy(self::REDIS_KEY, "duration_bucket:$area:$bucket", 1);
                    $pipe->hIncrBy(self::REDIS_KEY, "queries_count:$area", $queryCount);
                    $pipe->hIncrBy(self::REDIS_KEY, "queries_sum_ms:$area", (int) round($queryDurationMs));
                });
            } catch (Throwable) {
                // Telemetry must not turn a working request into an error.
            }
        }
    }

    private function area(Request $request): string
    {
        $uri = $request->route()?->uri() ?? '';
        $first = explode('/', $uri, 2)[0];

        return match ($first) {
            'forum' => 'forum',
            'login', 'logout', 'register', 'forgot-password', 'reset-password', 'verify-email', 'email' => 'auth',
            'vinyles', 'catalogue' => 'vinyls',
            'collections', 'collectors' => 'collections',
            'support' => 'support',
            'admin' => 'admin',
            'api' => 'api',
            default => 'other',
        };
    }
}
