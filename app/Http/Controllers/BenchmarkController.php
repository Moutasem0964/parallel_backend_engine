<?php

namespace App\Http\Controllers;

use App\Services\BenchmarkService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class BenchmarkController extends Controller
{
    public function contended(Request $request, BenchmarkService $svc): JsonResponse
    {
        $count = (int) $request->input('count', 1000);
        $svc->dispatchContended((int) $request->input('product_id', 1), $count);
        return response()->json([
            'scenario' => 'contended (one product)',
            'dispatched' => $count,
            'next' => 'wait for /system/queue depth 0, then GET /api/v1/benchmark/report'
        ]);
    }

    public function spread(Request $request, BenchmarkService $svc): JsonResponse
    {
        $count    = (int) $request->input('count', 1000);
        $products = $request->input('products', [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]);
        $svc->dispatchSpread($count, $products);
        return response()->json([
            'scenario' => 'spread (' . count($products) . ' products)',
            'dispatched' => $count,
            'next' => 'wait for /system/queue depth 0, then GET /api/v1/benchmark/report'
        ]);
    }

    public function report(BenchmarkService $svc): JsonResponse
    {
        return response()->json($svc->report());
    }
}
