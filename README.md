<p align="center">
  <img src="https://github.com/bootgly/.github/raw/main/bootgly-logo.128x128.jpg" alt="bootgly-logo" width="120px" height="120px"/>
</p>
<h1 align="center">Bootgly_Benchmarks ⏱️</h1>
<p align="center">
  <i>Benchmarks comparing Bootgly with alternatives.</i>
</p>
<p align="center">
  <a href="https://packagist.org/packages/bootgly/bootgly">
    <img alt="Bootgly License" src="https://img.shields.io/github/license/bootgly/bootgly"/>
  </a>
</p>

## 📊 Benchmark Cases

Benchmarks | Interface | Result
--- | --- | ---
[Cache][BENCHMARK_04] | ABI | Per-driver × per-operation matrix (File / APCu / Shared / Redis): store, fetch, increment, tags, resolve, ...
[Template Engine - foreach][BENCHMARK_02] | ABI | ≈ 9x faster than Laravel Blade (without sacrificing features)
[Progress Bar][BENCHMARK_01] | CLI | ≈ 5.6x faster than Laravel / Symfony Progress Bar to render 250k iterations
[HTTP Server CLI][BENCHMARK_03] | WPI | TechEmpower benchmark: 6 canonical routes (`/plaintext`, `/json`, `/db`, `/query`, `/fortunes`, `/updates`) vs opponents
[TCP Server CLI][BENCHMARK_05] | WPI | Raw socket-level throughput (accept, read, write, close) — no HTTP routing/middleware. Loads: echo + raw HTTP
[UDP Server CLI][BENCHMARK_06] | WPI | Raw datagram echo throughput — no TCP framing. One datagram in → one echoed out
[WS Server CLI][BENCHMARK_07] | WPI | Persistent WebSocket connections (RFC 6455 / 7692) driven by Bootgly's own WS client, so one run exercises both sides. Loads: echo, broadcast fan-out, handshake rate
[DNS Client CLI][BENCHMARK_08] | WPI | Async resolver vs PHP's native lookups (libc) against a loopback fake nameserver, idle and under CPU load: lookup, dial, search-list timeout, 50 lookups at once
[Laravel Rust][BENCHMARK_09] | WPI | vs Laravel Rust 0.1.0 (compiled Rust), on one machine: ≈ 3.5x the req/s on `/plaintext` and `/json` (8 CPUs)
[Laravel Go][BENCHMARK_10] | WPI | vs Laravel Go 0.1.1 (compiled Go), on one machine: ≈ 3.6x the req/s on `/plaintext` (8 CPUs), 4x on 1 CPU

<!-- Links -->
[BENCHMARK_01]: https://github.com/bootgly/bootgly_benchmarks/tree/main/Progress_Bar/README.md
[BENCHMARK_02]: https://github.com/bootgly/bootgly_benchmarks/tree/main/Template_Engine/README.md
[BENCHMARK_03]: https://github.com/bootgly/bootgly_benchmarks/tree/main/HTTP_Server_CLI/README.md
[BENCHMARK_04]: https://github.com/bootgly/bootgly_benchmarks/tree/main/Cache/README.md
[BENCHMARK_05]: https://github.com/bootgly/bootgly_benchmarks/tree/main/TCP_Server_CLI/README.md
[BENCHMARK_06]: https://github.com/bootgly/bootgly_benchmarks/tree/main/UDP_Server_CLI/README.md
[BENCHMARK_07]: https://github.com/bootgly/bootgly_benchmarks/tree/main/WS_Server_CLI/README.md
[BENCHMARK_08]: https://github.com/bootgly/bootgly_benchmarks/tree/main/DNS_Client_CLI/README.md
[BENCHMARK_09]: https://github.com/bootgly/bootgly_benchmarks/tree/main/Laravel_Rust/README.md
[BENCHMARK_10]: https://github.com/bootgly/bootgly_benchmarks/tree/main/Laravel_Go/README.md

---

## 🐳 Quickstart (0 setup with Docker)

The flagship **HTTP Server CLI** cross-framework benchmark runs from **one command** — no
install, no config, no database setup. It pulls a self-contained image (Bootgly + the
opponent + PostgreSQL, which **boots and seeds itself**) and prints the full benchmark:
Bootgly vs the opponent, static **and** database routes.

Benchmark Bootgly against **Swoole** on the `TechEmpower` load set:

```bash
docker run --rm bootgly/bootgly_benchmarks:swoole \
   test benchmark HTTP_Server_CLI --opponents=bootgly,swoole --loads=techempower:*
```

The only requirement is a running Docker daemon. Swap the image tag / opponent for any
published one:

| `<image>` | `<opponent>` | Published |
|-----------|--------------|:---------:|
| `swoole` | `swoole` | ✅ |
| `workerman` | `workerman` | ✅ |
| `reactphp` | `reactphp` | ✅ |
| `amphp` | `amphp` | ✅ |
| `roadrunner` | `roadrunner` | ✅ |
| `hyperf` | `hyperf` | ✅ |
| `laravel-octane` | `laravel-octane` | ✅ |
| `frankenphp` | `frankenphp` | ✅ |

```bash
docker run --rm bootgly/bootgly_benchmarks:<image> \
   test benchmark HTTP_Server_CLI --opponents=bootgly,<opponent> --loads=techempower:*
```

