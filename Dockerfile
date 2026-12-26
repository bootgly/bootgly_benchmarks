# syntax=docker/dockerfile:1
# ============================================================================
# bootgly/bootgly_benchmarks — self-contained cross-framework bench harness
#
# One image that runs the WHOLE benchmark in a single `docker run` — Bootgly
# plus one opponent, all in-process on loopback, no host setup. Competitor
# runtimes (Swoole, Workerman, RoadRunner, FrankenPHP, Hyperf, ReactPHP, AMPHP,
# Laravel Octane, Express/Node.js, Bun and PostgreSQL) live ONLY in this image —
# never in the Bootgly framework image, which stays dependency-free. Opt in per
# opponent with build ARGs.
#
# The opponent scripts launch their server natively (no docker-in-docker) —
# each guards on its own runtime capability (extension / vendor / binary), all
# baked in here — so the runner spawns every server locally and the client +
# servers share loopback: fair, and zero setup for the user.
#
# PostgreSQL (server + client) is ALWAYS baked in: every benchmark load set hits
# the database — `techempower` via /db /query /fortunes /updates /cached-queries,
# `benchmark` via the Bootgly /database/* probes — so the image is never useful
# without it. The entrypoint boots + seeds it locally, zero host setup.
#
# The base is the published framework image. It is REQUIRED — name the exact
# version, since bootgly/bootgly has no `latest` and no stable moving alias
# (`latest` belongs to bootgly/bootgly.kit):
#   docker build -f Dockerfile \
#     --build-arg BOOTGLY_FRAMEWORK_IMAGE=bootgly/bootgly:<version>  \
#     --build-arg WITH_SWOOLE=1 \
#     -t bootgly/bootgly_benchmarks:swoole .
#
#   docker run --rm bootgly/bootgly_benchmarks:swoole test benchmark HTTP_Server_CLI \
#     --opponents=bootgly,swoole --runner=tcp_client --loads=techempower:1
# ============================================================================

# ! Base: the Bootgly FRAMEWORK image — the harness runs Bootgly as a
#   contender and never touches the Console/Web platforms, so it builds on the
#   ingredient, not on the kit. The retired `bootgly/bootgly:full` used to bake
#   the benchmark cases itself; they are copied here now, by the repo that owns
#   them.
#
#   NO DEFAULT, on purpose. `bootgly/bootgly` publishes no moving stable alias,
#   so any default would have to be a channel one (`rc`, `beta`) — which freezes
#   on the last pre-release the moment a stable ships, and would then bake every
#   contender image on pre-release code while reporting success. Naming the base
#   is one flag; guessing it wrong is a silent wrong benchmark.
#   BuildKit lints the two `FROM ${BOOTGLY_FRAMEWORK_IMAGE}` stages below with
#   `InvalidDefaultArgInFrom` because of this — that warning IS the intent, not
#   a defect to fix by inventing a default.
ARG BOOTGLY_FRAMEWORK_IMAGE
# ! Global scope on purpose: the stage selection below expands it in a `FROM`,
#   and `FROM` only sees ARGs declared before the first stage. Declared again
#   inside the bench stage, where the RUN guards read it.
ARG WITH_FRANKENPHP=0

