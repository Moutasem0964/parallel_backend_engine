<?php

namespace App\Http\Controllers;

use App\Services\LoadBalancerService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Jobs\ProcessOrder;
use App\Models\Product;
use Illuminate\Support\Str;

class LoadBalancerController extends Controller
{


    public function simulate(Request $request, LoadBalancerService $lb): JsonResponse
    {
        $count     = (int) $request->input('count', 100);
        $productId = (int) $request->input('product_id', 1);

        Product::where('id', $productId)->update(['stock' => $count + 100]);

        $lb->reset();

        for ($i = 0; $i < $count; $i++) {
            $node = $lb->route();
            ProcessOrder::dispatch(Str::uuid()->toString(), 1, [
                ['product_id' => $productId, 'quantity' => 1],
            ]);
        }

        return response()->json([
            'message'      => "Dispatched {$count} real orders through the load balancer",
            'distribution' => $lb->stats(),
            'next'         => 'GET /api/v1/lb/stats — orders process on the shared pool',
        ]);
    }

    public function stats(LoadBalancerService $lb): JsonResponse
    {
        return response()->json($lb->stats());
    }

    public function health(Request $request, LoadBalancerService $lb): JsonResponse
    {
        $lb->setHealth($request->input('node'), $request->boolean('healthy'));
        return response()->json($lb->stats());
    }

    public function reset(LoadBalancerService $lb): JsonResponse
    {
        $lb->reset();
        return response()->json(['status' => 'reset']);
    }
}