> ✅ published to Docker Hub. `frankenphp` bundles the official static binary, which already
> embeds `pdo_pgsql`/`pgsql`, so its TechEmpower DB routes run in the self-contained image.
> Tuning passes straight through (`--server-workers=15 --connections=512 --duration=10`);
> override the bundled DB with `-e DB_HOST=… -e DB_PORT=…`. Full details:
> [HTTP Server CLI Quickstart][BENCHMARK_03].

---

## 🚀 Getting Started

### 1. Clone both repositories side by side

```bash
git clone https://github.com/bootgly/bootgly.git
git clone https://github.com/bootgly/bootgly_benchmarks.git
```

Expected directory layout:

```
parent/
├── bootgly/
└── bootgly_benchmarks/
```

### 2. Run a benchmark

```bash
cd bootgly
./bootgly test benchmark <CASE>
```

Available cases:

```bash
./bootgly test benchmark HTTP_Server_CLI
./bootgly test benchmark TCP_Server_CLI
./bootgly test benchmark UDP_Server_CLI
./bootgly test benchmark WS_Server_CLI
./bootgly test benchmark DNS_Client_CLI
./bootgly test benchmark Progress_Bar
./bootgly test benchmark Template_Engine
./bootgly test benchmark Cache
```

> **Docker (cross-framework):** the `HTTP_Server_CLI` case ships each cross-framework
> opponent (Swoole, Hyperf, Workerman, RoadRunner, ReactPHP, AMPHP, Laravel Octane) as a
> **self-contained image** — `bootgly/bootgly_benchmarks:<opponent>` bundles Bootgly + the
> opponent runtime + PostgreSQL and runs the whole benchmark from one `docker run` (zero
> host setup). See the [HTTP Server CLI Docker Quickstart][BENCHMARK_03] for copy-paste commands.

#### Load sets per case

Every run needs `--loads=<set>:<selector>`. The selector is 1-based: `N`, `A..B`,
`A..B:S`, `N,N` or `*`.

| Case | Load set | Loads | What it covers |
|---|---|---|---|
| `HTTP_Server_CLI` | `techempower` | 7 | The canonical cross-framework routes — the only set to use against other opponents |
| | `benchmark` | 23 | Bootgly-only self-comparison: 100 static + 100 dynamic routes, nesting, middleware, PostgreSQL probes, reactor probes |
| | `sse` | 2 | Server-Sent Events — **requires `--runner=sse_raw`** |
| `WS_Server_CLI` | `echo` *(default)* | 4 | Round-trip message throughput: small, large, binary, pipelined |
| | `broadcast` | 1 | Server-side fan-out to every connection |
| | `connect` | 1 | Upgrade-handshake rate |
| `TCP_Server_CLI` | `default` | 2 | Raw socket echo + raw HTTP |
| `UDP_Server_CLI` | `default` | 1 | Datagram echo |
| `DNS_Client_CLI` | `default` | 5 | Resolver latency, Bootgly vs PHP native: as-is lookup, search-list timeout then as-is (0.3 s, 1 s per try), dial by name, 50 lookups at once (`--burners=0,2,4` adds CPU load) |
| `Cache` | `default` | — | One shared workload (`scenarios.php`) run identically by every driver |
| `Progress_Bar` | `default` | — | Single render workload |
| `Template_Engine` | `default` | — | Single render workload |

```bash
# The whole TechEmpower set, cross-framework
./bootgly test benchmark HTTP_Server_CLI --opponents=bootgly,swoole --loads=techempower:*

# One Bootgly-only load by index
./bootgly test benchmark HTTP_Server_CLI --opponents=bootgly --loads=benchmark:20

# Server-Sent Events — needs its own runner
./bootgly test benchmark HTTP_Server_CLI --runner=sse_raw --opponents=bootgly --loads=sse:*
```

> The `sse` set cannot run under the default runner. An event stream never completes a
> response, so a request/response runner would count one response per stream teardown —
> connection churn reported as throughput. The case refuses that pairing instead of
> publishing the wrong number.

To list a case's own options (including runner options), append `--help`:

```bash
./bootgly test benchmark HTTP_Server_CLI --help
```

### 3. Get help

```bash
# List available cases
./bootgly test benchmark --help

# Show case-specific options
./bootgly test benchmark HTTP_Server_CLI --help
```

---

## 🏗️ Architecture

The benchmark framework lives in `bootgly/Bootgly/ACI/Tests/Benchmark/` and provides:

- **Configs** — parsed CLI options (`--opponents`, `--runner`, `--loads`, `--output`, `--format`, `--results`)
- **Options** — per-case `options.php` schema (declares case options such as `--server-workers`, incl. sweep values: `1..24`, `1..24:4`, `1,2,4`)
- **Opponents** — a named entry (with version and script path) to benchmark against
- **Runner** — abstract executor that drives each benchmark. Built-in runners:
  | Runner | CLI Name | Use Case |
  |--------|----------|----------|
  | Code | `code` | Local code execution (time + memory) |
  | TCP_Client | `tcp_client` | HTTP load testing via Bootgly's TCP client |
  | DNS_Client | `dns_client` | Resolver lookup latency (percentiles, per-try budget misses, optional CPU burners) |
- **Load** — a request distribution script (PHP for TCP_Client)

Each benchmark case has a `autoboot.php` entry-point that selects a runner, configures it, and registers opponents.
