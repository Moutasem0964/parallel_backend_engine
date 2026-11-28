# Parallel Backend Engine

**High-Performance E-Commerce Backend Engine** — a Laravel API demonstrating non-functional concerns under concurrency: data integrity, capacity control, async processing, caching, load distribution, and benchmarking. The functional surface (products, orders, stock) exists to exercise the requirements below.

---

## Tech Stack

- **Laravel** (PHP 8.3)
- **MySQL** — transactional source of truth for orders and stock
- **Redis** (Predis) — queue, cache, and distributed concurrency primitives
- **Laragon** (Apache) — local environment

---

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
```

Required `.env`:

```dotenv
DB_CONNECTION=mysql
DB_DATABASE=parallel_backend
QUEUE_CONNECTION=redis
CACHE_STORE=redis
REDIS_CLIENT=predis
```

## Running

Start Redis, then the queue workers:

```bash
php artisan queue:work redis
```

**Notes**
- Run `php artisan config:cache` before load testing (avoids per-request `.env` read races under high concurrency). Run `php artisan config:clear` after editing `.env`.
- Restart workers after editing any Job or Service file.

All routes are under the `/api/v1` prefix.

---

## Requirements

| # | Requirement | Implementation | Test |
|---|-------------|----------------|------|
| 1 | Data integrity under concurrency | Pessimistic row lock (`lockForUpdate`) in a transaction | `POST /demo/race` |
| 2 | Capacity control | Redis counting semaphore (`Redis::funnel`) | `POST /demo/capacity` |
| 3 | Asynchronous queues | Redis queue; `/orders` returns `202` immediately | `POST /orders` |
| 4 | Batch processing | Chunked background job with checkpointing | `POST /reports/daily/{date}` |
| 5 | Load distribution | Weighted round-robin across simulated nodes | `POST /lb/simulate` |
| 6 | Distributed caching | Redis cache-aside on the product catalog | `GET /products` |
| 7 | Concurrency control | Pessimistic locking (+ `version` column for optimistic) | `POST /demo/race` |
| 8 | Transaction integrity (ACID) | `DB::transaction` (stock + order = atomic) | `POST /orders` |
| 9 | Stress test (≥100 concurrent) | Apache Bench against `/orders` | see below |
| 10 | Benchmark & bottleneck analysis | Contended vs spread workload comparison | `POST /benchmark/contended` |

---

### 1 & 7 — Data Integrity & Concurrency Control
Stock updates use `SELECT ... FOR UPDATE` inside a transaction, so concurrent orders for the same product serialize on the row and cannot oversell.
- `POST /demo/race` — N concurrent orders on one product.
- `GET /demo/race-result/{productId}` — oversold check + completed count.

**Deadlock prevention:** multi-item orders lock rows in a fixed order (sorted by `product_id`), so no circular wait is possible. `POST /demo/deadlock`.

**Idempotency:** each order carries a UUID `order_ref` with a uniqueness guard, so a re-dispatched job never duplicates. `POST /demo/duplicate`, `GET /demo/duplicate-result/{orderRef}`.

### 2 — Capacity Control
A Redis counting semaphore caps concurrent calls to a simulated scarce resource (payment gateway, 2 concurrent max). `funnel` (concurrency limiter) is used, not `throttle` (rate limiter).
- `POST /demo/capacity` `{ "attempts": 12 }`
- `GET /demo/capacity-result` — reports `peak_concurrency_observed` (≤ limit = PASS).

### 3 — Asynchronous Queues
`POST /orders` validates, enqueues a `ProcessOrder` job to Redis, and returns `202` immediately. Processing happens off the request path in workers.

### 4 — Batch Processing
`POST /reports/daily/{date}` dispatches a background job that processes sales in chunks (`chunkById`) with per-chunk fault isolation, a checkpoint counter, and a `completed_with_errors` state. `GET /reports/daily/{date}` returns the report.

### 5 — Load Distribution
Weighted round-robin across 3 simulated nodes (3:1:1 → ~60/20/20), with an atomic Redis cursor and failover (unhealthy nodes drop from rotation).
- `POST /lb/simulate` `{ "count": 100 }` — routes N orders, returns the distribution.
- `GET /lb/stats`, `POST /lb/health` `{ "node": "node-1", "healthy": false }`, `POST /lb/reset`.

### 6 — Distributed Caching
Cache-aside on the product catalog — **catalog cached, stock always read live** (so orders never invalidate the cache and stock is never stale).
- `GET /products` reports `catalog_source` (`database` / `redis-cache`) and `db_queries`.

### 8 — Transaction Integrity (ACID)
Order creation, stock decrements, and order-item inserts run in a single `DB::transaction` — all succeed or all roll back, even under concurrent access.

### 9 — Stress Test
External load via Apache Bench (`ab`, bundled with Apache / Laragon under `bin/apache/.../bin/`) against the async ingress:

```bash
# order.json: {"user_id":1,"items":[{"product_id":1,"quantity":1}]}
ab -n 2000 -c 100 -p order.json -T "application/json" -H "Accept: application/json" \
   http://parallel_backend_engine.test/api/v1/orders
