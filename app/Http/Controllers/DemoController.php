<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessOrder;
use App\Models\BatchFailedRecord;
use App\Models\JobMetric;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Jobs\ChargePayment;
use App\Services\PaymentGatewayService;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

class DemoController extends Controller
{
    public function race(Request $request): JsonResponse
    {
        $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'concurrency' => 'required|integer|min:2|max:50',
            'set_stock' => 'nullable|integer|min:0',
        ]);

        $productId = $request->integer('product_id');
        $concurrency = $request->integer('concurrency');
        $setStock = $request->input('set_stock');

        if ($setStock !== null) {
            Product::where('id', $productId)->update(['stock' => $setStock]);
        }

        $dispatched = [];
        for ($i = 0; $i < $concurrency; $i++) {
            $orderRef = Str::uuid()->toString();
            ProcessOrder::dispatch($orderRef, 1, [
                ['product_id' => $productId, 'quantity' => 1],
            ]);
            $dispatched[] = $orderRef;
        }

        return response()->json([
            'message' => "Dispatched {$concurrency} concurrent orders for product {$productId}",
            'orders_dispatched' => count($dispatched),
            'next_step' => "Wait 3-5s then GET /api/v1/demo/race-result/{$productId}",
            'note' => 'Result endpoint compares completed_orders_for_product to initial_stock to detect oversell',
            'order_refs' => $dispatched,
        ], 202);
    }

    public function raceResult(int $productId): JsonResponse
    {
        $product = Product::findOrFail($productId);
        $orderCount = Order::whereHas('items', fn($q) => $q->where('product_id', $productId))
            ->where('status', Order::STATUS_COMPLETED)
            ->count();

        $oversold = $product->stock < 0;

        return response()->json([
            'product_id' => $productId,
            'final_stock' => $product->stock,
            'completed_orders' => $orderCount,
            'oversold' => $oversold
        ]);
    }

    public function duplicate(Request $request): JsonResponse
    {
        $request->validate([
            'product_id' => 'required|integer|exists:products,id',
        ]);

        $productId = $request->integer('product_id');
        $orderRef = Str::uuid()->toString();
        $items = [['product_id' => $productId, 'quantity' => 1]];

        ProcessOrder::dispatch($orderRef, 1, $items);
        ProcessOrder::dispatch($orderRef, 1, $items);

        return response()->json([
            'message' => "Dispatched ProcessOrder twice with same order_ref",
            'order_ref' => $orderRef,
        ], 202);
    }

    public function duplicateResult(string $orderRef): JsonResponse
    {
        $orders = Order::where('order_ref', $orderRef)->get();
        $expected = 1;
        $actual = $orders->count();

        return response()->json([
            'order_ref' => $orderRef,
            'expected_orders' => $expected,
            'actual_orders' => $actual,
            'idempotent' => $actual === $expected,
        ]);
    }
    public function deadlock(Request $request): JsonResponse
    {
        $request->validate([
            'product_a' => 'required|integer|exists:products,id',
            'product_b' => 'required|integer|exists:products,id|different:product_a',
            'pairs' => 'nullable|integer|min:1|max:20',
        ]);

        $productA = $request->integer('product_a');
        $productB = $request->integer('product_b');
        $pairs = $request->integer('pairs', 5);

        Product::where('id', $productA)->update(['stock' => 1000]);
        Product::where('id', $productB)->update(['stock' => 1000]);

        $dispatched = [];

        for ($i = 0; $i < $pairs; $i++) {
            $orderRefX = Str::uuid()->toString();
            ProcessOrder::dispatch($orderRefX, 1, [
                ['product_id' => $productA, 'quantity' => 1],
                ['product_id' => $productB, 'quantity' => 1],
            ]);
            $dispatched[] = ['order_ref' => $orderRefX, 'order_of_items' => 'A then B'];

            $orderRefY = Str::uuid()->toString();
            ProcessOrder::dispatch($orderRefY, 1, [
                ['product_id' => $productB, 'quantity' => 1],
                ['product_id' => $productA, 'quantity' => 1],
            ]);
            $dispatched[] = ['order_ref' => $orderRefY, 'order_of_items' => 'B then A'];
        }

        return response()->json([
            'message' => "Dispatched {$pairs} order pairs with reversed item ordering",
            'orders_dispatched' => count($dispatched),
            'product_a_id' => $productA,
            'product_b_id' => $productB,
            'orders' => $dispatched,
        ], 202);
    }
    public function capacity(Request $request): JsonResponse
    {
        $attempts = (int) $request->input('attempts', 12);
        Redis::del('cap:active', 'cap:samples', 'cap:throttled');

        for ($i = 0; $i < $attempts; $i++) {
            ChargePayment::dispatch('pay-' . Str::uuid()->toString());
        }

        return response()->json([
            'dispatched'    => $attempts,
            'gateway_limit' => PaymentGatewayService::MAX_CONCURRENT,
            'next'          => 'GET /api/v1/demo/capacity-result after ~5s',
        ]);
    }

    public function capacityResult(): JsonResponse
    {
        $samples = array_map('intval', Redis::lrange('cap:samples', 0, -1));
        $peak    = $samples ? max($samples) : 0;
        $limit   = PaymentGatewayService::MAX_CONCURRENT;

        return response()->json([
            'gateway_limit'             => $limit,
            'peak_concurrency_observed' => $peak,
            'charges_completed'         => count($samples),
            'throttled'                 => (int) Redis::get('cap:throttled'),
            'verdict'                   => $peak <= $limit
                ? "PASS — never exceeded {$limit} concurrent calls"
                : "FAIL — peak {$peak} exceeded {$limit}",
        ]);
    }
}
