<?php

use App\Http\Controllers\DemoController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SystemController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\LoadBalancerController;
use App\Http\Controllers\BenchmarkController;




Route::prefix('v1')->group(function () {
    Route::get('/products', [ProductController::class, 'index']);

    Route::post('/orders', [OrderController::class, 'store']);

    Route::post('/demo/race', [DemoController::class, 'race']);
    Route::get('/demo/race-result/{productId}', [DemoController::class, 'raceResult']);
    Route::post('/demo/duplicate', [DemoController::class, 'duplicate']);
    Route::get('/demo/duplicate-result/{orderRef}', [DemoController::class, 'duplicateResult']);
    Route::post('/demo/deadlock', [DemoController::class, 'deadlock']);

    Route::get('/system/metrics', [SystemController::class, 'metrics']);
    Route::get('/system/queue', [SystemController::class, 'queue']);

    Route::post('/reports/daily/{date}', [ReportController::class, 'generate']);
    Route::get('/reports/daily/{date}', [ReportController::class, 'show']);

    Route::post('/system/reset', [SystemController::class, 'reset']);
    Route::post('/system/reset-with-batch', [SystemController::class, 'resetWithBatch']);

    Route::post('/demo/capacity',        [DemoController::class, 'capacity']);
    Route::get('/demo/capacity-result',  [DemoController::class, 'capacityResult']);


    Route::post('/lb/simulate', [LoadBalancerController::class, 'simulate']);
    Route::get('/lb/stats',     [LoadBalancerController::class, 'stats']);
    Route::post('/lb/health',   [LoadBalancerController::class, 'health']);
    Route::post('/lb/reset',    [LoadBalancerController::class, 'reset']);


    Route::post('/benchmark/contended', [BenchmarkController::class, 'contended']);
    Route::post('/benchmark/spread',    [BenchmarkController::class, 'spread']);
    Route::get('/benchmark/report',     [BenchmarkController::class, 'report']);
});
