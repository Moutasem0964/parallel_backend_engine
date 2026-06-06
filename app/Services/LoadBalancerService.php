<?php

namespace App\Services;

use Illuminate\Support\Facades\Redis;

class LoadBalancerService
{
    private const NODES = [
        'node-1' => 3,
        'node-2' => 1,
        'node-3' => 1,
    ];

    private const KEY_RR    = 'lb:rr';
    private const KEY_COUNT = 'lb:count:';
    private const KEY_DOWN  = 'lb:down';

    public function route(): string
    {
        $sequence = $this->weightedSequence();
        if (empty($sequence)) {
            throw new \RuntimeException('No healthy nodes available');
        }

        $cursor = (int) Redis::incr(self::KEY_RR);
        $node   = $sequence[$cursor % count($sequence)];

        Redis::incr(self::KEY_COUNT . $node);
        return $node;
    }

    private function weightedSequence(): array
    {
        $down = (array) Redis::smembers(self::KEY_DOWN);
        $seq  = [];
        foreach (self::NODES as $node => $weight) {
            if (in_array($node, $down, true)) {
                continue;
            }
            for ($i = 0; $i < $weight; $i++) {
                $seq[] = $node;
            }
        }
        return $seq;
    }

    public function setHealth(string $node, bool $healthy): void
    {
        $healthy
            ? Redis::srem(self::KEY_DOWN, $node)
            : Redis::sadd(self::KEY_DOWN, $node);
    }

    public function stats(): array
    {
        $down  = (array) Redis::smembers(self::KEY_DOWN);
        $nodes = [];
        $total = 0;

        foreach (self::NODES as $node => $weight) {
            $assigned = (int) Redis::get(self::KEY_COUNT . $node);
            $total   += $assigned;
            $nodes[$node] = [
                'weight'   => $weight,
                'healthy'  => !in_array($node, $down, true),
                'assigned' => $assigned,
            ];
        }
        foreach ($nodes as &$n) {
            $n['share'] = $total > 0 ? round($n['assigned'] / $total * 100, 1) . '%' : '0%';
        }

        return ['strategy' => 'weighted round-robin', 'total_routed' => $total, 'nodes' => $nodes];
    }

    public function reset(): void
    {
        Redis::del(self::KEY_RR, self::KEY_DOWN);
        foreach (array_keys(self::NODES) as $node) {
            Redis::del(self::KEY_COUNT . $node);
        }
    }
}