# ! FrankenPHP source — consumed by the COPY in the bench stage below.
#
#   Pinned by IMMUTABLE IMAGE DIGEST, not by a release-asset checksum, because
#   php/frankenphp REBUILDS AND RE-UPLOADS the binaries of already-published
#   releases: v1.12.5 got its asset 13h after publication, v1.12.6 17 days
#   after, v1.12.7 9 days after. A pinned sha256 against those assets is
#   therefore guaranteed to break — it is not a matter of picking a newer tag.
#   Check any candidate with:
#     gh api repos/php/frankenphp/releases/tags/<tag> \
#       --jq '.published_at, (.assets[] | select(.name=="frankenphp-linux-x86_64") | .created_at)'
#   An asset NEWER than its release means the artifact was swapped after publication.
#
#   The image tag also pins the embedded PHP. That matters for benchmark
#   validity: the standalone binary carries its own PHP, and the rebuilt v1.12.4
#   asset ships PHP 8.5.8 — it would have raced every other opponent (and
#   Bootgly) on a different PHP than the base image provides. `php8.4.24` keeps
#   the whole comparison on one runtime.
FROM dunglas/frankenphp:1.12.7-php8.4.24-bookworm@sha256:cef99f108009ed60c6d60261c8edc17104fce06aafaf24c21119cd4b4c704aa7 AS frankenphp-1
# ? Everything lands under /opt/frankenphp, NEVER in /usr/local/lib: the bench
#   base image already ships its own /usr/local/lib/libphp.so, and FrankenPHP
#   carries one too. Copying over it would swap the PHP library out from under
#   the very image used to benchmark Bootgly against FrankenPHP.
#
#   The opponent resolves the binary through the PATH (`command -v frankenphp`),
#   so a wrapper is enough to point it at the private lib directory. The wrapper
#   ships INSIDE this payload on purpose — if it existed while the real binary
#   did not, the opponent's capability guard would pass and then fail at launch.
RUN set -eux; \
    mkdir -p /out/opt/frankenphp/bin /out/opt/frankenphp/lib /out/usr/local/bin; \
    cp /usr/local/bin/frankenphp /out/opt/frankenphp/bin/; \
    cp /usr/local/lib/libphp.so /usr/local/lib/libwatcher-c.so.0 /out/opt/frankenphp/lib/; \
    printf '%s\n' \
      '#!/bin/sh' \
      '# Wrapper — keeps FrankenPHP on its own libphp.so without touching the image base.' \
      'LD_LIBRARY_PATH=/opt/frankenphp/lib' \
      'export LD_LIBRARY_PATH' \
      'exec /opt/frankenphp/bin/frankenphp "$@"' \
      > /out/usr/local/bin/frankenphp; \
    chmod +x /out/usr/local/bin/frankenphp

# ? WITH_FRANKENPHP=0 — an empty payload, so the COPY below lands nothing and
#   the other nine opponent images do not carry FrankenPHP's 75 MB.
FROM ${BOOTGLY_FRAMEWORK_IMAGE} AS frankenphp-0
RUN mkdir -p /out

# ! Stage selection. `FROM` expands variables (global-scope ARG only); `--from`
#   does NOT — Docker rejects it outright — so the choice is made here and the
#   bench stage copies from a fixed name.
FROM frankenphp-${WITH_FRANKENPHP} AS frankenphp-selected

FROM ${BOOTGLY_FRAMEWORK_IMAGE} AS bench

# * Opt-in opponents (0 = off, 1 = on). PostgreSQL is NOT an opt-in — it is
#   always installed below (every load set needs the database).
ARG WITH_SWOOLE=0
ARG WITH_WORKERMAN=0
ARG WITH_ROADRUNNER=0
ARG WITH_FRANKENPHP=0
ARG WITH_HYPERF=0
ARG WITH_REACTPHP=0
ARG WITH_AMPHP=0
ARG WITH_LARAVEL_OCTANE=0
ARG WITH_EXPRESS=0
ARG WITH_BUN=0
# ! No-op switch: the `bootgly` tag is the harness with no opponent baked in,
#   and the CI matrix passes one WITH_* per row. Declared so that row consumes
#   a real ARG instead of tripping the "build arg not consumed" warning.
ARG WITH_NOTHING=0

# ! Composer (build-time) for opponents that vendor PHP packages
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV BOOTABLES=/bootgly_benchmarks/HTTP_Server_CLI/bootables

