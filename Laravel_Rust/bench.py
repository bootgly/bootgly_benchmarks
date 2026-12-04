#!/usr/bin/env python3
"""Laravel Rust 0.1.0 (and Laravel Go 0.1.1) vs Bootgly — the same Chirper API, the same MySQL, one machine.

Memory: every cell records the servers' PSS (proportional set size, summed over all their processes,
so the pages Bootgly's master and workers share count once) at rest right after start, and its peak
under load, sampled every 0.5 s. MySQL is left out: all servers share it.

An idle gate runs before anything starts, and every measured window is checked for foreign CPU:
the machine's busy jiffies minus the server, mysqld + docker-proxy and oha itself. A window whose
foreign CPU exceeds FOREIGN_MAX cores is thrown away and re-run, up to 3 tries.

Phase A (optional): A/B of two MySQL Decoder files on Bootgly, 1 CPU, /chirps mix, ABBA x2.
                    Runs only when DECODER_BASE and DECODER_FIX are set.
Phase B: 1 CPU and 8 CPUs x plaintext / json / chirps, 2 passes, server order alternating per cell
         and flipped on pass 2.

Environment:
  LR_DIR        laravel-rust/ of laravel/laravel-framework-benchmarking-2026, patched and built
                (cargo build --release) and migrated — see README.md
  BG_DIR        a Bootgly checkout with this folder's Chirper/ at projects/Benchmark/Chirper
  GO_DIR        optional: laravel-go/ of the same repository, patched, built (./app) and migrated —
                adds Laravel Go as a third server, on port 8002
  MYSQL         the MySQL container name (default: lrbench-mysql)
  LOADGEN       CPUs for oha (default: 8-15); the servers use 0 and 0-7
  FOREIGN_MAX   default 0.25 cores; LOAD_MAX default 0.5 (1-min loadavg)
  PHASES        default B (AB with the Decoder A/B)

Run: python3 -I bench.py   — results land in results/<timestamp>/ next to this file.
"""
import json
import os
import resource
import shutil
import signal
import subprocess
import sys
import time
import urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
LR_DIR = os.environ['LR_DIR']
BG_DIR = os.environ['BG_DIR']
GO_DIR = os.environ.get('GO_DIR', '')
SERVERS = ['laravel-rust', 'bootgly'] + (['laravel-go'] if GO_DIR else [])
MYSQL_NAME = os.environ.get('MYSQL', 'lrbench-mysql')
LOADGEN = os.environ.get('LOADGEN', '8-15')
FOREIGN_MAX = float(os.environ.get('FOREIGN_MAX', '0.25'))
LOAD_MAX = float(os.environ.get('LOAD_MAX', '0.5'))
PHASES = os.environ.get('PHASES', 'B')
DEC = f'{BG_DIR}/Bootgly/ADI/Databases/SQL/Drivers/MySQL/Decoder.php'
OUT = f'{HERE}/results/' + time.strftime('%Y%m%d-%H%M%S')
HZ = os.sysconf('SC_CLK_TCK')

os.makedirs(OUT)
TABLE = open(f'{OUT}/table.tsv', 'w')
TABLE.write('phase\tpass\tscenario\tload\tvariant\treq/s\tp50ms\tp99ms\t2xx\tnon2xx\tsrv_us_req\tforeign_cores\ttries\tidle_mb\tpeak_mb\n')


def log(msg):
   line = f'[{time.strftime("%T")}] {msg}'
   print(line, flush=True)
   with open(f'{OUT}/log.txt', 'a') as f:
      f.write(line + '\n')


def sh(*args, **kw):
   return subprocess.run(args, capture_output=True, text=True, **kw).stdout.strip()


def busy():
   v = [int(x) for x in open('/proc/stat').readline().split()[1:9]]
   return v[0] + v[1] + v[2] + v[5] + v[6] + v[7]   # user nice system irq softirq steal


def ticks(pids):
   t = 0
   for p in pids:
      try:
         s = open(f'/proc/{p}/stat').read().rsplit(')', 1)[1].split()
         t += int(s[11]) + int(s[12])
      except (OSError, IndexError, ValueError):
         pass
   return t


def pss(pids):
   kb = 0
   for p in pids:
      try:
         for line in open(f'/proc/{p}/smaps_rollup'):
            if line.startswith('Pss:'):
               kb += int(line.split()[1])
               break
      except (OSError, ValueError):
         pass
   return kb / 1024


def foreign_procs():
   found = []
   for name in ('php', 'chrome-headless-shell', 'cargo', 'rustc', 'oha', 'wrk', 'node'):
      out = sh('pgrep', '-x', name)
      if out:
         found.append(f'{name}:{out.replace(chr(10), ",")}')
   if sh('pgrep', '-f', 'vendor/bin/phpstan'):
      found.append('phpstan')
   return found


