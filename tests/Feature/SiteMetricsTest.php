<?php

use App\Http\Middleware\RecordSiteMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;

test('site metrics require the existing private bearer token', function () {
    $this->get('/api/internal/metrics/site')->assertNotFound();
    $this->withToken('incorrect')->get('/api/internal/metrics/site')->assertNotFound();
});

test('a failed forum post is counted without changing its response', function () {
    config()->set('observability.http_enabled', true);
    $request = Request::create('/forum/thread/12/post', 'POST');
    $request->setRouteResolver(fn () => Route::post('/forum/thread/{thread}/post', fn () => null));
    $fields = [];
    $pipe = new class($fields)
    {
        public function __construct(public array &$fields) {}

        public function hIncrBy(string $key, string $field, int $value): void
        {
            $this->fields[$field] = $value;
        }
    };
    $connection = Mockery::mock();
    $connection->shouldReceive('pipeline')->once()->andReturnUsing(fn ($callback) => $callback($pipe));
    Redis::shouldReceive('connection')->once()->andReturn($connection);

    $response = (new RecordSiteMetrics)->handle($request, fn () => response('failed', 500));

    expect($response->getStatusCode())->toBe(500)
        ->and($fields['requests:forum:POST:500'])->toBe(1)
        ->and($fields['duration_count:forum'])->toBe(1);
});

test('site metrics expose only aggregate HTTP and SQL values', function () {
    $connection = Mockery::mock();
    $connection->shouldReceive('hgetall')->once()->with(RecordSiteMetrics::REDIS_KEY)->andReturn([
        'requests:forum:POST:500' => 3,
        'duration_count:forum' => 3,
        'duration_sum_ms:forum' => 1500,
        'duration_bucket:forum:2' => 2,
        'duration_bucket:forum:4' => 1,
        'queries_count:forum' => 24,
        'queries_sum_ms:forum' => 750,
        'requests:private@example.com:POST:500' => 1,
    ]);
    Redis::shouldReceive('connection')->once()->andReturn($connection);

    $token = hash_hmac('sha256', 'vinyls-mail-queue-metrics-v1', config('app.key'));
    $response = $this->withToken($token)->get('/api/internal/metrics/site');

    $response->assertOk()
        ->assertSee('vinyls_http_metrics_available 1')
        ->assertSee('vinyls_http_requests_total{area="forum",method="POST",status="500"} 3', false)
        ->assertSee('vinyls_http_request_duration_seconds_bucket{area="forum",le="0.5"} 2', false)
        ->assertSee('vinyls_http_db_queries_total{area="forum"} 24', false)
        ->assertSee('vinyls_http_db_query_duration_seconds_total{area="forum"} 0.75', false)
        ->assertDontSee('private@example.com');
});
