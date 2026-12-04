# ⏱️ Benchmark — Laravel Rust

**Bootgly** (pure PHP, `HTTP_Server_CLI`) against **Laravel Rust 0.1.0** (compiled Rust), on one
machine, serving the same API from the same MySQL.

The Laravel Rust side is the official app of Laravel's 2026 framework benchmark
([laravel/laravel-framework-benchmarking-2026](https://github.com/laravel/laravel-framework-benchmarking-2026)),
built from that repository with one addition: TechEmpower-style `/plaintext` and `/json` routes.
The Bootgly side is a port of the same app that sends the same SQL per request.

This is a local run on a laptop, not a reproduction of Laravel's published numbers, which were
measured on Laravel Cloud.

---

## 📋 Table of Contents

- [Results](#-results)
- [What is measured](#-what-is-measured)
- [Setup](#-setup)
- [Method](#-method)
- [Running](#-running)
- [Files](#-files)

---

## 📊 Results

Measured on **2026-12-02**. Each cell is the mean of 2 passes, with the server order flipped
between passes. Raw data: [`results/2026-12-02/`](results/2026-12-02/).

### 8 CPUs (Bootgly: 8 workers · Laravel Rust: its default runtime, pinned to the same 8 CPUs)

| Load | Bootgly req/s | Laravel Rust req/s | Result | p99 Bootgly | p99 Laravel Rust |
|------|--------------:|-------------------:|--------|------------:|-----------------:|
| `/plaintext` | **432,598** 🚀 | 123,430 | Bootgly **+250%** (3.5×) | 1.12 ms | 4.44 ms |
| `/json` | **438,073** 🚀 | 122,065 | Bootgly **+259%** (3.6×) | 1.21 ms | 4.47 ms |
| `/api/v1/chirps` mix | 9,544 | **11,216** 🚀 | Laravel Rust **+17.5%** | 15.02 ms | 7.53 ms |

### 1 CPU (Bootgly: 1 worker · Laravel Rust pinned to 1 CPU)

| Load | Bootgly req/s | Laravel Rust req/s | Result | p99 Bootgly | p99 Laravel Rust |
|------|--------------:|-------------------:|--------|------------:|-----------------:|
| `/plaintext` | **99,730** 🚀 | 29,157 | Bootgly **+242%** (3.4×) | 2.81 ms | 9.63 ms |
| `/json` | **95,796** 🚀 | 29,051 | Bootgly **+230%** (3.3×) | 2.92 ms | 9.68 ms |
| `/api/v1/chirps` mix | 2,364 | **3,663** 🚀 | Laravel Rust **+55%** | 43.74 ms | 20.36 ms |

**Reading it:** on the HTTP layer alone (`/plaintext`, `/json`), Bootgly serves about 3.5× the
requests of Laravel Rust. On the database API (`/api/v1/chirps`), Laravel Rust is faster: there
the cost is the MySQL client and the per-request PHP work of decoding rows and building the JSON,
and compiled Rust wins it — by 17.5% on 8 CPUs, by 55% on 1 CPU.

### MySQL Decoder A/B (Bootgly, 1 CPU, `/api/v1/chirps` mix)

The same run measured Bootgly before and after a change to its MySQL driver: binary-protocol
`DATETIME`/`TIMESTAMP` values now build their `DateTimeImmutable` directly instead of through a
string (bootgly/bootgly `d38c68c7`). Order ABBA, twice; responses checked byte-identical.

| Variant | req/s | p99 | Server CPU per request |
|---------|------:|----:|-----------------------:|
| v1.4.0 Decoder | 2,019 | 50.49 ms | 472.8 µs |
| With `d38c68c7` | 2,031 | 49.81 ms | 469.7 µs |

A tie end to end: the change makes temporal decoding itself 21–33% cheaper, but that is too small
a part of a `/chirps` request to move it.

---

## 🎯 What is measured

| Load | Request | Connections |
|------|---------|------------:|
| `/plaintext` | `GET /plaintext` → `Hello, World!` | 256 |
| `/json` | `GET /json` → `{"message":"Hello, World!"}` | 256 |
| `/api/v1/chirps` mix | The original benchmark's traffic mix: 50% `GET /api/v1/chirps`, 20% `?page=2`, 10% `?page=1`, 20% `GET /api/v1/chirps/{id}` | 64 |

The feed runs `COUNT(*)`, then a page of 50 chirps (`ORDER BY id DESC LIMIT ? OFFSET ?`, a prepared
statement), then their authors with `IN (...)`, and returns a Laravel-style paginator. The detail
route reads one chirp and its author. Both apps return the same JSON from the same 10 authors and
200 chirps.

Database pools: 20 connections on 1 CPU for both; on 8 CPUs, 24 for Laravel Rust and 3 per
Bootgly worker (24 in total).

---

## 🧱 Setup

| | |
|---|---|
| CPU | AMD Ryzen 7 7730U (8 cores, 16 threads), governor `performance` |
| OS | Fedora, Linux 7.3, CPU vulnerability mitigations on (the kernel's default) |
| Servers | pinned to CPU 0 (1 CPU) or CPUs 0–7 (8 CPUs) with `taskset` |
| Load generator | [oha](https://github.com/hatoo/oha) 1.17.0, pinned to CPUs 8–15 |
| Database | MySQL 8.4.13 in Docker (`mysql:8.4`, `--max-connections=500`), loopback port 3307, not pinned |
| Bootgly | v1.4.0 (`f4bc8f4c`) with the MySQL Decoder of `d38c68c7`; PHP 8.5.13 NTS, OPcache + tracing JIT |
| Laravel Rust | 0.1.0 (crate `laravel-rust`, feature `database-mysql`), repository commit `c5068796`, `cargo build --release` with the repository's toolchain (Rust 1.99.1) |

---

## 🔬 Method

[`bench.py`](bench.py) runs everything:

1. **Idle gate** — it waits until the machine is quiet: 1-minute load average under 0.5 and less
   than 0.25 of a core busy, three 5-second windows in a row, with no compiler, browser, static
   analyser or other load generator running.
2. **Each cell** — start the server, 2 s warmup, then 5 s measured (8 s in the Decoder A/B), then
   stop it. The governor is checked before every window.
3. **Foreign CPU** — every window measures the CPU used by anything other than the server,
   mysqld/docker-proxy and oha, and re-runs a window that used more than 0.25 of a core, up to 3
   tries.
4. **Order** — 2 passes; the server that goes first alternates per cell and flips on pass 2.

On the high-throughput cells that foreign-CPU figure stays high on every
try — 0.8 of a core on 1 CPU and ~3.8 on 8 CPUs for Bootgly, ~1.6 for Laravel Rust, ~1.4 on the
8-CPU `/chirps` cells — because the
kernel's loopback network work (softirq) is charged to no process. It scales with the request
rate, not with outside load: the gate had found the machine idle, and the `/chirps` cells on 1 CPU
read 0.00. Those cells keep their third try, as the log shows.

---

## 🚀 Running

1. Start MySQL, then build, configure and migrate the Laravel Rust app (the migrations seed the
   data):

```bash
docker run -d --name lrbench-mysql -p 127.0.0.1:3307:3306 -e MYSQL_ALLOW_EMPTY_PASSWORD=yes -e MYSQL_ROOT_HOST=% mysql:8.4 --max-connections=500
```

```bash
git clone https://github.com/laravel/laravel-framework-benchmarking-2026 && cd laravel-framework-benchmarking-2026
git checkout c506879610e97635bfc5c197125fce49c95023a2 && git apply /path/to/bootgly_benchmarks/Laravel_Rust/laravel-rust/app.rs.patch
cd laravel-rust && cargo build --release
```

```bash
docker exec lrbench-mysql mysql -uroot -e "CREATE DATABASE IF NOT EXISTS chirper_rust"
cat > .env <<EOF
APP_NAME=Chirper
APP_ENV=production
APP_KEY=base64:$(openssl rand -base64 32)
APP_DEBUG=false
APP_URL=http://127.0.0.1:8000
LOG_CHANNEL=stderr
LOG_LEVEL=warning
DB_CONNECTION=mysql
DATABASE_URL=mysql://root@127.0.0.1:3307/chirper_rust
DB_MAX_CONNECTIONS=20
SERVER_HOST=127.0.0.1
SERVER_PORT=8000
EOF
./target/release/chirper-laravel-rust migrate --force
```

2. Copy the same rows into the Bootgly database:

```bash
docker exec -i lrbench-mysql mysql -uroot < database/chirper_bootgly.sql
```

3. Put the Bootgly app into a Bootgly checkout and register it in `projects/Bootgly.projects.php`
   (`'Benchmark/Chirper' => ['interfaces' => ['WPI']],`):

```bash
cp -r Chirper /path/to/bootgly/projects/Benchmark/Chirper
```

4. Run on an idle machine:

```bash
LR_DIR=/path/to/laravel-framework-benchmarking-2026/laravel-rust BG_DIR=/path/to/bootgly python3 -I bench.py
```

`PHASES=AB` with `DECODER_BASE` and `DECODER_FIX` (two `Decoder.php` files) adds the Decoder A/B;
`GO_DIR` adds Laravel Go as a third server (see the [Laravel Go benchmark](../Laravel_Go/));
`LOADGEN`, `FOREIGN_MAX` and `LOAD_MAX` change the load-generator CPUs and the gate. Runs after
2026-12-02 also record each server's memory (`idle_mb`, `peak_mb`: PSS summed over its processes,
at rest and at peak under load).

---

## 📁 Files

| Path | What it is |
|------|------------|
| [`Chirper/`](Chirper/) | The Bootgly app: project, MySQL config, router |
| [`laravel-rust/app.rs.patch`](laravel-rust/app.rs.patch) | The only change to the Laravel Rust app: `/plaintext` and `/json` routes |
| [`database/chirper_bootgly.sql`](database/chirper_bootgly.sql) | Copies the seeded tables into the Bootgly database |
| [`bench.py`](bench.py) | Idle gate, foreign-CPU check, both phases |
| [`results/2026-12-02/`](results/2026-12-02/) | `table.tsv` (every window) and `log.txt` |
