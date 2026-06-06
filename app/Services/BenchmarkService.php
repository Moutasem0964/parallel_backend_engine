<?php

namespace App\Services;

use App\Jobs\ProcessOrder;
use App\Models\JobMetric;
use App\Models\Product;
use Illuminate\Support\Str;

class BenchmarkService
{
    public function dispatchContended(int $productId, int $count): void
    {
        JobMetric::truncate();
        Product::where('id', $productId)->update(['stock' => $count + 1000]);

        for ($i = 0; $i < $count; $i++) {
            ProcessOrder::dispatch(Str::uuid()->toString(), 1, [
                ['product_id' => $productId, 'quantity' => 1],
            ]);
        }
    }

    public function dispatchSpread(int $count, array $productIds): void
    {
        JobMetric::truncate();
        Product::whereIn('id', $productIds)->update(['stock' => $count + 1000]);

        $n = count($productIds);
        for ($i = 0; $i < $count; $i++) {
            ProcessOrder::dispatch(Str::uuid()->toString(), 1, [
                ['product_id' => $productIds[$i % $n], 'quantity' => 1],
            ]);
        }
    }

    public function report(): array
    {
        $durations = JobMetric::where('job_class', ProcessOrder::class)
            ->where('succeeded', true)
            ->orderBy('duration_ms')
            ->pluck('duration_ms')
            ->map(fn($d) => (float) $d)
            ->all();

        $n = count($durations);
        if ($n === 0) {
            return ['samples' => 0, 'note' => 'no completed jobs yet — wait for the queue to drain'];
        }

        return [
            'samples' => $n,
            'avg_ms'  => round(array_sum($durations) / $n, 2),
            'p95_ms'  => round($durations[(int) floor(0.95 * ($n - 1))], 2),
            'min_ms'  => round($durations[0], 2),
            'max_ms'  => round($durations[$n - 1], 2),
        ];
    }
}
