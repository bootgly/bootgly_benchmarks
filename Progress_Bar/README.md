# ⏱️ Benchmark — Progress Bar

Benchmarks for the **Bootgly Progress Bar** CLI component — how fast the component
renders a fixed number of progress units in a tight loop, compared with the
Symfony/Laravel ProgressBar.

> Progress component (with Bar) — renders 250,000 iterations ≈ 5.6x faster than the
> Symfony / Laravel ProgressBar ([Results](#-results), measured 2026-12-03).

---

## 📋 Table of Contents

- [Prerequisites](#-prerequisites)
- [Installation](#-installation)
- [Loads](#-loads)
- [Runners](#-runners)
- [Opponents](#-opponents)
- [Configuration](#-configuration)
- [Running Benchmarks](#-running-benchmarks)
- [Context](#-context)
- [Environment Notes](#-environment-notes)
- [Results](#-results)

---

## ✅ Prerequisites

| Dependency | Purpose | Required |
|-----------|---------|----------|
| **PHP** ≥ 8.4 | Runtime | ✅ |
| **Composer** | Installs the Laravel/Symfony opponent | Only for the `laravel` opponent |

---

## 🔧 Installation

> `bootgly` and `bootgly_benchmarks` sit **side by side** in the same parent
> directory — the runner resolves the framework via that relative layout.

```bash
git clone https://github.com/bootgly/bootgly.git
git clone https://github.com/bootgly/bootgly_benchmarks.git
```

The Bootgly opponent needs nothing extra. For the Laravel/Symfony opponent,
install its dependencies once:

```bash
cd bootgly_benchmarks/Progress_Bar/bootables/laravel
composer install
```

---

## 🎯 Loads

This case uses the **Code** runner, so there are no request loads — each opponent
runs one fixed workload as a subprocess:

| Workload | Description |
|----------|-------------|
| Progress render | **250,000 iterations**, fixed template (description + bar + percent + elapsed/eta/rate), throttle disabled for maximum render rate, terminal width fixed at 80 columns |

Rendering-limiting settings are disabled so the measurement isolates raw render
throughput — no application processing happens inside the loop.

Both opponents set `COLUMNS=80` before rendering. Without it and without a TTY
(`--format=json` writes the output to files), Symfony re-runs `stty -a` on every
redraw, so the case would measure process spawning instead of rendering.

---

## 🔧 Runners

Uses the **Code** runner (`runners/Code.php`), which executes each opponent as a
subprocess and measures wall-clock time and peak memory. Best result over
`--iterations` is kept.

| Option | Default | Description |
|--------|---------|-------------|
| `--iterations=N` | `1` | Iterations per opponent (best is kept) |
| `--timeout=N` | `120` | Timeout in seconds per execution |
| `--warmup=N` | `0` | Warmup iterations (discarded) |

---

## 🏁 Opponents

| Opponent | Runtime | Component | CLI name |
|-----------|---------|-----------|----------|
| **Bootgly** | PHP | `CLI\UI\Components\Progress` | `bootgly` |
| **Laravel / Symfony** | PHP | `Symfony\Console\Helper\ProgressBar` | `laravel` |

Each opponent lives in its own folder under `opponents/` and self-registers via
its own `autoboot.php` (auto-discovered with `glob(opponents/*/autoboot.php)` — you never edit the
case's main `autoboot.php`).

---

## ⚙️ Configuration

### Contextual Help

```bash
# Tier 1 — list available cases
./bootgly test benchmark --help

# Tier 2 — case-specific options (Code runner options + opponents)
./bootgly test benchmark Progress_Bar --help
```

---

## 🚀 Running Benchmarks

All commands run from the **bootgly** directory.

```bash
# All opponents, defaults
./bootgly test benchmark Progress_Bar --loads=default:* --opponents=bootgly,laravel

# Both opponents, 3 iterations (best kept)
./bootgly test benchmark Progress_Bar --loads=default:* --opponents=bootgly,laravel --iterations=3

# The published run: best of 3, output to files (JSON mode), in both opponent orders
./bootgly test benchmark Progress_Bar --loads=default:* --opponents=bootgly,laravel --iterations=3 --format=json
./bootgly test benchmark Progress_Bar --loads=default:* --opponents=laravel,bootgly --iterations=3 --format=json

# Bootgly only
./bootgly test benchmark Progress_Bar --loads=default:* --opponents=bootgly
```

### Global options

| Option | Description |
|--------|-------------|
| `--opponents=NAME,...` | Filter opponents (`bootgly`, `laravel`) |
| `--iterations=N` | Iterations per opponent |
| `--timeout=N` | Timeout in seconds per execution |
| `--warmup=N` | Warmup iterations (discarded) |

---

## 🔍 Context

The context of this benchmark is **framework performance only** — specifically how
fast the CLI component can render units of progress in a loop with a fixed number
of iterations.

- No application processing runs inside the loop.
- Settings that limit rendering are removed for maximum performance.

**Interface:** CLI &nbsp;·&nbsp; **Platform:** none &nbsp;·&nbsp; **Workable:** none

---

## ⚠️ Environment Notes

- **Subprocess isolation**: each opponent runs in its own PHP process; memory is the peak of that process.
- **Result variance**: exact numbers and relative ratios vary with hardware,
  OS, PHP, output sink, and host activity. Compare opponents within a controlled
  paired run; cross-environment ratios are not guaranteed.
- **Best-of-N**: with `--iterations>1`, the fastest run is reported to reduce noise.
- **Output sink**: text mode inherits the caller's stdio descriptors, while
  JSON mode captures child channels in regular files and closes stdin. The
  marks record `execution-stdio`; do not treat results from different sinks as
  equivalent samples.

---

## 📊 Results

> Bootgly Progress Bar renders 250,000 iterations ≈ 5.6x faster than the Laravel / Symfony
> Progress Bar.

| Framework | Result | Position |
|-----------|--------|----------|
| Bootgly | 1.95s | 🥇 First (winner) |
| Laravel / Symfony | 11.01s | 🥈 Second |

Measured **2026-12-03**: best of 3 per opponent, two passes with the opponent order flipped
(Bootgly 1.948 s / 1.952 s, Laravel / Symfony 11.205 s / 11.006 s); output to files
(`execution-stdio: isolated-files+closed-stdin`), `COLUMNS=80`.

| Environment | |
|-------------|--|
| CPU | AMD Ryzen 7 7730U (8 cores / 16 threads), `performance` governor and EPP |
| OS | Fedora, kernel 7.3.6 |
| PHP | 8.5.13 NTS, OPcache + tracing JIT (CLI) |
| Bootgly | 1.4.5-dev (`c39317c0`) |
| Symfony Console | v7.4.8 (`bootables/laravel/composer.lock`) |

Each run also saves a plain-text `.bench.marks` file at
`bootgly/storage/tests/benchmarks/Progress_Bar/runs/<run-id>/marks/result_bench.marks`.
See
[`scripts/README.md`](../scripts/README.md) for chart generation.
