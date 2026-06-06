<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
    public const CATALOG_KEY = 'products:catalog';

    public function index(Request $request): JsonResponse
    {
        $start = microtime(true);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $catalogHit = Cache::has(self::CATALOG_KEY);
        $catalog = Cache::remember(self::CATALOG_KEY, now()->addMinutes(10), function () {
            return Product::query()
                ->orderBy('id')
                ->get(['id', 'name', 'price'])
                ->keyBy('id')
                ->toArray();
        });

        $stock = Product::query()->pluck('stock', 'id');

        $products = [];
        foreach ($catalog as $id => $row) {
            $row['stock'] = (int) ($stock[$id] ?? 0);
            if ($request->boolean('in_stock') && $row['stock'] <= 0) {
                continue;
            }
            $products[] = $row;
        }

        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return response()->json([
            'catalog_source'   => $catalogHit ? 'redis-cache' : 'database',
            'db_queries'       => $queries,
            'response_time_ms' => round((microtime(true) - $start) * 1000, 3),
            'count'            => count($products),
            'data'             => $products,
        ]);
    }
}