# ! Tools the benchmark runner shells out to (port probing, readiness, nproc)
RUN set -eux; \
      apt-get update; \
      apt-get install -y --no-install-recommends curl lsof procps; \
      rm -rf /var/lib/apt/lists/*

# ! PostgreSQL — ALWAYS installed: server + client + the `pdo_pgsql` PHP driver.
#   Every benchmark load set hits the DB (techempower /db /query /fortunes /updates
#   /cached-queries + the Bootgly /database/* probes), and every opponent EXCEPT
#   Bootgly talks to PostgreSQL through pdo_pgsql (Bootgly uses its own native wire
#   driver). libpq5 (pdo_pgsql runtime) ships with the postgresql packages; only the
#   libpq-dev build header is purged. The entrypoint boots + seeds the DB at run time.
RUN set -eux; \
      apt-get update; \
      apt-get install -y --no-install-recommends postgresql postgresql-client libpq-dev; \
      docker-php-ext-install -j"$(nproc)" pdo_pgsql; \
      apt-get purge -y libpq-dev; apt-get autoremove -y; \
      rm -rf /var/lib/apt/lists/*

# ! The benchmark cases — the sibling layout the runner resolves as
#   BOOTGLY_WORKING_DIR . '../bootgly_benchmarks/'. Copied BEFORE the opponent
#   steps (several install a bootable's own vendor tree) but AFTER the apt
#   layers: editing a case must not re-run PostgreSQL and every opponent install.
COPY . /bootgly_benchmarks/

# # Opponents
# ! Swoole — cross-framework opponent (also the runtime Hyperf and Laravel Octane
#   are built on). pdo_pgsql is already installed above. Built from a pinned,
#   checksummed source tarball via phpize (no `pecl` dependency, since
#   `php:8.6-nts-bookworm` drops pecl). Swoole 6.3.x refuses PHP >= 8.6; on
#   PHP 8.6+ build from the pinned 6.4 branch commit that supports PHP 8.3–8.6
#   until a stable Swoole 6.4.0 release ships.
RUN if [ "$WITH_SWOOLE" = "1" ] || [ "$WITH_HYPERF" = "1" ] || [ "$WITH_LARAVEL_OCTANE" = "1" ]; then set -eux; \
      apt-get update; \
      apt-get install -y --no-install-recommends $PHPIZE_DEPS libbrotli1 libbrotli-dev libssl-dev; \
      if php -r 'exit(PHP_VERSION_ID >= 80600 ? 0 : 1);'; then \
        SWOOLE_URL='https://github.com/swoole/swoole-src/archive/1ca21981cb498e7d295b69b840a8bbf6603f68db.tar.gz'; \
        SWOOLE_SHA256='cd3d62fb63a66f7771fe690d84af18de7b3ad15f1b39454289f4e459bccdb4da'; \
      else \
        SWOOLE_URL='https://github.com/swoole/swoole-src/archive/refs/tags/v6.3.3.tar.gz'; \
        SWOOLE_SHA256='c04c4f5685d7bbeb99408af43d0cb773243e8be1edfa681b3ef3176ee71a1308'; \
      fi; \
      curl -fsSL "$SWOOLE_URL" -o /tmp/swoole.tar.gz; \
      echo "${SWOOLE_SHA256}  /tmp/swoole.tar.gz" | sha256sum -c -; \
      mkdir -p /tmp/swoole; \
      tar -xzf /tmp/swoole.tar.gz -C /tmp/swoole --strip-components=1; \
      (cd /tmp/swoole && phpize && ./configure && make -j"$(nproc)" && make install); \
      docker-php-ext-enable swoole; \
      printf 'swoole.use_shortname=Off\n' > /usr/local/etc/php/conf.d/zz-swoole.ini; \
      apt-get purge -y $PHPIZE_DEPS libbrotli-dev libssl-dev; \
      rm -rf /var/lib/apt/lists/* /tmp/swoole /tmp/swoole.tar.gz /tmp/pear; \
    fi

# ! Workerman — pure-PHP, composer vendor only
RUN if [ "$WITH_WORKERMAN" = "1" ]; then set -eux; \
      apt-get update; apt-get install -y --no-install-recommends git unzip; rm -rf /var/lib/apt/lists/*; \
      cd "$BOOTABLES/workerman"; composer install --no-interaction --no-progress --no-dev; \
    fi

# ! RoadRunner — composer vendor + the `rr` Go binary. `get-binary` needs
#   spiral/roadrunner-cli ^3.1 (bootable composer.json): 2.x skips only `.deb`
#   assets and grabs the `.rpm` RoadRunner 3.3.1+ publishes beside the tarball.
RUN if [ "$WITH_ROADRUNNER" = "1" ]; then set -eux; \
      apt-get update; apt-get install -y --no-install-recommends git unzip; rm -rf /var/lib/apt/lists/*; \
      cd "$BOOTABLES/roadrunner"; composer install --no-interaction --no-progress; \
      php ./vendor/bin/rr get-binary; chmod +x ./rr; \
    fi

# ! Hyperf — Swoole framework (Swoole already installed above), composer vendor
RUN if [ "$WITH_HYPERF" = "1" ]; then set -eux; \
      apt-get update; apt-get install -y --no-install-recommends git unzip; rm -rf /var/lib/apt/lists/*; \
      cd "$BOOTABLES/hyperf"; composer install --no-interaction --no-progress; \
    fi

# ! FrankenPHP — the binary, its two private libraries and the PATH wrapper,
#   taken from the official image pinned by digest at the top of this file.
#   Empty when WITH_FRANKENPHP=0, so this copies nothing into the other nine
#   opponent images. No ldconfig: the libraries stay out of the linker's search
#   path by design, reached only through the wrapper's LD_LIBRARY_PATH.
COPY --from=frankenphp-selected /out/ /

# ! ReactPHP — pure-PHP async (react/*, voryx/pgasync over the wire protocol). pcntl +
#   sockets are already in the base image, so only the composer vendor is added here.
RUN if [ "$WITH_REACTPHP" = "1" ]; then set -eux; \
      apt-get update; apt-get install -y --no-install-recommends git unzip; rm -rf /var/lib/apt/lists/*; \
      cd "$BOOTABLES/reactphp"; composer install --no-interaction --no-progress --no-dev; \
    fi

# ! AMPHP — Amp v3 fibers; amphp/postgres needs ext-pgsql (the `pgsql` extension, NOT
#   pdo_pgsql). pcntl is already in the base; libpq5 (ext-pgsql runtime) stays alive via
#   postgresql-client, so only the libpq-dev header + phpize deps are added then purged.
RUN if [ "$WITH_AMPHP" = "1" ]; then set -eux; \
      apt-get update; \
      apt-get install -y --no-install-recommends $PHPIZE_DEPS libpq-dev git unzip; \
      docker-php-ext-install -j"$(nproc)" pgsql; \
      cd "$BOOTABLES/amphp"; composer install --no-interaction --no-progress --no-dev; \
      apt-get purge -y $PHPIZE_DEPS libpq-dev; apt-get autoremove -y; \
      rm -rf /var/lib/apt/lists/* /tmp/pear; \
    fi

# ! Laravel Octane — Swoole-served Laravel (swoole installed above; pdo_pgsql from the PG
#   block, pcntl in the base). composer vendors laravel/octane + the runtime tree; clear
#   the bootstrap cache and create the storage dirs Octane expects.
RUN if [ "$WITH_LARAVEL_OCTANE" = "1" ]; then set -eux; \
      apt-get update; apt-get install -y --no-install-recommends git unzip; rm -rf /var/lib/apt/lists/*; \
      cd "$BOOTABLES/laravel"; rm -rf bootstrap/cache/*.php; \
      for i in 1 2 3; do \
        composer install --no-interaction --no-progress --no-dev --optimize-autoloader && break; \
        echo "composer retry $i"; sleep 5; \
      done; \
      mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs run; \
    fi

# ! Express — Node.js 22 (NodeSource) + the bootable's npm vendor (express, pg,
#   koffi — koffi ships prebuilt FFI binaries, no node-gyp toolchain needed).
#   The worker evidence lease uses flock(2) through koffi at run time.
RUN if [ "$WITH_EXPRESS" = "1" ]; then set -eux; \
      apt-get update; \
      apt-get install -y --no-install-recommends ca-certificates curl gnupg; \
      curl -fsSL https://deb.nodesource.com/setup_22.x | bash -; \
      apt-get install -y --no-install-recommends nodejs; \
      rm -rf /var/lib/apt/lists/*; \
      cd "$BOOTABLES/express"; npm ci --omit=dev --no-audit --no-fund; \
    fi

# ! Bun — pinned linux/amd64 release binary (same verify-before-install policy
#   as FrankenPHP: a mutable or corrupted download must not enter a benchmark
#   image unnoticed) + the bootable's vendor (pg only; flock(2) comes from
#   bun:ffi, zero dependencies).
RUN if [ "$WITH_BUN" = "1" ]; then set -eux; \
      apt-get update; apt-get install -y --no-install-recommends unzip; rm -rf /var/lib/apt/lists/*; \
      curl -fsSL https://github.com/oven-sh/bun/releases/download/bun-v1.1.43/bun-linux-x64.zip \
        -o /tmp/bun.zip; \
      echo '8f98aa87091557647dc23c65c3206b14ee902c8e27d0203daa1200b2d1fa3c21  /tmp/bun.zip' \
        | sha256sum -c -; \
      unzip -j /tmp/bun.zip bun-linux-x64/bun -d /usr/local/bin; \
      chmod +x /usr/local/bin/bun; rm /tmp/bun.zip; \
      cd "$BOOTABLES/bun"; bun install --frozen-lockfile --production; \
    fi

# # Entrypoint
# ! PID 1 must reap orphaned opponent descendants. Keep this late in the image
#   so lifecycle hardening does not invalidate the expensive opponent layers.
RUN set -eux; \
      apt-get update; \
      apt-get install -y --no-install-recommends tini; \
      rm -rf /var/lib/apt/lists/*

# ! Boot + seed a local PostgreSQL (trust auth) so every DB route works with zero
#   host setup, then hand off to the bootgly CLI. --no-sync: this is a throwaway
#   bench database, so skip fsync (also avoids an initdb fsync storm on overlayfs).
#   DB_* default to the local cluster but stay overridable via `docker run -e`.
RUN cat > /usr/local/bin/bench-entrypoint.sh <<'EOF' && chmod +x /usr/local/bin/bench-entrypoint.sh
#!/bin/sh
set -e

export DB_HOST="${DB_HOST:-127.0.0.1}" DB_PORT="${DB_PORT:-5432}" \
       DB_NAME="${DB_NAME:-bootgly}" DB_USER="${DB_USER:-postgres}" DB_PASS="${DB_PASS:-}"

PGBIN="$(ls -d /usr/lib/postgresql/*/bin 2>/dev/null | sort -V | tail -1)"
PGDATA=/var/lib/postgresql/bench
if [ -n "$PGBIN" ]; then
   if [ ! -s "$PGDATA/PG_VERSION" ]; then
      install -d -o postgres -g postgres "$PGDATA"
      runuser -u postgres -- "$PGBIN/initdb" -D "$PGDATA" -A trust -U postgres --no-sync >/dev/null
   fi
   # Scale max_connections to the host. Bootgly runs ~nproc/2 workers, each an async
   # event loop with a DB pool of up to 8 connections (ADI\Database DEFAULT_POOL_MAX),
   # so the held-connection routes (/query, /updates pipeline N reads on one pooled
   # connection) peak around nproc*4 open connections — plus idle pooled connections
   # carried over between loads and short bursts. PostgreSQL's default cap (100) is far
   # too low on many-core hosts and surfaces as HTTP 500 ("sorry, too many clients
   # already") on exactly those routes. Give generous headroom (like the TechEmpower
   # reference PG configs), scaled to the box so small hosts still start cleanly.
   MAXC=$(( $(nproc 2>/dev/null || echo 4) * 8 + 256 ))
   runuser -u postgres -- "$PGBIN/pg_ctl" -D "$PGDATA" \
      -o "-c listen_addresses=127.0.0.1 -p $DB_PORT -k /tmp -c max_connections=$MAXC" -w -t 25 start >/dev/null
   runuser -u postgres -- "$PGBIN/createdb" -h 127.0.0.1 -p "$DB_PORT" -U postgres "$DB_NAME" 2>/dev/null || true
fi

exec bootgly "$@"
EOF

# ! Keep a real PID 1 reaper around the benchmark supervisor. Opponent wrappers
#   intentionally create isolated sessions; if one of their leaders crashes,
#   tini adopts and reaps the orphaned descendants instead of leaving zombies
#   that make a quiescence check observe the process group forever.
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/bench-entrypoint.sh"]
CMD ["help"]
