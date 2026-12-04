# ⏱️ Benchmark — Laravel Go

**Bootgly** (pure PHP, `HTTP_Server_CLI`) against **Laravel Go 0.1.1** (compiled Go), on one
machine, serving the same API from the same MySQL. Laravel Rust 0.1.0 ran in the same run, as a
reference.

The Laravel Go side is the official app of Laravel's 2026 framework benchmark
([laravel/laravel-framework-benchmarking-2026](https://github.com/laravel/laravel-framework-benchmarking-2026)),
built from that repository with one addition: TechEmpower-style `/plaintext` and `/json` routes.
The Bootgly side is the same port of the app used in the [Laravel Rust benchmark](../Laravel_Rust/),
which sends the same SQL per request.

This is a local run on a laptop, not a reproduction of Laravel's published numbers, which were
measured on Laravel Cloud.

---

## 📋 Table of Contents

- [Results](#-results)
- [Memory](#-memory)
- [What is measured](#-what-is-measured)
- [Setup](#-setup)
- [Method](#-method)
- [Running](#-running)
- [Files](#-files)

---

## 📊 Results

Measured on **2026-12-04**. Each cell is the mean of 2 passes; the server that goes first rotates
per cell, and pass 2 runs each cell's order backwards. Raw data: [`results/2026-12-04/`](results/2026-12-04/).

### 8 CPUs (Bootgly: 8 workers · Laravel Go and Laravel Rust pinned to the same 8 CPUs)

| Load | Bootgly req/s | Laravel Go req/s | Laravel Rust req/s | Bootgly vs Laravel Go | p99 Bootgly | p99 Laravel Go | p99 Laravel Rust |
|------|--------------:|-----------------:|-------------------:|-----------------------|------------:|---------------:|-----------------:|
| `/plaintext` | **445,174** 🚀 | 122,910 | 125,830 | **+262%** (3.6×) | 1.13 ms | 57.22 ms | 4.33 ms |
| `/json` | **443,487** 🚀 | 114,176 | 123,721 | **+288%** (3.9×) | 1.11 ms | 58.44 ms | 4.42 ms |
| `/api/v1/chirps` mix | 10,010 | 7,484 | **11,388** 🚀 | **+34%** | 15.63 ms | 18.01 ms | 7.42 ms |

### 1 CPU (Bootgly: 1 worker · Laravel Go and Laravel Rust pinned to 1 CPU)

| Load | Bootgly req/s | Laravel Go req/s | Laravel Rust req/s | Bootgly vs Laravel Go | p99 Bootgly | p99 Laravel Go | p99 Laravel Rust |
|------|--------------:|-----------------:|-------------------:|-----------------------|------------:|---------------:|-----------------:|
| `/plaintext` | **98,957** 🚀 | 24,532 | 27,874 | **+303%** (4.0×) | 2.83 ms | 124.51 ms | 10.04 ms |
| `/json` | **95,062** 🚀 | 21,866 | 28,568 | **+335%** (4.3×) | 3.02 ms | 135.21 ms | 9.65 ms |
| `/api/v1/chirps` mix | 2,488 | 2,488 | **3,596** 🚀 | tie | 42.12 ms | 57.47 ms | 23.19 ms |

**Reading it:** on the HTTP layer alone (`/plaintext`, `/json`), Bootgly serves about 3.6–4.3×
the requests of Laravel Go, with a p99 one to two orders of magnitude lower: Laravel Go's median
latency is low, but its slowest requests wait 57 ms on 8 CPUs and 125–135 ms on 1 CPU. On the
database API (`/api/v1/chirps`), Bootgly is 34% ahead of Laravel Go on 8 CPUs and ties it on
1 CPU. In this run Laravel Go is slower than Laravel Rust on every load: −2% to −24% on the HTTP
layer, −31% to −34% on `/chirps`.

---

## 🧠 Memory

PSS (proportional set size) in MB, summed over every process of a server — Bootgly's master and
workers share pages, which PSS counts once. Rest is right after the server starts, before any
load; peak is the highest sample during the measured window (every 0.5 s). MySQL is left out: all
servers share it. Mean of 2 passes.

| Server | Rest, 1 CPU | Rest, 8 CPUs | Peak `/plaintext`, 1 CPU | Peak `/plaintext`, 8 CPUs | Peak `/chirps`, 1 CPU | Peak `/chirps`, 8 CPUs |
|--------|------------:|-------------:|-------------------------:|--------------------------:|----------------------:|-----------------------:|
| Bootgly | 29.3 | 35.9 | 33.0 | 41.8 | 45.1 | 71.4 |
| Laravel Go | 21.8 | 22.3 | 40.8 | 45.4 | 34.6 | 40.9 |
| Laravel Rust | 18.4 | 18.8 | 25.0 | 27.9 | 28.0 | 34.8 |

Bootgly's 8 CPUs figure is 1 master and 8 worker processes; the other two are one process each.

---

## 🎯 What is measured

| Load | Request | Connections |
|------|---------|------------:|
| `/plaintext` | `GET /plaintext` → `Hello, World!` | 256 |
| `/json` | `GET /json` → `{"message":"Hello, World!"}` | 256 |
| `/api/v1/chirps` mix | The original benchmark's traffic mix: 50% `GET /api/v1/chirps`, 20% `?page=2`, 10% `?page=1`, 20% `GET /api/v1/chirps/{id}` | 64 |

The feed returns a Laravel-style paginator of 50 chirps with their authors; the detail route
reads one chirp and its author. All three apps return the same JSON from the same 10 authors and
200 chirps (checked before the run; only the port in the paginator's URLs differs).

Database pools: 20 connections on 1 CPU for every server; on 8 CPUs, 24 for Laravel Go and
Laravel Rust and 3 per Bootgly worker (24 in total). Laravel's own guide gives Laravel Go 40 on
Laravel Cloud; here it gets the same pool as Laravel Rust. `GOMAXPROCS` is left unset, so the Go
runtime follows the CPUs the process is pinned to.

---

## 🧱 Setup

| | |
|---|---|
| CPU | AMD Ryzen 7 7730U (8 cores, 16 threads), governor and energy preference `performance` |
| OS | Fedora, Linux 7.3, CPU vulnerability mitigations on (the kernel's default) |
| Servers | pinned to CPU 0 (1 CPU) or CPUs 0–7 (8 CPUs) with `taskset` |
| Load generator | [oha](https://github.com/hatoo/oha) 1.17.0, pinned to CPUs 8–15 |
| Database | MySQL 8.4.13 in Docker (`mysql:8.4`, `--max-connections=500`), loopback port 3307, not pinned |
| Bootgly | v1.4.6 (`fdbc0435`); PHP 8.5.13 NTS, OPcache + tracing JIT |
| Laravel Go | 0.1.1 (module `go.laravel.com`), repository commit `820bd6cd`, Go 1.27.4, `CGO_ENABLED=0 go build -mod=readonly -trimpath -ldflags="-s -w"` |
| Laravel Rust | 0.1.0, the same build as the [Laravel Rust benchmark](../Laravel_Rust/) (its app is unchanged at `820bd6cd`) |

---

## 🔬 Method

The harness is [`../Laravel_Rust/bench.py`](../Laravel_Rust/bench.py) with `GO_DIR` set, which
adds Laravel Go as a third server:

1. **Idle gate** — it waits until the machine is quiet: 1-minute load average under 0.5 and less
   than 0.25 of a core busy, three 5-second windows in a row, with no compiler, browser, static
   analyser or other load generator running. This run started on a freshly booted machine.
2. **Each cell** — start the server, 1 s at rest (memory sample), 2 s warmup, then 5 s measured,
   then stop it. The governor is checked before every window.
3. **Foreign CPU** — every window measures the CPU used by anything other than the server,
   mysqld/docker-proxy and oha, and re-runs a window that used more than 0.25 of a core, up to 3
   tries.
4. **Order** — 2 passes; the first server rotates per cell, and pass 2 runs each cell's order
   backwards.

As in the Laravel Rust run, that foreign-CPU figure stays high on every try of the
high-throughput cells — 0.7–0.8 of a core on 1 CPU and ~3.5 on 8 CPUs for Bootgly, 1.3–1.6 for
Laravel Go and Laravel Rust on 8 CPUs, ~1.3 on the 8-CPU `/chirps` cells — because the kernel's
loopback network work (softirq) is charged to no process. It scales with the request rate, not
with outside load: the gate had found the machine idle, and the 1-CPU `/chirps` cells read 0.00.
Those cells keep their third try, as the log shows.

---

## 🚀 Running

1. Set up MySQL, the Bootgly app and its database as in the
   [Laravel Rust benchmark](../Laravel_Rust/README.md#-running) (steps 1–3). One checkout of
   Laravel's repository at `820bd6cd` serves both apps: its `laravel-rust/` is unchanged there,
   so the Laravel Rust patch applies too.

2. Build, configure and migrate the Laravel Go app (the migrations seed the data):

```bash
git clone https://github.com/laravel/laravel-framework-benchmarking-2026 && cd laravel-framework-benchmarking-2026
git checkout 820bd6cde24f4b7cd7d0956874f724309ea0cb3e && git apply /path/to/bootgly_benchmarks/Laravel_Go/laravel-go/app.go.patch
cd laravel-go && CGO_ENABLED=0 go build -mod=readonly -trimpath -ldflags="-s -w" -o app .
```

```bash
docker exec lrbench-mysql mysql -uroot -e "CREATE DATABASE IF NOT EXISTS chirper_go"
cat > .env <<EOF
APP_NAME=Chirper
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:$(openssl rand -base64 32)
APP_URL=http://127.0.0.1:8002
DATABASE_URL=mysql://root@127.0.0.1:3307/chirper_go
DB_MAX_CONNECTIONS=20
SERVER_HOST=127.0.0.1
SERVER_PORT=8002
EOF
./app migrate --force
```

3. Run on an idle machine (results land in `../Laravel_Rust/results/<timestamp>/`):

```bash
LR_DIR=/path/to/laravel-framework-benchmarking-2026/laravel-rust GO_DIR=/path/to/laravel-framework-benchmarking-2026/laravel-go BG_DIR=/path/to/bootgly python3 -I ../Laravel_Rust/bench.py
```

---

## 📁 Files

| Path | What it is |
|------|------------|
| [`laravel-go/app.go.patch`](laravel-go/app.go.patch) | The only change to the Laravel Go app: `/plaintext` and `/json` routes, registered without middleware |
| [`results/2026-12-04/`](results/2026-12-04/) | `table.tsv` (every window, with `idle_mb` and `peak_mb`) and `log.txt` |
| [`../Laravel_Rust/`](../Laravel_Rust/) | The Bootgly app, the database copy and the harness, shared with this benchmark |
