# ⏱️ Benchmark — DNS Client CLI

Lookup and dial latency of the async resolver node
**`Bootgly\WPI\Nodes\DNS_Client_CLI`** against **PHP's native functions**
(the C library's resolver), idle and under CPU load. Both ask the resolver
specs' own **loopback fake nameserver**
(`Bootgly/WPI/Nodes/DNS_Client_CLI/tests/fixtures/Nameserver.php`, a forked
UDP + TCP server) — never the network, never the machine's `resolv.conf`,
`hosts` or `nsswitch.conf`.

The result is a latency distribution per path plus a count of the lookups
that missed their per-try budget.

---

## 📋 Table of Contents

- [Prerequisites](#-prerequisites)
- [Sandbox](#-sandbox)
- [Opponents](#-opponents)
- [Loads](#-loads)
- [What is measured](#-what-is-measured)
- [Options](#-options)
- [Running](#-running)
- [Results](#-results)

---

## ✅ Prerequisites

| Dependency | Purpose | Required |
|-----------|---------|----------|
| **PHP** ≥ 8.4 with `pcntl` + `posix` | Runtime; the fake nameserver forks | ✅ |
| **util-linux** `unshare`, `mount`; **iproute2** `ip`; **nftables** `nft` | The sandbox | ✅ |
| Unprivileged user namespaces | `unshare -rnm` as a normal user | ✅ |
| **nproc** | Burner count (`--burners` is per core) | ✅ |

`bootgly` and `bootgly_benchmarks` sit side by side; `BOOTGLY_DIR` points the
opponents at another checkout.

---

## 🧱 Sandbox

The C library's resolver only reads `/etc/resolv.conf` and only speaks port
53, so every opponent runs in a private **user + network + mount namespace**
(`unshare -rnm`, started by the runner). The shared workload (`workload.php`):

1. brings the namespace's loopback up and starts the fake on an ephemeral port;
2. routes `127.0.0.1:53` (UDP + TCP) to that port with an `nft` DNAT rule;
3. bind-mounts its own `resolv.conf` (`nameserver 127.0.0.1`, `search a.test
   b.test`, `options ndots:1 timeout:<load> attempts:1`), `nsswitch.conf`
   (`hosts: files dns`) and `hosts` (localhost only) over `/etc` — inside the
   namespace only.

It refuses to run outside a user namespace of its own. Both opponents go
through the same DNAT, so neither gets a shorter path.

---

## 🎯 Opponents

| Opponent | Lookup | Dial | Batch |
|----------|--------|------|-------|
| **Bootgly** | `DNS_Client_CLI::resolve()` in a Fiber on a worker-like loop (asks A and AAAA) | `resolve()`, then connect to `tcp://{IP}:{port}` — the dial the TCP client adopts in 1.4.0, emulated until it lands | every name at once, one Fiber each, on one loop |
| **PHP** | `gethostbynamel()` (IPv4 only: asks A) | `stream_socket_client('tcp://{name}:{port}')` — `getaddrinfo()` (A and AAAA), then connect | `gethostbynamel()` name after name: a native lookup blocks the process |

The dial is the like-for-like single lookup (both ask A and AAAA). Bootgly's
start and end are stamped inside the Fiber: a worker's loop already runs, so
building the fresh test loop each sample needs is not counted.

---

## 🎯 Loads

| # | File | Label | Per try | Samples | Opponents |
|---|------|-------|--------:|--------:|-----------|
| 1 | `1.1-as_is.php` | As-is answer (5 s per try) | 5 s | 400 | all |
| 2 | `1.2-search_timeout-300ms.php` | Search timeout, then as-is (0.3 s per try) | 0.3 s | 100 | Bootgly (libc's timeout is whole seconds) |
| 3 | `1.3-search_timeout-1s.php` | Search timeout, then as-is (1 s per try) | 1 s | 40 | all |
| 4 | `2.1-dial.php` | Dial by name (5 s per try) | 5 s | 400 | all |
| 5 | `3.1-concurrent.php` | 50 lookups at once (20 ms answers) | 5 s | 20 batches | all |

- **As-is** — `www<i>.example` has enough dots (ndots 1), so it is asked
  as-is first and answered at once: the uncensored single-try latency.
- **Search timeout, then as-is** — `to<i>` is short, so the search list comes
  first. The fake drops `to<i>.a.test`; the try times out, the timeout ends the
  search list, and the bare `to<i>` is asked as-is and answered. A lookup that
  returns no address missed the as-is try's budget.
- **Dial** — `www<i>.example` answers `127.0.0.1` (AAAA: NODATA); the client
  connects to a local listener.
- **Concurrency** — 50 fresh names, each answered after 20 ms; one sample is
  the whole batch.

Each lookup uses a fresh name, so no cache answers. Three unrecorded samples
warm each process up first.

---

## 🔬 What is measured

Every clock read is `microtime(true)`, the clock the fake stamps each query
it receives with, so client and fake times line up:

| Line | From → to |
|------|-----------|
| `lookup` / `batch` | the call → its return (the dial: connected) |
| `lead` | the call → the as-is query reaches the fake (the dropped try's timeout + timer lateness + send) |
| `as-is` | the as-is query reaches the fake → the call returns (the fake's answer, the datagram, the wake-up) |
| `try` | samples whose as-is try exceeded each budget (0.3 s, 1 s): the whole lookup, or `lookup − dropped try` for the search loads — an upper bound, since it also holds the timer's lateness |
| `outcome` | answered / empty (no address: the as-is try timed out) / other |

The report's **Percentiles** line is the `as-is` distribution for the search
loads (their dropped try would swamp the whole lookup) and the whole
`lookup` / `batch` for the others, over answered samples. **Metric** is
lookups per second of lookup time (the fake's scripting between samples is
not counted). The `.marks` file carries `responses` (answered) and `failed`.

---

## ⚙️ Options

| Option | Default | Meaning |
|--------|---------|---------|
| `--burners=N` | 0 | CPU burners per core (`php -r 'for(;;){}'`) while each load runs; sweepable: `--burners=0,2,4` |
| `--lookups=N` | per load | Measured samples for every load |

---

## ▶️ Running

```bash
cd bootgly

# Bootgly vs PHP, idle, every load
./bootgly test benchmark DNS_Client_CLI --opponents=bootgly,php --loads=default:*

# Idle, then 2 and 4 burners per core (one round each)
./bootgly test benchmark DNS_Client_CLI --opponents=bootgly,php --loads=default:* --burners=0,2,4

# Only the 0.3 s search-timeout path, 300 lookups
./bootgly test benchmark DNS_Client_CLI --opponents=bootgly --loads=default:2 --lookups=300
```

Run artifacts (marks, per-load samples, child logs) land in
`bootgly/storage/tests/benchmarks/DNS_Client_CLI/runs/<run-id>/`.

---

## 📊 Results

> Numbers are **machine-specific** and this run is **indicative**: a laptop in
> interactive use, with another project's builders active during the window.
> 2026-11-27: core `789642bd`, PHP 8.5.13 (JIT on), Fedora (kernel 7.3), AMD
> Ryzen 7 7730U (16 threads, `performance` governor), `--burners=0,2,4` (0, 32
> and 64 busy processes). Opponents run one after the other in each round.

The **Bootgly vs PHP** column compares the p50 times: `+` means Bootgly took
longer (slower), `−` that it took less (faster). 🏆 marks the faster p50.

**Single lookup and dial** — `lookup` p50 / p99 / max:

| Load | Burners/core | Bootgly | PHP | Bootgly vs PHP |
|------|-------------:|---------|-----|---------------:|
| As-is lookup | 0 | 0.39 / 2.40 / 3.10 ms | 0.10 / 0.73 / 1.13 ms 🏆 | +281% (3.8× slower) |
| | 2 | 0.81 / 8.37 / 14.81 ms | 0.19 / 3.81 / 7.66 ms 🏆 | +326% (4.3× slower) |
| | 4 | 1.35 / 11.43 / 15.36 ms | 0.23 / 8.82 / 14.45 ms 🏆 | +484% (5.8× slower) |
| Dial by name | 0 | 0.46 / 2.00 / 3.50 ms | 0.22 / 1.02 / 2.03 ms 🏆 | +110% (2.1× slower) |
| | 2 | 1.58 / 9.29 / 14.71 ms | 0.54 / 5.80 / 8.03 ms 🏆 | +193% (2.9× slower) |
| | 4 | 1.96 / 11.27 / 12.86 ms | 0.39 / 5.02 / 9.51 ms 🏆 | +402% (5.0× slower) |

**50 lookups at once, 20 ms answers** — whole batch p50 / p99:

| Burners/core | Bootgly | PHP | Bootgly vs PHP |
|-------------:|---------|-----|---------------:|
| 0 | 30.9 / 33.3 ms 🏆 | 1.027 / 1.039 s | −97% (33× faster) |
| 2 | 85.2 / 121.0 ms 🏆 | 1.071 / 1.119 s | −92% (12.6× faster) |
| 4 | 120.2 / 149.5 ms 🏆 | 1.144 / 1.208 s | −89% (9.5× faster) |

**Search timeout, then as-is** — the `as-is` answer p50 / p99 / max, and the
dropped try's worst overshoot past its budget (`lead` max − per try):

| Per try | Burners/core | Bootgly as-is | Bootgly overshoot | PHP as-is | PHP overshoot | Bootgly vs PHP (as-is) |
|--------:|-------------:|---------------|------------------:|-----------|--------------:|-----------------------:|
| 0.3 s | 0 | 0.42 / 2.56 / 3.04 ms | 2.0 ms | — | — | — |
| | 2 | 0.47 / 3.50 / 4.36 ms | 4.6 ms | — | — | — |
| | 4 | 0.47 / 4.87 / 6.34 ms | 6.5 ms | — | — | — |
| 1 s | 0 | 0.74 / 2.00 / 2.00 ms | 2 ms | 0.29 / 1.95 / 1.95 ms 🏆 | 2 ms | +159% (2.6× slower) |
| | 2 | 1.09 / 4.40 / 4.40 ms | 3 ms | 0.39 / 3.01 / 3.01 ms 🏆 | 9 ms | +178% (2.8× slower) |
| | 4 | 1.21 / 7.87 / 7.87 ms | 4 ms | 0.31 / 5.86 / 5.86 ms 🏆 | 10 ms | +288% (3.9× slower) |

**Per-try budget misses: none.** No sample of any load, opponent or round had
an as-is try past 0.3 s, let alone 1 s, and every sample came back answered.

**Reading.**

- *One lookup at a time*, the C library is faster: about 2× on the
  like-for-like dial (0.46 vs 0.22 ms idle), more on the lookup, where
  `gethostbynamel()` asks A alone and the node asks A and AAAA. The node pays
  for its Fibers, its event-loop wake-up and a UDP client per try.
- *Many lookups at once*, the async node wins by an order of magnitude: a
  native lookup blocks the whole process, so 50 lookups of 20 ms each take
  50 × 20 ms ≈ 1 s, while the node overlaps them in ~31 ms idle (~33×) and
  ~120 ms with 64 busy processes (~9.5×). On a worker, a blocking lookup also
  stalls every other connection it serves for that whole time.
- *The CI flake.* The slowest as-is answer under 64 busy processes took 11 ms
  (the whole lookup 15 ms): the 0.3 s per-try budget has more than 10× headroom.
  The failure this case was built for (`ubuntu-26.04`, PHP 8.5: 0.76 s for the
  whole lookup, then no address) needs the as-is try to stall past 0.3 s and
  the timers to run ~0.16 s late — far beyond anything CPU contention produced
  here. That points at a stall of the CI host itself (vCPU steal, a paused VM),
  not at the resolver; the spec's 1 s per try guards against those.
