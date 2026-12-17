<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RecordSiteMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SiteMetricsController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $key = config('app.key');
        $provided = $request->bearerToken();
        $expected = is_string($key) && strlen($key) >= 32
            ? hash_hmac('sha256', 'vinyls-mail-queue-metrics-v1', $key)
            : null;

        abort_unless(
            $expected !== null && is_string($provided) && hash_equals($expected, $provided),
            404,
        );

        $lines = [
            '# HELP vinyls_http_metrics_available Whether HTTP counters can be read from Redis.',
            '# TYPE vinyls_http_metrics_available gauge',
        ];

        try {
            $counters = Redis::connection()->hgetall(RecordSiteMetrics::REDIS_KEY);
            $lines[] = 'vinyls_http_metrics_available 1';
            $this->addHttpMetrics($lines, is_array($counters) ? $counters : []);
        } catch (Throwable) {
            $lines[] = 'vinyls_http_metrics_available 0';
        }

        $this->addPulseMetrics($lines);
        $this->addDatabaseMetrics($lines);

        return response(implode("\n", [...$lines, '']), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function addHttpMetrics(array &$lines, array $counters): void
    {
        $lines[] = '# HELP vinyls_http_requests_total Laravel requests by area, method and HTTP status.';
        $lines[] = '# TYPE vinyls_http_requests_total counter';

        $areas = [];
        foreach ($counters as $field => $value) {
            if (preg_match('/^requests:(forum|auth|vinyls|collections|support|admin|api|other):(GET|POST|PUT|PATCH|DELETE|OTHER):([1-5][0-9][0-9])$/', $field, $parts)) {
                $areas[$parts[1]] = true;
                $lines[] = sprintf(
                    'vinyls_http_requests_total{area="%s",method="%s",status="%s"} %d',
                    $parts[1], $parts[2], $parts[3], (int) $value,
                );
            }
        }

        $lines[] = '# HELP vinyls_http_request_duration_seconds Request duration, including database time.';
        $lines[] = '# TYPE vinyls_http_request_duration_seconds histogram';
        foreach (array_keys($areas) as $area) {
            $cumulative = 0;
            foreach (RecordSiteMetrics::DURATION_BUCKETS as $index => $upperBound) {
                $cumulative += (int) ($counters["duration_bucket:$area:$index"] ?? 0);
                $lines[] = sprintf(
                    'vinyls_http_request_duration_seconds_bucket{area="%s",le="%s"} %d',
                    $area, $upperBound, $cumulative,
                );
            }
            $count = (int) ($counters["duration_count:$area"] ?? 0);
            $lines[] = "vinyls_http_request_duration_seconds_bucket{area=\"$area\",le=\"+Inf\"} $count";
            $lines[] = "vinyls_http_request_duration_seconds_count{area=\"$area\"} $count";
            $lines[] = 'vinyls_http_request_duration_seconds_sum{area="'.$area.'"} '
                .$this->seconds($counters["duration_sum_ms:$area"] ?? 0);
        }

        $lines[] = '# HELP vinyls_http_db_queries_total SQL queries executed during Laravel requests.';
        $lines[] = '# TYPE vinyls_http_db_queries_total counter';
        $lines[] = '# HELP vinyls_http_db_query_duration_seconds_total Time spent executing SQL during Laravel requests.';
        $lines[] = '# TYPE vinyls_http_db_query_duration_seconds_total counter';
        foreach (array_keys($areas) as $area) {
            $lines[] = 'vinyls_http_db_queries_total{area="'.$area.'"} '
                .(int) ($counters["queries_count:$area"] ?? 0);
            $lines[] = 'vinyls_http_db_query_duration_seconds_total{area="'.$area.'"} '
                .$this->seconds($counters["queries_sum_ms:$area"] ?? 0);
        }
    }

    private function addPulseMetrics(array &$lines): void
    {
        $lines[] = '# HELP vinyls_pulse_events_last_hour Exceptions and slow operations recorded in the last hour.';
        $lines[] = '# TYPE vinyls_pulse_events_last_hour gauge';
        $lines[] = '# TYPE vinyls_pulse_metrics_available gauge';

        try {
            $counts = DB::table('pulse_entries')
                ->where('timestamp', '>=', now()->timestamp - 3600)
                ->whereIn('type', ['exception', 'slow_query', 'slow_request'])
                ->select('type')
                ->selectRaw('count(*) as total')
                ->groupBy('type')
                ->pluck('total', 'type');
            $lines[] = 'vinyls_pulse_metrics_available 1';
            foreach (['exception', 'slow_query', 'slow_request'] as $type) {
                $lines[] = 'vinyls_pulse_events_last_hour{type="'.$type.'"} '.(int) ($counts[$type] ?? 0);
            }
        } catch (Throwable) {
            $lines[] = 'vinyls_pulse_metrics_available 0';
        }
    }

    private function addDatabaseMetrics(array &$lines): void
    {
        $lines[] = '# HELP vinyls_database_stats_available Whether PostgreSQL statistics can be read.';
        $lines[] = '# TYPE vinyls_database_stats_available gauge';

        try {
            $stats = DB::selectOne('select numbackends, xact_commit, xact_rollback, deadlocks, blks_hit, blks_read, temp_files from pg_stat_database where datname = current_database()');
            if ($stats === null) {
                $lines[] = 'vinyls_database_stats_available 0';

                return;
            }

            $lines[] = 'vinyls_database_stats_available 1';
            $lines[] = '# TYPE vinyls_database_connections gauge';
            $lines[] = 'vinyls_database_connections '.(int) $stats->numbackends;
            $lines[] = '# TYPE vinyls_database_transactions_total counter';
            $lines[] = 'vinyls_database_transactions_total{result="commit"} '.(int) $stats->xact_commit;
            $lines[] = 'vinyls_database_transactions_total{result="rollback"} '.(int) $stats->xact_rollback;
            $lines[] = '# TYPE vinyls_database_deadlocks_total counter';
            $lines[] = 'vinyls_database_deadlocks_total '.(int) $stats->deadlocks;
            $lines[] = '# TYPE vinyls_database_blocks_total counter';
            $lines[] = 'vinyls_database_blocks_total{source="cache"} '.(int) $stats->blks_hit;
            $lines[] = 'vinyls_database_blocks_total{source="disk"} '.(int) $stats->blks_read;
            $lines[] = '# TYPE vinyls_database_temp_files_total counter';
            $lines[] = 'vinyls_database_temp_files_total '.(int) $stats->temp_files;
        } catch (Throwable) {
            $lines[] = 'vinyls_database_stats_available 0';
        }
    }

    private function seconds(mixed $milliseconds): string
    {
        return rtrim(rtrim(sprintf('%.3f', (int) $milliseconds / 1000), '0'), '.') ?: '0';
    }
}
