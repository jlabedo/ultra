# Development and verification

For a consuming application, [install Ultra from GitHub](#installing-in-an-application).
For repository work, [set up the checkout](#setup) and select the checks below.

## Verification

| Change | Check | Completion criterion |
| --- | --- | --- |
| Behavior | [Context tests](#tests), including [PostgreSQL](#postgresql-tests) for persistence | Each changed guarantee has a passing functional case. Report skipped coverage. |
| PHP source | [Mago](#mago) | Formatting, lint and analysis pass for their configured scopes. |
| Installation or package isolation | [Composer consumers](#composer-consumers) | The affected application installs and runs with its declared dependencies. |
| Test design | [Guarantee workflow](#refactoring-tests) | Each guarantee has an owner and removed cases have equivalent protection. |
| Test duration or mutation coverage | [Timing audit](#timing-audit) or [mutation testing](#mutation-testing) | Compare identical selections under the same conditions. |
| Performance | [Benchmarks](#benchmarks) | Validate sample results before comparing timings. |
| Documentation | [Documentation checks](#documentation-changes) | Changed pages and incoming links resolve, including anchors. |

## Setup

Read root [composer.json](../composer.json) for runtime requirements and scripts. Run `composer install`; its tooling bootstrap installs the development tools used by the wrappers in `bin/`.

The versioned [tools/composer.lock](../tools/composer.lock) pins development tools and their dependencies for local and CI installations. To update them, run `composer update --working-dir=tools` and commit the updated lock file.

For Postgres integration, start the database defined by [docker-compose.yml](../docker-compose.yml) with `docker compose up -d`.

## Tests

Run [PHPUnit](../bin/phpunit) from the repository root ([configuration](../phpunit.xml)):

```bash
bin/phpunit
bin/phpunit --coverage-text
bin/phpunit src/StoredState/Tests
```

For worker processes, fixture isolation, SQL traces or tooling, locate the [shared testing suite](../src/Testing/Tests/README.md).
For functional application tests with Ultra's storage in memory across Symfony kernel reboots,
see [in-memory test sessions](testing/in-memory.md).

### Composer consumers

[ComposerConsumerTest](../src/Testing/Tests/ComposerConsumerTest.php) installs `ultra/ultra` in
two separate applications without development dependencies. The first compiles the mapper and
Symfony container and commits a native PostgreSQL pipeline without Doctrine. The second explicitly
requires Doctrine DBAL 4 and rolls back writes from both adapters in one Doctrine transaction.
The suite requires Composer on `PATH`, network access and the [PostgreSQL test database](#postgresql-tests).
Run it with `bin/phpunit --group slow src/Testing/Tests/ComposerConsumerTest.php`.

With `pdo_sqlite`, a standalone `ultra/dbal-doctrine` consumer commits a SQLite write in a
pipeline without installing the PostgreSQL packages or `ultra/unit-of-work`.
The same suite exercises [SQL composition](sql/README.md) without a database package, in-memory test services and
read-model maintenance through DependencyInjection with Symfony Config and HttpKernel absent.
The Schema cases validate history without a database adapter and exercise Symfony migration
commands on a native PostgreSQL session. The native Mapped Table, Event Store, Projection and
outbox cases use the [PostgreSQL test database](#postgresql-tests) to write
and read through [Ultra DBAL](dbal/README.md) with Doctrine absent. The projection case checks rollback and retry after a worker SQL error.
The outbox case commits personal data and messages together, erases the private value and
checks that the worker receives only the original reference.

### PostgreSQL tests

Postgres tests use the local database through DBAL's `pdo_pgsql` driver by default; PHP must have `pdo_pgsql` enabled.
Set `ULTRA_TEST_POSTGRES_DSN` to use another database or driver. An explicit `pgsql://` DSN keeps the native `pgsql` driver.
Use `ultra-pgsql://` to run the shared DBAL fixtures with the [pure PHP driver](postgres/README.md).
For DBAL connections recreated between tests, see [persistent connections](postgres/README.md#persistent-connections-for-test-suites).
The driver guarantees exercise the PHP protocol implementation directly even with the default test URL.

[`PostgresConnectionSupport`](../src/Testing/Postgres/PostgresConnectionSupport.php), provided by
[`ultra/testing-postgres`](../src/Testing/Postgres/composer.json), owns PostgreSQL connection creation,
sharing and reset independently of storage fixtures. Examples install it as a Composer development dependency.
`sharedConnection($dsn)` reuses the primary session.
Pass a name as the second argument
to reuse a separate session for a concurrent actor; names identify independent connections within each DSN.
Call `resetSharedConnection()` in `finally` to roll back nested transactions and release session advisory locks.
Fixtures restore session settings they change, such as `search_path` or `lock_timeout`.
Shared connections close at process shutdown. `CooperativeLockingTest` reuses a named competing session and
bounds expected lock waits with a transaction-local `lock_timeout` of 10 ms, after the holder has acquired its locks.
For isolated-schema setup with two shared sessions, see [IAM example verification](../examples/iam/README.md#exécution).

For opt-in SQL observations, `PostgresConnectionSupport::connection($dsn, $configuration)` accepts DBAL
configuration before the driver is created. `SqlTrace` and `SqlTraceMiddleware` collect driver SQL,
parameters, types, durations, transaction calls and failures. See the
[standalone SQL inspection example](../examples/mapped-table-sql/README.md#reuse-the-collector) for setup and
measurement limits. Shared connections retain their existing assembly and are not retroactively instrumented.

### Timing audit

Run the audit from the repository root. From elsewhere, use the absolute path to the wrapper.

```bash
bin/phpunit-audit
bin/phpunit-audit --runs=5 --top=30
bin/phpunit-audit --runs=1 --top=10 -- src/StoredState/Tests
bin/phpunit-audit -v
bin/phpunit-audit --no-ansi > var/phpunit-audit.txt
```

Arguments after `--` go to PHPUnit. The wrapper runs from the repository root with its
usual environment and [test selection](../phpunit.xml). Use `-v` for raw PHPUnit output
on stderr and `--no-ansi` for a plain report on stdout. Failed runs surface their output.
[Audit tests](../src/Testing/Tests/PhpunitAuditTest.php) cover exit status and invalid reports.

- **Compare like runs.** The audit defaults to three passes without a process timeout.
  A changed case selection stops the audit. Nonzero PHPUnit exit statuses are retained.
- **Read the ranking.** Each pass sums datasets per method. The default report ranks
  the top 20 by median total and shows case counts, slowest-case medians, failures
  and skips. A spread above 20% of the median signals noise.
- **Separate overhead.** Command time includes startup, discovery and temporary JUnit logging.
  Case time includes setup and teardown but excludes providers and class hooks. The median
  difference helps explain time outside cases.
- **Interpret shares.** Context percentages use the sum of method medians. Check
  `Unmapped` when adding contexts. The root mediator and mapper applications count
  toward their contexts, while IAM has a separate integration category.

### Mutation testing

Target the package and its guarantee suite together.

```bash
bin/infection --filter=src/StoredState/MappedTable --test-framework-extra-args=src/StoredState/Tests/MappedTable
```

When covering `CooperativeLockingTest`, use `--threads=1`: its query guard names share database-wide advisory
locks, even across isolated schemas. Run `--noop` with the same selection and settings before comparing results;
all unchanged mutants must survive. Concurrent runs against that database can produce false detections.

Report skipped coverage when the change requires database verification. Example applications may have their own Composer setup and test configuration; follow their local instructions.

## Refactoring tests

1. **Find the guarantee.** Locate its existing scenario in the owning context. Extend the case or provider when setup and assertions fit. Add a case for each uncovered outcome. Distribute cross-cutting features among their owners, such as deletion affecting buffering, observations, collection ownership and query guards.
2. **Exercise the caller’s interface.** Name each case for the observable outcome. Reserve implementation-detail coverage for complex logic or hard-to-reproduce failures. Reuse fixtures for setup and cleanup, keeping assertions in the suites. Remove duplicate setup paths.
3. **Prove the change.** For a regression, show the case failing on the previous implementation or a deliberately broken variant, then passing on the fix. For simple fixture changes or performance-only refactors, use existing functional suites or a disposable probe. Keep platform guarantees such as PostgreSQL DDL atomicity outside context suites.
4. **Account for removed cases.** Before deletion, identify the remaining scenario protecting each guarantee. Compare covered source lines and detection of the same mutants on unchanged production code. Investigate survivors before adding cases.

### Concurrency and isolation

- For exclusion, acquire the holder’s lock first, observe a bounded competing `lock_timeout`, then retry after commit.
- For resumption, observe the competing request waiting on that lock and verify the same request after release. A readiness barrier alone still permits sequential execution.
- Use concurrent workers for requests that must overlap. Keep those cases in the `slow` group.
- Give independent compilations distinct generated class identities. Reserve method-level process isolation for cases requiring a fresh interpreter.

## Mago

The repository's [Mago wrapper](../bin/mago) uses [mago.toml](../mago.toml). Run it from the repository root:

```bash
bin/mago format --check
bin/mago lint
bin/mago analyze
bin/mago lint src/StoredState/StateStore/StateStore.php
bin/mago config --show linter
bin/mago list-files --command analyzer
```

The first run requires network access to download the platform binary. For download failures, see
the [Composer installation guide](https://mago.carthage.software/latest/en/guide/installation/#composer).

Check [mago.toml](../mago.toml) for file selection, exclusions and disabled diagnostics.
Formatting reaches test fixtures that lint and analysis skip. Example applications share the
`App` namespace but have separate dependencies, so analyze each with its own configuration.
For shared infrastructure, check inclusion with `bin/mago list-files --command analyzer`.

PHPDoc must describe stored values as well as accepted inputs. PHP converts numeric string array keys to integers;
use `array-key` for maps that can contain such keys so analysis preserves necessary string conversions.
Validation boundaries take unvalidated inputs and describe the narrower type only after validation. Review automatic
analysis fixes against the guarantee suites before retaining them.

Use `bin/mago format` to apply formatting with the same configuration.

## Continuous integration

[GitHub Actions](../.github/workflows/checks.yml) defines the PHP and PostgreSQL versions,
extensions, readiness probe and exact check commands. To reproduce a test failure, use its
explicit DSN and run the matching PHPUnit command. CI treats skipped cases as failures
and runs Compliance separately from the root suite.

## Benchmarks

For PostgreSQL comparisons on Docker Desktop, use the [direct Docker network](#direct-postgresql-benchmarks).
The published port can change which implementation appears faster.

After setup, run [bin/phpbench](../bin/phpbench). [phpbench.json](../phpbench.json) owns runner settings;
`bin/phpbench run --help` lists selection and reporting options. For EventStore scenarios, dataset overrides
and GIN maintenance comparisons, read [Postgres workloads](event-sourcing/postgres.md#benchmarks).
For SQL templates, filters and dynamic joins, run the [composition benchmark](sql/README.md#composition-benchmark).
For conditional write statement counts and throughput, use the
[Mapped Table PostgreSQL benchmark](stored-state/mapped-table-postgres-benchmark.md).
For cross-revision measurements of append and worker execution with asynchronous projections,
see [asynchronous projection benchmarks](projections/README.md#asynchronous-projection-benchmarks).

```bash
docker compose up -d
bin/phpbench run --report=aggregate
bin/phpbench run --filter=benchReplay --variant='^hstore/shared-exclusive/' --report=aggregate
bin/phpbench run --report=aggregate --tag=baseline
bin/phpbench run --report=aggregate --ref=baseline
```

For a baseline comparison, keep workload, warmup, revolutions and environment identical. Tags use letters,
digits, dots or underscores. Parameter-set names include a configuration fingerprint: changed datasets or
drivers produce separate variants. Check PHP, DBAL and PostgreSQL environment metadata in the saved results;
server settings and repetition counts are outside that fingerprint. Validate every selected subject before
interpreting its timing, and inspect individual iterations when dispersion is large relative to the difference.

The aggregate report's `mode` estimates the mode of iteration averages; `rstdev` describes their dispersion.
For operation latency percentiles, collect many iterations with `--revs=1`. Memory peaks include setup and
reference data; timed calls exclude setup, validation and cleanup. Use a stable measurement host for performance
budgets and the context's guarantee suites for correctness.

### Direct PostgreSQL benchmarks

For reference timings, run the benchmark client on the same Docker network as
PostgreSQL and connect to `postgres:5432`. Keep the same PHP image and driver
across revisions. Record the route alongside the results. Report timings through
`127.0.0.1:55432` or `host.docker.internal:55432` separately. Both use the published port.

On macOS with Docker Desktop 4.103.0, a TCP request through a published port took
about 0.2 ms for an 8,192-byte response and 15 ms for 8,193 bytes. Both responses
took about 0.012 ms on the direct bridge. We reproduced the jump with libpq
on PostgreSQL 18 during Mapped Table benchmarks. The result size includes
protocol overhead. The threshold and latency are specific to this environment.

If a larger batch suddenly slows down while PostgreSQL execution time stays
low, time the full fetch and the [next command](research/cache-refresh-projections.md#why-grouped-reads-were-slower-through-the-published-port)
on one connection. For a quick check, alternate `SELECT repeat('x', 8000)`
and `SELECT repeat('x', 9000)`, each followed by `SELECT 1`. Repeat on the
direct bridge with the same client and server before tuning SQL or batch sizes.

After Composer setup, set `ULTRA_PHP_IMAGE` to a Linux CLI image with PHP 8.5,
PDO PostgreSQL and process spawning enabled. This example runs the projection
workloads from the repository root. Substitute the benchmark commands for the
context under test and check that they use the direct DSN.

```sh
docker compose up -d --wait postgres
mkdir -p var
network=$(docker inspect -f '{{range $name, $network := .NetworkSettings.Networks}}{{$name}}{{end}}' "$(docker compose ps -q postgres)")
docker run --rm --network "$network" --entrypoint sh \
  -v "$PWD:/app:ro" --tmpfs /app/var -w /app \
  -e ULTRA_TEST_POSTGRES_DSN=pdo-pgsql://ultra:ultra@postgres:5432/ultra_test \
  "$ULTRA_PHP_IMAGE" -ec '
    php src/Projection/Tests/Benchmark/queue-comparison.php . backlog --trace
    php src/Projection/Tests/Benchmark/queue-comparison.php . sparse --trace
    php src/Projection/Tests/Benchmark/concurrent-replay.php . --trace
  '
```

For another installed checkout, create its `var` directory and add
`-v "$CHECKOUT:/baseline:ro" --tmpfs /baseline/var` to the same container.
Use `/baseline` as the first script argument in place of `.`. Run the scripts
from the current checkout for all revisions. Warm up each scenario before
recording alternating samples.

## Reviewing changes

Review against the [contributor rules](../AGENTS.md) and the affected [context contracts](README.md#task-routing). Assess supporting edits using the [test workflow](#refactoring-tests) and [documentation rules](#documentation-changes); retain changes that make the requested behavior easier to understand or verify.

## Documentation changes

1. Locate the [reference owner](README.md#reference-ownership). Keep fixture and harness details in code unless they affect the contract.
2. Check changed guarantees against implementation and tests. Label proposals and historical results with their scope.
3. Resolve each relative link from its source page. For moved pages or headings, check incoming links and their section anchors too.
4. Run `git diff --check`. For documentation-only changes, run the relevant application tests when executable examples change or a claim needs runtime verification.

## Commit messages

Write commit messages in English so history uses the same vocabulary as code and contracts. Use this subject format:

```text
type(Context): imperative description of the change
```

1. Choose the type by purpose. A correction with regression coverage still uses `fix`.
2. Copy the exact directory name from `src/` for the owning context, including compiler and integration changes. Use `Testing` for shared test infrastructure and `Repository` for repository-wide work or changes without a single owner.
3. Describe the behavior, guarantee or constraint in an imperative subject readable in `git log --oneline`. Preserve exact code identifiers and domain terms.
4. For cross-context work, name the other contexts in the body. When the subject leaves the reason or consequences unclear, explain the trigger, tradeoffs, relevant symbols or contract paths and verification performed or skipped.
5. Compare the message with the staged diff. Split unrelated changes and account for every remaining change.

| Purpose | Type |
| --- | --- |
| New behavior, correction or performance improvement | `feat`, `fix` or `perf` |
| Restructuring with unchanged behavior | `refactor` |
| Tests only or documentation only | `test` or `docs` |
| Dependencies or build tooling | `build` |
| CI configuration | `ci` |

```text
fix(Mapper): isolate generated normalizer identities by compilation namespace
test(MessageHandling): run binding compilation failures in process
perf(StoredState): bound cooperative lock waits in PostgreSQL tests
docs(Repository): define searchable commit messages
```

## Installing in an application

Install Git and check the [root runtime requirements](../composer.json), including PHP 8.5+
and the Symfony version constraints. Merge the following entries into the consuming
application’s root `composer.json`. Composer reads repositories only from the root application.

```json
{
    "repositories": [
        {
            "type": "git",
            "url": "https://github.com/jlabedo/ultra.git"
        }
    ],
    "require": {
        "ultra/ultra": "dev-main"
    }
}
```

1. Run `composer update ultra/ultra --with-all-dependencies`.
2. Verify that `composer.lock` points to `jlabedo/ultra` and commit the lock file to pin
   the revision. The same package name on Packagist belongs to an unrelated project.
3. Before upgrading, check affected [context contracts](README.md#task-routing).
   The development branch can introduce breaking changes.

### What Composer installs

The [Git driver](https://getcomposer.org/doc/05-repositories.md#vcs) fetches Ultra over
HTTPS without GitHub API metadata requests. Other dependencies use their own download mechanisms.

Composer installs the monorepo as one package with its runtime dependencies. Nested manifests under
`src/` do not become separate VCS packages. Ultra’s development dependencies,
development autoload mappings and repository scripts stay outside the consuming application.

`ultra/ultra` includes the native PostgreSQL driver and both [Ultra DBAL adapters](dbal/README.md#choose-a-connection).
Native applications need no additional database package. If you previously relied on Ultra to
install Doctrine, add `"doctrine/dbal": "^4.0"` to your application's `require` before updating.
Use `require-dev` if only your PostgreSQL test helpers need Doctrine.

The root `replace` entries satisfy individual component requirements except for the three
packages that require Doctrine DBAL. When upgrading an application that directly requires
`ultra/dbal-doctrine`, `ultra/postgres-dbal` or `ultra/testing-postgres` alongside `ultra/ultra`,
replace those requirements with the explicit Doctrine dependency. The complete package already
ships their classes.

On an upgrade, Composer 2.11.4 can leave the old replacement entries in
`Composer\InstalledVersions` after updating the lock file. If your application checks these
package names, run `composer install` from the updated lock file to refresh the metadata.
