<?php

use App\Http\Controllers\MailQueueMetricsController;
use Illuminate\Support\Facades\Route;

Route::get('/internal/metrics/mail', MailQueueMetricsController::class);
