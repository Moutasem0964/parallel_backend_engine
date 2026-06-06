<?php

namespace App\Http\Controllers;

use App\Models\JobMetric;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Cache;

class SystemController extends Controller
{
    public function metrics(): JsonResponse
    {
        $metrics = JobMetric::query()
            ->selectRaw('
            job_class,
            COUNT(*) as samples,
            ROUND(AVG(duration_ms), 2) as avg_ms,
            ROUND(MIN(duration_ms), 2) as min_ms,
            ROUND(MAX(duration_ms), 2) as max_ms,
            ROUND(IFNULL(STDDEV(duration_ms), 0), 2) as stddev_ms,
            CAST(SUM(CASE WHEN succeeded = 1 THEN 1 ELSE 0 END) AS UNSIGNED) as succeeded_count,
            CAST(SUM(CASE WHEN succeeded = 0 THEN 1 ELSE 0 END) AS UNSIGNED) as failed_count
        ')
            ->groupBy('job_class')
            ->get();

        return response()->json([
            'metrics'       => $metrics,
            'worker_memory' => $this->workerMemory(),
        ]);
    }

    private function workerMemory(): array
    {
        $script = base_path('scripts/worker_memory.ps1');
        $cmd = 'powershell -NoProfile -ExecutionPolicy Bypass -File "' . $script . '" 2>&1';
        $out = @shell_exec($cmd);

        if (!is_string($out) || trim($out) === '') {
            return ['available' => false, 'reason' => 'no output — shell_exec disabled or no workers running'];
        }

        $data = json_decode(trim($out), true);
        if (!is_array($data)) {
            return ['available' => false, 'reason' => 'json parse failed', 'raw' => $out];
        }
        if (isset($data['pid'])) {
            $data = [$data];
        }

        $workers = array_map(function ($w) {
            return [
                'pid'            => (int) $w['pid'],
                'working_set_mb' => round(((int) $w['working_set']) / 1048576, 2),
                'private_ws_mb'  => isset($w['private_ws']) && $w['private_ws'] !== null
                    ? round(((int) $w['private_ws']) / 1048576, 2)
                    : null,
            ];
        }, $data);

        return [
            'available'            => true,
            'worker_count'         => count($workers),
            'total_working_set_mb' => round(array_sum(array_column($workers, 'working_set_mb')), 2),
            'total_private_ws_mb'  => round(array_sum(array_filter(array_column($workers, 'private_ws_mb'))), 2),
            'workers'              => $workers,
        ];
    }

    public function queue(): JsonResponse
    {
        $queueDepth = Redis::llen('queues:default');
        $delayedDepth = Redis::zcard('queues:default:delayed');
        $reservedDepth = Redis::zcard('queues:default:reserved');
        $failedJobs = DB::table('failed_jobs')->count();

        return response()->json([
            'redis_queue_depth' => $queueDepth,
            'redis_delayed_depth' => $delayedDepth,
            'redis_reserved_depth' => $reservedDepth,
            'failed_jobs_dlq' => $failedJobs,
            'queue_driver' => config('queue.default'),
            'workers_running' => $this->countActiveWorkers(),
        ]);
    }


    private function countActiveWorkers(): int
    {
        $beats = collect(Redis::keys('*horizon*'))->count();
        return $beats > 0 ? $beats : 0;
    }
    public function reset(): JsonResponse
    {
        if (!app()->environment(['local', 'testing'])) {
            abort(403, 'Reset is only allowed in local/testing environments');
        }

        Cache::forget(ProductController::CATALOG_KEY);

        \Illuminate\Support\Facades\Artisan::call('migrate:fresh', [
            '--seed' => true,
            '--force' => true,
        ]);

        \Illuminate\Support\Facades\Redis::flushdb();

        return response()->json([
            'message' => 'reset complete. Database fresh + seeded. Redis flushed.'
        ]);
    }

    public function resetWithBatch(): JsonResponse
    {
        if (!app()->environment(['local', 'testing'])) {
            abort(403, 'Reset is only allowed in local/testing environments');
        }

        Cache::forget(ProductController::CATALOG_KEY);

        \Illuminate\Support\Facades\Artisan::call('migrate:fresh', [
            '--seed' => true,
            '--force' => true,
        ]);

        \Illuminate\Support\Facades\Artisan::call('db:seed', [
            '--class' => 'BatchSeeder',
            '--force' => true,
        ]);

        \Illuminate\Support\Facades\Redis::flushdb();

        return response()->json([
            'message' => 'World reset. 16 products + 500 historical orders for yesterday + Redis flushed.',
            'next_steps' => [
                'Generate yesterday\'s report' => 'POST /api/v1/reports/daily/' . now()->subDay()->toDateString(),
            ],
        ]);
    }
}
