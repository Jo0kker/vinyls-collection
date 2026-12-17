<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class MailQueueMetricsController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $key = config('app.key');
        $provided = $request->bearerToken();
        $expected = is_string($key) && strlen($key) >= 32
            ? hash_hmac('sha256', 'vinyls-mail-queue-metrics-v1', $key)
            : null;

        abort_unless(
            $expected !== null
                && is_string($provided)
                && hash_equals($expected, $provided),
            404,
        );

        $queue = DB::table('jobs')
            ->where('queue', 'mail')
            ->selectRaw('count(*) as pending, min(created_at) as oldest')
            ->first();
        $failed = DB::table('failed_jobs')->where('queue', 'mail')->count();
        $oldestAge = $queue->oldest === null
            ? 0
            : max(0, now()->timestamp - (int) $queue->oldest);

        return response(implode("\n", [
            '# HELP vinyls_mail_queue_pending Jobs currently in the mail queue.',
            '# TYPE vinyls_mail_queue_pending gauge',
            'vinyls_mail_queue_pending '.(int) $queue->pending,
            '# HELP vinyls_mail_queue_oldest_age_seconds Age of the oldest queued mail job.',
            '# TYPE vinyls_mail_queue_oldest_age_seconds gauge',
            'vinyls_mail_queue_oldest_age_seconds '.$oldestAge,
            '# HELP vinyls_mail_queue_failed Failed mail jobs awaiting investigation.',
            '# TYPE vinyls_mail_queue_failed gauge',
            'vinyls_mail_queue_failed '.$failed,
            '',
        ]), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