def gate():
   ok = 0
   for _ in range(720):   # up to 60 min, 5 s windows
      b0, w0 = busy(), time.monotonic()
      time.sleep(5)
      cores = (busy() - b0) / HZ / (time.monotonic() - w0)
      l1 = float(open('/proc/loadavg').read().split()[0])
      fp = foreign_procs()
      heavy = [x for x in fp if x.startswith(('phpstan', 'chrome-headless-shell', 'cargo', 'rustc', 'oha', 'wrk'))]
      ok = ok + 1 if (l1 < LOAD_MAX and cores < FOREIGN_MAX and not heavy) else 0
      if ok >= 3:
         break
   gov = open('/sys/devices/system/cpu/cpu0/cpufreq/scaling_governor').read().strip()
   log(f'gate load1={l1} busy={cores:.2f} cores ok={ok} procs={fp} governor={gov}')
   if ok < 3:
      log('ABORT: machine never went idle')
      sys.exit(2)
   return gov


GOV = gate()
MYSQL = [sh('docker', 'inspect', '-f', '{{.State.Pid}}', MYSQL_NAME)] + sh('pgrep', '-x', 'docker-proxy').split()


def ready(port):
   for _ in range(100):
      try:
         urllib.request.urlopen(f'http://127.0.0.1:{port}/plaintext', timeout=1).read()
         return True
      except OSError:
         time.sleep(0.2)
   return False


def start(name, cpus, workers, pool):
   if name == 'laravel-rust':
      env = dict(os.environ, DB_MAX_CONNECTIONS=str(pool))
      P = subprocess.Popen(['taskset', '-c', cpus, './target/release/chirper-laravel-rust', 'serve'], cwd=LR_DIR,
                           env=env, stdout=open(f'{OUT}/laravel-rust.log', 'a'), stderr=subprocess.STDOUT)
      port = 8000
   elif name == 'laravel-go':
      env = dict(os.environ, DB_MAX_CONNECTIONS=str(pool))
      P = subprocess.Popen(['taskset', '-c', cpus, './app'], cwd=GO_DIR,
                           env=env, stdout=open(f'{OUT}/laravel-go.log', 'a'), stderr=subprocess.STDOUT)
      port = 8002
   else:
      env = dict(os.environ, BOOTGLY_WORKERS=str(workers), DB_POOL_MAX=str(pool))
      subprocess.run(['taskset', '-c', cpus, 'timeout', '30', 'php', 'bootgly', 'project', 'Benchmark/Chirper', 'start'],
                     cwd=BG_DIR, env=env, stdout=open(f'{OUT}/bootgly.log', 'a'), stderr=subprocess.STDOUT)
      P = None
      port = 8001
   if not ready(port):
      log(f'ERROR: {name} did not start')
      stop(name, P)
      return None, None, []
   if P is not None:
      pids = [str(P.pid)]
   else:
      pids = sh('lsof', '-t', '-iTCP:8001', '-sTCP:LISTEN').split()
   return P, port, pids


def stop(name, P):
   if name in ('laravel-rust', 'laravel-go'):
      if P is not None:
         P.send_signal(signal.SIGTERM)
         try:
            P.wait(10)
         except subprocess.TimeoutExpired:
            P.kill()
   else:
      subprocess.run(['timeout', '30', 'php', 'bootgly', 'project', 'Benchmark/Chirper', 'stop'], cwd=BG_DIR,
                     capture_output=True)
   time.sleep(1.5)


def mix(port):
   # The original benchmark's traffic mix: 50% feed, 20% page 2, 10% page 1, 20% detail
   f = f'{OUT}/mix-{port}.txt'
   urls = [f'http://127.0.0.1:{port}/api/v1/chirps'] * 5 + [f'http://127.0.0.1:{port}/api/v1/chirps?page=2'] * 2
   urls += [f'http://127.0.0.1:{port}/api/v1/chirps?page=1', f'http://127.0.0.1:{port}/api/v1/chirps/37',
            f'http://127.0.0.1:{port}/api/v1/chirps/142']
   open(f, 'w').write('\n'.join(urls) + '\n')
   return f


def target(load, port):
   if load == 'chirps':
      return 64, ['--urls-from-file', mix(port)]
   return 256, [f'http://127.0.0.1:{port}/{load}']


