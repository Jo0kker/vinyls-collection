<?php

use App\Http\Controllers\MailQueueMetricsController;
use App\Http\Controllers\SiteMetricsController;
use Illuminate\Support\Facades\Route;

Route::get('/internal/metrics/mail', MailQueueMetricsController::class);
Route::get('/internal/metrics/site', SiteMetricsController::class);
