<?php

use Illuminate\Support\Facades\DB;

test('mail queue metrics require the bearer token', function () {
    $this->get('/api/internal/metrics/mail')->assertNotFound();
    $this->withToken('incorrect')->get('/api/internal/metrics/mail')->assertNotFound();
});

test('mail queue metrics expose pending, age and failed counts without job data', function () {
    $now = now()->timestamp;
    DB::table('jobs')->insert([
        'queue' => 'mail',
        'payload' => '{"private":"do-not-expose"}',
        'attempts' => 0,
        'available_at' => $now,
        'created_at' => $now - 420,
    ]);
    DB::table('jobs')->insert([
        'queue' => 'default',
        'payload' => '{}',
        'attempts' => 0,
        'available_at' => $now,
        'created_at' => $now - 1000,
    ]);

    $token = hash_hmac('sha256', 'vinyls-mail-queue-metrics-v1', config('app.key'));
    $response = $this->withToken($token)->get('/api/internal/metrics/mail');

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/plain; version=0.0.4; charset=UTF-8')
        ->assertSee('vinyls_mail_queue_pending 1')
        ->assertSee('vinyls_mail_queue_oldest_age_seconds 420')
        ->assertSee('vinyls_mail_queue_failed 0')
        ->assertDontSee('do-not-expose');
});
