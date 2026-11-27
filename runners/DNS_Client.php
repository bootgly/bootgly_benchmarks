<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly Benchmarks — DNS_Client Runner
 * --------------------------------------------------------------------------
 * Lookup-latency runner for resolvers. Each load names a resolution path;
 * every opponent script runs in a private user + network + mount namespace
 * (`unshare -rnm`), times one lookup after another against a loopback fake
 * nameserver, and writes one sample per lookup. The runner turns them into a
 * latency distribution (the report's Percentiles line), counts the lookups
 * that missed, and can load every core with CPU burners while a load runs.
 * --------------------------------------------------------------------------
 */

use Bootgly\ABI\Code\__String\Escapeable\Text\Formattable;
use Bootgly\ACI\Tests\Benchmark\Configs;
use Bootgly\ACI\Tests\Benchmark\Configs\Loads;
use Bootgly\ACI\Tests\Benchmark\Result;
use Bootgly\ACI\Tests\Benchmark\Runner;


return new class extends Runner
{
   use Formattable;

   public protected(set) string $name = 'dns_client';
   public string $metric = 'lookups/s';

   // * Config
   /** CPU burner processes per core while a load runs (0 = idle). */
   public int $burners = 0;
   /** Measured lookups per load (0 = the count each load declares). */
   public int $lookups = 0;
   /** Seconds the burners spin before the first lookup. */
   public float $settle = 0.5;
   /** @var list<float> Per-try budgets each sample is checked against, in seconds. */
   public array $budgets = [0.3, 1.0];

   // * Metadata
   /** @var list<resource> */
   private array $Burners = [];


   public function configure (array $options): void
   {
      $this->meta['cores'] = $this->count();
   }

   public function apply (array $values): void
   {
      parent::apply($values);

      $this->burners = max(0, (int) ($values['burners'] ?? 0));
      $this->lookups = max(0, (int) ($values['lookups'] ?? 0));
      $this->meta['burners-per-core'] = $this->burners;
      $this->meta['lookups'] = $this->lookups;
   }

   /**
    * Load loads from a directory of .php files.
    */
   public function load (string $dir): void
   {
      $this->loads = Loads::load($dir);
   }

   /**
    * @return array<string,array<string,string>>
    */
   public function banner (Configs $Configs): array
   {
      return [
         'Client' => [
            'Engines'   => 'Bootgly DNS_Client_CLI (resolve() on a worker-like loop) · PHP native (libc)',
            'Nameserver' => 'loopback fake (resolver spec fixture) on 127.0.0.1:53 of a private namespace',
            'Lookups'   => $this->lookups > 0 ? (string) $this->lookups : 'per load',
         ],
         'Load' => [
            'Cores'    => (string) $this->count(),
            'Burners'  => $this->burners > 0
               ? "{$this->burners} per core (" . ($this->burners * $this->count()) . ' processes)'
               : 'none (idle)',
         ],
      ];
   }

   public function run (Configs $Configs): array
   {
      $BOLD  = self::wrap(self::_BOLD_STYLE);
      $DIM   = self::wrap(self::_DIM_STYLE);
      $RED   = self::wrap(self::_RED_FOREGROUND);
      $RESET = self::_RESET_FORMAT;

      $results = [];

      foreach ($this->opponents as $Opponent) {
         // ? Filter (slug-normalized)
         if (
            $Configs->opponents !== null
            && !in_array(Configs::slug($Opponent->name), array_map(Configs::slug(...), $Configs->opponents), true)
         ) {
            continue;
         }

         echo "\n  ▶ {$Opponent->name}\n";
         $results[$Opponent->name] = [];

         foreach ($this->loads as $index => $Load) {
            if ($Configs->loads !== null && !in_array($index + 1, $Configs->loads, true)) {
               continue;
            }
            // ? A load some opponents cannot run (e.g. a sub-second libc timeout)
            if (
               $Load->opponents !== 'all'
               && !in_array(Configs::slug($Opponent->name), array_map(Configs::slug(...), explode(',', $Load->opponents)), true)
            ) {
               continue;
            }

            echo "\n  {$BOLD}{$Load->label}{$RESET}"
               . ($this->burners > 0 ? " {$DIM}· {$this->burners} burners/core{$RESET}" : " {$DIM}· idle{$RESET}")
               . "\n";

            // @ Load the machine, then measure
            $this->ignite();
            try {
               $data = $this->measure($Opponent->script, $Load->file, $Opponent->name, $index + 1);
            }
            finally {
               $this->extinguish();
            }

            if ($data === null) {
               echo "    {$RED}no samples (see the run directory's child logs){$RESET}\n";
               $results[$Opponent->name][$Load->label] = new Result;
               continue;
            }

            [$Result, $lines] = $this->summarize($data);
            foreach ($lines as $line) {
               echo "    {$line}\n";
            }
            $results[$Opponent->name][$Load->label] = $Result;
         }
      }

      return $results;
   }

   // # Measurement
   /**
    * Run the opponent for one load; its decoded samples, or null when it failed.
    *
    * @return null|array{scenario:string,timeout:float,lookups:int,concurrency?:int,wall:float,samples:list<array{ok:bool,empty:bool,total:int,lead:null|int,reply:null|int}>}
    */
   private function measure (string $script, string $loadFile, string $opponent, int $index): null|array
   {
      $relative = 'results/dns_client/' . Configs::slug($opponent) . "-l{$index}-"
         . bin2hex(random_bytes(8)) . '.json';
      $resultFile = $this->Artifacts !== null
         ? $this->Artifacts->resolve($relative)
         : sys_get_temp_dir() . '/bootgly_bench_dns_' . getmypid() . '_' . bin2hex(random_bytes(8)) . '.json';

      $environment = getenv();
      $environment['BENCHMARK_DNS_LOAD'] = $loadFile;
      $environment['BENCHMARK_DNS_LOOKUPS'] = (string) $this->lookups;
      $environment['BENCHMARK_RESULT_FILE'] = $resultFile;

      $Load = require $loadFile;
      $count = $this->lookups > 0 ? $this->lookups : (int) $Load['lookups'];
      // ! Every lookup may run its whole try budget several times; the fake's
      //   start, warmup and teardown take a few seconds more
      $timeout = ((float) $Load['timeout'] * 4 + 1.0) * ($count + 3) + 30.0;

      // ! A namespace of its own: the workload routes 127.0.0.1:53 and mounts its resolver files there
      //   (the child is exec'd directly, so the tool needs its absolute path)
      $unshare = trim((string) exec('command -v unshare 2>/dev/null'));
      if ($unshare === '') {
         fwrite(STDERR, "DNS_Client runner: `unshare` (util-linux) is required.\n");

         return null;
      }
      $child = $this->spawn(
         [$unshare, '-rnm', PHP_BINARY, $script],
         'dns-' . Configs::slug($opponent) . "-l{$index}",
         environment: $environment,
         timeout: $timeout,
      );
      if ($child['exit'] !== 0 || is_file($resultFile) === false) {
         return null;
      }

      $data = json_decode((string) file_get_contents($resultFile), true);
      if (!is_array($data) || !isset($data['samples']) || !is_array($data['samples'])) {
         return null;
      }

      /** @var array{scenario:string,timeout:float,lookups:int,concurrency?:int,wall:float,samples:list<array{ok:bool,empty:bool,total:int,lead:null|int,reply:null|int}>} $data */
      return $data;
   }

   /**
    * Turn one load's samples into a Result and the lines printed under it.
    *
    * @param array{scenario:string,timeout:float,lookups:int,concurrency?:int,wall:float,samples:list<array{ok:bool,empty:bool,total:int,lead:null|int,reply:null|int}>} $data
    *
    * @return array{0:Result,1:list<string>}
    */
   private function summarize (array $data): array
   {
      $samples = $data['samples'];
      $timeout = (float) $data['timeout'];
      $count = count($samples);

      $answered = array_values(array_filter($samples, static fn (array $Sample): bool => $Sample['ok']));
      $empty = count(array_filter($samples, static fn (array $Sample): bool => $Sample['empty']));
      $other = $count - count($answered) - $empty;

      $totals = array_column($samples, 'total');
      $leads = array_values(array_filter(array_column($samples, 'lead'), static fn ($v): bool => $v !== null));
      $replies = array_values(array_filter(array_column($answered, 'reply'), static fn ($v): bool => $v !== null));

      $searching = $data['scenario'] === 'search-timeout';
      $batching = $data['scenario'] === 'batch';

      // ! The as-is try, per scenario: asked as-is at once, the whole lookup is one try; after a
      //   dropped try, what is left of the lookup past that try's budget (an upper bound of the
      //   as-is try: it also holds the timer's lateness)
      $offset = $searching ? (int) round($timeout * 1e9) : 0;
      $tries = array_map(static fn (int $total): int => max(0, $total - $offset), $totals);

      $lines = [];
      $lines[] = sprintf('%-9s %s', $batching ? 'batch' : 'lookup', self::describe($totals));
      if ($searching) {
         $lines[] = sprintf('%-9s %s', 'lead', self::describe($leads) . '  (call → as-is query at the fake)');
      }
      if ($batching === false) {
         $lines[] = sprintf('%-9s %s', 'as-is', self::describe($replies) . '  (as-is query at the fake → answer)');
         $budget = [];
         foreach ($this->budgets as $seconds) {
            $over = count(array_filter($tries, static fn (int $ns): bool => $ns > $seconds * 1e9));
            $budget[] = sprintf('> %gs: %d/%d (%.1f%%)', $seconds, $over, $count, $count > 0 ? 100 * $over / $count : 0);
         }
         $lines[] = sprintf(
            '%-9s %s  (%s)',
            'try',
            implode(' · ', $budget),
            $searching ? sprintf('lookup − %gs dropped try', $timeout) : 'the whole lookup'
         );
      }
      $lines[] = sprintf(
         '%-9s answered %d/%d · empty %d · other %d  (per try: %gs)',
         'outcome', count($answered), $count, $empty, $other, $timeout
      );

      // ! The Percentiles line: the as-is answer after a dropped try (the try's own timeout would
      //   swamp the whole lookup), the whole lookup — or batch — otherwise
      $measured = $searching ? $replies : array_column($answered, 'total');
      $Result = new Result(
         // ! Lookups per second of lookup time: the fake's scripting between samples is not counted
         rps: array_sum($totals) > 0 ? $count * (int) ($data['concurrency'] ?? 1) / (array_sum($totals) / 1e9) : null,
         latency: $measured === [] ? null : self::format(self::rank($measured, 50)),
         responses: count($answered),
         failed: $count - count($answered),
         latencySummary: $measured === [] ? null : [
            'count' => count($measured),
            'sum_ns' => array_sum($measured),
            'min_ns' => min($measured),
            'p50_ns' => self::rank($measured, 50),
            'p95_ns' => self::rank($measured, 95),
            'p99_ns' => self::rank($measured, 99),
            'p99_9_ns' => self::rank($measured, 99.9),
            'max_ns' => max($measured),
            'fidelity' => true,
         ],
      );

      return [$Result, $lines];
   }

   /**
    * Nearest-rank percentile of nanosecond samples.
    *
    * @param list<int> $values
    */
   private static function rank (array $values, float $percentile): int
   {
      sort($values);
      $position = (int) ceil($percentile / 100 * count($values));

      return $values[max(0, min(count($values) - 1, $position - 1))];
   }

   /**
    * @param list<int> $values
    */
   private static function describe (array $values): string
   {
      if ($values === []) {
         return 'n/a';
      }

      return 'p50 ' . self::format(self::rank($values, 50))
         . ' · p99 ' . self::format(self::rank($values, 99))
         . ' · max ' . self::format(max($values))
         . ' · n ' . count($values);
   }

   private static function format (int $nanoseconds): string
   {
      return match (true) {
         $nanoseconds >= 1_000_000_000 => number_format($nanoseconds / 1e9, 3, '.', '') . 's',
         $nanoseconds >= 1_000_000 => number_format($nanoseconds / 1e6, 2, '.', '') . 'ms',
         default => number_format($nanoseconds / 1e3, 1, '.', '') . 'µs',
      };
   }

   // # CPU load
   private function count (): int
   {
      return max(1, (int) (exec('nproc 2>/dev/null') ?: 1));
   }

   /**
    * Start `burners × cores` busy-looping PHP processes.
    */
   private function ignite (): void
   {
      $total = $this->burners * $this->count();
      for ($i = 0; $i < $total; $i++) {
         $Process = proc_open(
            [PHP_BINARY, '-n', '-r', 'for (;;) {}'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
         );
         if ($Process !== false) {
            $this->Burners[] = $Process;
         }
      }

      if ($total > 0) {
         usleep((int) ($this->settle * 1_000_000));
      }
   }

   /**
    * Kill and reap every burner.
    */
   private function extinguish (): void
   {
      foreach ($this->Burners as $Process) {
         @proc_terminate($Process, 9);
         proc_close($Process);
      }
      $this->Burners = [];
   }

   public function __destruct ()
   {
      $this->extinguish();
   }
};