def measure(phase, npass, scenario, load, variant, port, pids, seconds):
   conns, args = target(load, port)
   oha = ['taskset', '-c', LOADGEN, 'oha', '--no-tui', '-c', str(conns)]
   time.sleep(1)
   idle = pss(pids)   # at rest: started, before any load
   subprocess.run(oha + ['-z', '2s'] + args, capture_output=True)   # warmup
   for tries in range(1, 4):
      gov = open('/sys/devices/system/cpu/cpu0/cpufreq/scaling_governor').read().strip()
      if gov != GOV:
         log(f'ABORT: governor changed to {gov}')
         sys.exit(3)
      out = f'{OUT}/{phase}{npass}-{scenario}-{load}-{variant}.json'
      r0 = resource.getrusage(resource.RUSAGE_CHILDREN)
      b0, s0, m0, w0 = busy(), ticks(pids), ticks(MYSQL), time.monotonic()
      O = subprocess.Popen(oha + ['-z', f'{seconds}s', '--output-format', 'json'] + args,
                           stdout=open(out, 'w'), stderr=subprocess.DEVNULL)
      peak = 0.0
      while O.poll() is None:
         peak = max(peak, pss(pids))
         time.sleep(0.5)
      b1, s1, m1, w1 = busy(), ticks(pids), ticks(MYSQL), time.monotonic()
      r1 = resource.getrusage(resource.RUSAGE_CHILDREN)
      oha_ticks = ((r1.ru_utime + r1.ru_stime) - (r0.ru_utime + r0.ru_stime)) * HZ
      foreign = max(0.0, (b1 - b0) - (s1 - s0) - (m1 - m0) - oha_ticks) / HZ / (w1 - w0)
      d = json.load(open(out))
      codes = d.get('statusCodeDistribution', {})
      ok = sum(v for k, v in codes.items() if k.startswith('2'))
      bad = sum(v for k, v in codes.items() if not k.startswith('2'))
      p = d.get('latencyPercentiles', {})
      srv = (s1 - s0) / HZ * 1e6 / max(ok, 1)
      if foreign <= FOREIGN_MAX:
         break
      log(f'  contaminated: {scenario} {load} {variant} foreign={foreign:.2f} cores (try {tries}), retrying')
      time.sleep(10)
   row = [phase, npass, scenario, load, variant, f"{d['summary']['requestsPerSec']:.0f}", f"{(p.get('p50') or 0) * 1000:.2f}",
          f"{(p.get('p99') or 0) * 1000:.2f}", ok, bad, f'{srv:.1f}', f'{foreign:.2f}', tries,
          f'{idle:.1f}', f'{peak:.1f}']
   TABLE.write('\t'.join(map(str, row)) + '\n')
   TABLE.flush()
   log('  ' + ' '.join(map(str, row)))


ORIGINAL = f'{OUT}/Decoder.orig.php'
shutil.copy(DEC, ORIGINAL)
try:
   if 'A' in PHASES:
      variants = {'base': os.environ['DECODER_BASE'], 'fix': os.environ['DECODER_FIX']}
      log('Phase A: Decoder A/B, Bootgly 1 CPU /chirps')
      bodies = {}
      for npass in (1, 2):
         for step in ('base', 'fix', 'fix', 'base'):
            shutil.copy(variants[step], DEC)
            P, port, pids = start('bootgly', '0', 1, 20)
            if port is None:
               continue
            body = b''.join(urllib.request.urlopen(f'http://127.0.0.1:{port}{u}').read()
                            for u in ('/api/v1/chirps', '/api/v1/chirps?page=2', '/api/v1/chirps/37'))
            bodies.setdefault(step, body)
            measure('A', npass, '1cpu', 'chirps', step, port, pids, 8)
            stop('bootgly', P)
         shutil.copy(ORIGINAL, DEC)
      log(f'responses identical: {bodies.get("base") == bodies.get("fix")}')

   if 'B' in PHASES:
      log(f'Phase B: {" vs ".join(SERVERS)}')
      cell = 0
      for npass in (1, 2):
         for label, cpus, workers, pbg, plr in (('1cpu', '0', 1, 20, 20), ('8cpu', '0-7', 8, 3, 24)):
            for load in ('plaintext', 'json', 'chirps'):
               cell += 1
               # The server that goes first rotates per cell (6 cells a pass, so a cell keeps its
               # rotation); pass 2 runs each cell's order backwards
               k = cell % len(SERVERS)
               order = SERVERS[k:] + SERVERS[:k]
               if npass == 2:
                  order.reverse()
               for name in order:
                  P, port, pids = start(name, cpus, workers, pbg if name == 'bootgly' else plr)
                  if port is None:
                     continue
                  measure('B', npass, label, load, name, port, pids, 5)
                  stop(name, P)
finally:
   shutil.copy(ORIGINAL, DEC)
   log(f'Decoder restored; END {os.path.relpath(OUT, HERE)}')
   TABLE.close()
   print(open(f'{OUT}/table.tsv').read())