```

Verified at 100 concurrent: **0 failed requests, no oversell, no data loss** (single-product run drained stock to exactly 0; a multi-product run completed 2000/2000 orders with 0 deadlocks). Check results via `GET /system/metrics` (`failed_count`) and `GET /demo/race-result/{id}`.

### 10 — Benchmark & Bottleneck Analysis
Compares a contended workload (all orders on one product) against a spread workload (orders across many products) to surface hot-row lock contention. Reports avg / p95 / min / max latency per scenario.
- `POST /benchmark/contended` `{ "count": 1000, "product_id": 1 }`
- `POST /benchmark/spread` `{ "count": 1000 }`
- `GET /benchmark/report`

---

## Monitoring
- `GET /system/metrics` — per-job-class latency aggregates + live per-worker memory.
- `GET /system/queue` — queue depth, reserved/delayed, failed-jobs count.
- `POST /system/reset` — fresh migrate + seed + Redis flush (local only).

---

## API Reference

| Method | Endpoint | Purpose |
|--------|----------|---------|
| POST | `/api/v1/orders` | Place an order (async, 202) |
| GET | `/api/v1/products` | Catalog (cached) + live stock |
| POST | `/api/v1/reports/daily/{date}` | Generate daily batch report |
| GET | `/api/v1/reports/daily/{date}` | View daily batch report |
| POST | `/api/v1/demo/race` | Concurrent orders on one product |
| GET | `/api/v1/demo/race-result/{id}` | Oversold check + completed count |
| POST | `/api/v1/demo/duplicate` | Idempotency demo |
| GET | `/api/v1/demo/duplicate-result/{orderRef}` | Idempotency result |
| POST | `/api/v1/demo/deadlock` | Deadlock-prevention demo |
| POST | `/api/v1/demo/capacity` | Semaphore capacity demo |
| GET | `/api/v1/demo/capacity-result` | Peak concurrency vs limit |
| POST | `/api/v1/lb/simulate` | Distribute N orders across nodes |
| GET | `/api/v1/lb/stats` | Load distribution |
| POST | `/api/v1/lb/health` | Toggle node health (failover) |
| POST | `/api/v1/lb/reset` | Reset balancer counters |
| POST | `/api/v1/benchmark/contended` | Single-product workload |
| POST | `/api/v1/benchmark/spread` | Multi-product workload |
| GET | `/api/v1/benchmark/report` | Latency stats |
| GET | `/api/v1/system/metrics` | Job metrics + worker memory |
| GET | `/api/v1/system/queue` | Queue depth + failed jobs |
| POST | `/api/v1/system/reset` | Fresh DB + flushed Redis |
| POST | `/api/v1/system/reset-with-batch` | Reset + seed batch data |
