<?php

namespace App\Services;

use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;

class PaymentGatewayService
{
    public const MAX_CONCURRENT = 2;
    private const GATEWAY_LATENCY_US = 300_000;

    public function charge(string $ref): bool
    {
        return Redis::funnel('payment-gateway')
            ->limit(self::MAX_CONCURRENT)
            ->releaseAfter(15)
            ->block(10)
            ->then(
                function () use ($ref) {
                    $active = (int) Redis::incr('cap:active');
                    Redis::rpush('cap:samples', $active);
                    Log::info('payment: charging', ['ref' => $ref, 'concurrent' => $active]);

                    usleep(self::GATEWAY_LATENCY_US);

                    Redis::decr('cap:active');
                    return true;
                },
                function () use ($ref) {
                    Redis::incr('cap:throttled');
                    Log::warning('payment: throttled (capacity full)', ['ref' => $ref]);
                    return false;
                }
            );
    }
}
