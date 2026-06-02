# Parallel Backend Engine

A Laravel backend built to demonstrate and solve real concurrency problems: race conditions, idempotency, deadlock prevention, and batch processing with fault tolerance — all validated end-to-end via Postman with before/after demos.

> Built as a parallel programming course project. Every feature has a demo endpoint that shows the problem *without* the fix, then proves the fix works.

---

## The Problems This Solves

| Problem | Naive Approach | This Project |
|---|---|---|
| Race condition on stock | Two orders both read stock=1, both succeed → oversell | Pessimistic locking + sorted item acquisition |
| Duplicate order submission | Same request processed twice → double charge | UUID-based idempotency check before processing |
| Deadlock between concurrent orders | Order A locks product 1 then 2, Order B locks 2 then 1 → deadlock | Deterministic sort by product_id before locking |
| Large report generation | Single query on 500+ orders → timeout | Chunk-based async processing with checkpointing |

---

## Architecture

```
HTTP Request
    │
    ▼
Controller (validates input, returns 202 immediately)
    │
    ▼
Queue Job dispatched (Redis)
    │
    ├── ProcessOrder: pessimistic lock → transaction → idempotency check
    └── ProcessSalesChunk: parallel chunk aggregation → atomic counter update
```

**Stack:** Laravel 11 · PHP 8.3 · Redis (queue + monitoring) · SQLite (dev) · Laragon (Apache for concurrent HTTP)

**Key concepts demonstrated:** pessimistic locking, idempotent job processing, deadlock prevention via ordered resource acquisition, Little's Law for queue pool sizing, batch processing with per-chunk fault isolation and checkpointing.

---

## API Endpoints

### Orders
| Method | Endpoint | Description |
|---|---|---|
| GET | `/api/v1/products` | List products with stock levels |
| POST | `/api/v1/orders` | Submit order (async, returns `order_ref`) |

### Demo — Concurrency Problems
| Method | Endpoint | Description |
|---|---|---|
| POST | `/api/v1/demo/race` | Fire N concurrent orders for same product |
| GET | `/api/v1/demo/race-result/{productId}` | Check if oversell occurred |
| POST | `/api/v1/demo/duplicate` | Dispatch same `order_ref` twice |
| GET | `/api/v1/demo/duplicate-result/{orderRef}` | Verify only 1 order was created |
| POST | `/api/v1/demo/deadlock` | Dispatch reversed-order pairs to trigger deadlock |

### Reports
| Method | Endpoint | Description |
|---|---|---|
| POST | `/api/v1/reports/daily/{date}` | Trigger chunked daily sales report generation |
| GET | `/api/v1/reports/daily/{date}` | Poll report status and progress |

### System
| Method | Endpoint | Description |
|---|---|---|
| GET | `/api/v1/system/metrics` | Job performance stats (avg ms, stddev, success rate) |
| GET | `/api/v1/system/queue` | Redis queue depth, delayed, reserved, failed |
| POST | `/api/v1/system/reset` | Fresh migrate + seed (local only) |
| POST | `/api/v1/system/reset-with-batch` | Reset + seed 500 historical orders for batch demo |

---

## How to Run

**Requirements:** PHP 8.3, Composer, Redis, Laragon (or any Apache server that handles concurrent requests)

```bash
git clone https://github.com/Moutasem0964/parallel_backend_engine
cd parallel_backend_engine
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
```

Start the queue workers in separate terminals (multiple workers = parallel processing):

```bash
# Terminal 1
php artisan queue:work --queue=default

# Terminal 2
php artisan queue:work --queue=default

# Terminal 3 (optional, increases concurrency)
php artisan queue:work --queue=default
```

> Why multiple terminals? PHP is single-threaded. Each `queue:work` process is one worker. Multiple workers process jobs in parallel, which is what makes the race condition demos meaningful.

---

## Demo Walkthrough

### 1. Race Condition — Without Fix (oversell)

```bash
# Set stock to 1, fire 10 concurrent orders
POST /api/v1/demo/race
{ "product_id": 1, "concurrency": 10, "set_stock": 1 }

# After ~5s, check result
GET /api/v1/demo/race-result/1
# "oversold": true  ← stock went negative
```

To see the fix: uncomment `->lockForUpdate()` in `ProcessOrder.php` line 44, then repeat. `"oversold": false`.

### 2. Idempotency — Duplicate Request

```bash
POST /api/v1/demo/duplicate
{ "product_id": 1 }

# Check result
GET /api/v1/demo/duplicate-result/{order_ref}
# "idempotent": true  ← only 1 order created despite 2 dispatches
```

### 3. Batch Report with Fault Tolerance

```bash
# Seed 500 historical orders
POST /api/v1/system/reset-with-batch

# Trigger chunked report generation
POST /api/v1/reports/daily/2026-06-02

# Poll progress
GET /api/v1/reports/daily/2026-06-02
# "progress": "5/5 chunks (100%)"
```

---

## Key Design Decisions

**Idempotency via `order_ref`:** Every order submission generates a UUID client-side. The job checks `Order::where('order_ref', ...)->exists()` before processing — if it already exists, it skips silently. This means retrying a failed request is always safe.

**Deadlock prevention via sorted locking:** When an order contains multiple products, they are sorted by `product_id` before acquiring locks. This guarantees all concurrent transactions acquire locks in the same order, making circular waits impossible.

**Chunk isolation in batch processing:** Each chunk of orders is processed by a separate queue job. If one chunk fails, only that chunk's records are logged to `BatchFailedRecord` — the rest of the report completes normally. The report status becomes `completed_with_errors` instead of failing entirely.

**Job metrics:** Every job records its duration, success/failure, and attempt number to `job_metrics`. The `/system/metrics` endpoint aggregates these with stddev so you can see performance consistency across workers.

---

## What I Learned

- Why PHP's single-threaded nature requires external queue workers for true parallelism
- How pessimistic locking (`SELECT ... FOR UPDATE`) prevents race conditions at the database level
- Why alphabetical/sorted resource ordering is the standard fix for deadlocks in concurrent systems
- How idempotency keys make distributed systems retry-safe
- How to isolate batch failures without failing the entire job
