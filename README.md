# FansAPI test task: profile refresh service and incident fix

Laravel 13 · Redis · Horizon · Scout · SQLite (MySQL also works)

A small service that fetches OnlyFans profiles (onlyfans.com/madison420ivy) in background queue jobs (Horizon). It also reproduces the production incident from the brief, fixes it, and measures the fix.

**Quick look:** run `scripts/verify` (section 2.1), or open `/profiles` in the browser (section 2.3). The evidence from my own run is in section 5.

---

## 1. Setup

Needs PHP 8.3+, Composer and Redis. SQLite is the default database, so there's no database server to set up.

```bash
composer create-project laravel/laravel fansapi-profile-refresh "^13.0"
cd fansapi-profile-refresh
composer require laravel/horizon laravel/scout predis/predis
php artisan horizon:install
php artisan vendor:publish --provider="Laravel\Scout\ScoutServiceProvider"
# copy this repo's files over the skeleton (same paths), then:
php artisan migrate
```

**On Windows**, Horizon needs `pcntl`, which Windows doesn't have. Install with
`--ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix` (or run once:
`composer config platform.ext-pcntl 8.4` and `composer config platform.ext-posix 8.4`),
and run workers with `php artisan queue:work redis --queue=profiles` instead of `php artisan horizon`.
For Redis on Windows, a portable build (tporadowski/redis) or Memurai works.

`.env`:

```dotenv
QUEUE_CONNECTION=redis
CACHE_STORE=redis          # unique-job locks and retry counters live here
REDIS_CLIENT=predis        # or phpredis if the extension is installed
SCOUT_DRIVER=database

FANSAPI_DRIVER=simulated   # simulated | fansapi | fixture
FANSAPI_KEY=               # only for FANSAPI_DRIVER=fansapi
FANSAPI_ACCOUNT=           # your connected acct_... id in FansAPI
PROFILE_PER_ACCOUNT_CONCURRENCY=2
```

`FANSAPI_DRIVER=simulated` runs everything against a fake upstream that behaves like the incident. It needs no network and spends no API credits.

## 2. How to run and check everything

### 2.1 One script for all checks

Start Redis, then from the project root:

```powershell
.\scripts\verify.ps1                 # Windows: everything
.\scripts\verify.ps1 -SkipWorkload   # tests and incident cases only (no Redis needed)
```
```bash
./scripts/verify.sh                  # Linux / WSL / macOS
./scripts/verify.sh --use-horizon    # if you already run `php artisan horizon`
```

The script starts its own two workers and runs, in order:

1. the full test suite (all pass);
2. the incident tests against the broken handler (7 fail, which is the "failing test before the fix");
3. `incident:reproduce` (broken vs fixed for each case);
4. the legacy workload, waits for the queue to drain, then reports;
5. the fixed workload, waits, then reports;
6. a count of worker jobs that ended in an exception.

Everything is saved in `evidence/` (`1-tests-fixed.txt`, `2-tests-legacy.txt`, `3-incident-reproduce.txt`, `4a-workload-legacy.txt`, `4b-workload-fixed.txt`, worker logs, `summary.txt`).

### 2.2 Commands one by one

| Command | What it does |
|---|---|
| `php artisan test` | All tests, against the fixed handler |
| `REFRESH_HANDLER=legacy php artisan test --group=incident` | Incident tests against the broken handler: 7 of 9 fail. PowerShell: `$env:REFRESH_HANDLER="legacy"; php artisan test --group=incident; Remove-Item Env:REFRESH_HANDLER` |
| `php artisan incident:reproduce` | The brief's cases through both handlers, side by side |
| `php artisan profiles:workload --handler=legacy` | Queues the repeatable workload (busy account + quiet accounts) with the broken job |
| `php artisan profiles:workload --handler=fixed` | The same workload with the fixed job |
| `php artisan profiles:wait` | Waits until the queue (waiting, delayed and running jobs) has fully drained |
| `php artisan profiles:report [run]` | Outcomes, queue wait per account, stored data compared with upstream |
| `php artisan profiles:fetch madison420ivy` | Fetches the real profile (`FANSAPI_DRIVER=fansapi`) and prints it with peak memory |
| `php artisan profiles:fetch madison420ivy --queue` | The same fetch, through the queue workers |
| `php artisan profiles:refresh-due` | Queues profiles whose `next_refresh_at` has passed (scheduled every minute) |

Workers: `php artisan horizon` on Linux/macOS, or `php artisan queue:work redis --queue=profiles` (run two) on Windows.

### 2.3 In the browser

`php artisan serve`, then http://127.0.0.1:8000.

| Page | What it shows |
|---|---|
| `/profiles` | All profiles: likes (0 shown in red), revision, last synced vs last attempted, last outcome. Scout search box. **Refresh** button for each profile. **Legacy (broken)** and **Fixed** buttons that start a workload. The latest attempts across all profiles. |
| `/profiles/{id}` | One profile: its state, its full attempt log (HTTP status, outcome, response vs stored likes and revision, wait and run time, message) and its last valid payload. |
| `/horizon` | Horizon dashboard (Linux/macOS only). |

Quick manual check:

1. Click **Legacy (broken)** and wait about a minute, then reload: red zeros and `legacy_success` everywhere.
2. Click **Fixed** and wait 2–3 minutes, then reload: no zeros, and real outcomes.
3. Open any busy-agency profile: `rate_limited` / `upstream_error` rows, then a later `updated` or `verified_unchanged`, with the stored likes never changing on a failure.
4. Search `account2`: only that account's profiles (Scout).

### 2.4 Where the code is

| File | Role |
|---|---|
| `app/Actions/RefreshProfileAction.php` | **The fix**: validation, revision guard, compare-and-set write, real outcome for each attempt |
| `app/Actions/LegacyRefreshProfileAction.php` | The broken handler from the brief, kept to reproduce the incident |
| `app/Services/Profiles/ProfilePayloadParser.php` | Reads likes from old/new/live formats; missing is never 0 |
| `app/Jobs/RefreshProfileJob.php` | **The queue fix**: random-delay retries, per-account limit, dedupe, retry cap |
| `app/Jobs/LegacyRefreshProfileJob.php` | The broken job (no limit, no retry, always "completes") |
| `app/Services/Profiles/SimulatedProfileSource.php` | Fake upstream: format switch, 429 without Retry-After, empty 500s, lagging replica, slow busy account |
| `app/Services/Profiles/FansApiProfileSource.php` | Live fetch through the FansAPI REST API |
| `app/Support/IncidentScenarios.php` | The brief's cases, shared by the tests and `incident:reproduce` |
| `app/Console/Commands/*` | `incident:reproduce`, `profiles:workload`, `profiles:wait`, `profiles:report`, `profiles:fetch`, `profiles:refresh-due` |
| `app/Http/Controllers/ProfileController.php`, `resources/views/profiles/*` | The basic UI |
| `database/migrations/*_create_profiles_table.php` | `profiles` and `profile_refresh_logs` (one row per upstream attempt) |
| `config/fansapi.php`, `config/horizon.php`, `config/database.php` | Settings, Horizon supervisor, SQLite settings for several workers |
| `tests/` | Parser unit tests, incident regression tests, job tests |
| `scripts/verify.ps1`, `scripts/verify.sh` | Run every check and save the evidence |

## 3. The incident

**Symptoms (from the brief):** the oldest waiting jobs keep getting older. Workers report completed jobs, but some profiles show stale or empty data. One busy account delays the others. Nothing was deployed, so the cause is upstream behaviour meeting assumptions in our code.

### How I investigated

1. **"Completed" is not "refreshed".** Horizon showed jobs completing, so I stopped trusting job status and logged every upstream attempt with its HTTP status, the response's revision and likes, and what ended up stored (`profile_refresh_logs`).
2. **Reproduced the data bug** with the handler from the brief (`LegacyRefreshProfileAction`). It reads `likes` from the top level, defaults a missing value to 0, and marks every response as a successful refresh.
3. **Reproduced the queue problem** with `profiles:workload`. A slow, rate-limited busy account is queued ahead of quiet accounts, and the report shows queue wait for each group.

### What the broken handler does

Each case starts from the last valid state, likes 120,000 at revision 10.

| Case | Broken handler stores | Correct |
|---|---|---|
| Old format `{likes:120000, revision:10}` | 120,000 / 10 | 120,000 / 10 |
| New format `{profile:{likes:121000}, revision:11}` | **0** / 11, marked synced | 121,000 / 11 |
| HTTP 429, no Retry-After | **0** / 10, marked synced | unchanged, retried later |
| HTTP 500, empty body | **0** / 10, marked synced | unchanged, retried later |
| 200 without likes | **0** / 11, marked synced | unchanged, logged as invalid |
| Revision 11 then a late revision 10 | **120,000 / 10** (went backwards) | 121,000 / 11 |
| Same revision 11 twice (redelivery) | **0** / 11 | 121,000 / 11, second run changes nothing |
| Real zero `{likes:0, revision:11}` | 0 / 11 (correct by luck) | 0 / 11 |
| Revision 11, then a 500 | **0** / 11 (good data wiped) | 121,000 / 11 |

The test `test_legacy_handler_behaviour_is_recorded` keeps this table as an assertion. The bug stays documented after the fix.

### Root causes

1. **Format change.** Upstream moved `likes` into `profile.likes`. The handler only read the top level, and `?? 0` turned "missing" into "zero".
2. **Every response counted as success.** 429s and 500s with empty bodies went through the same path, wrote 0 and moved `last_synced_at`. Monitoring saw fresh, successful refreshes.
3. **No ordering guard.** A late, older response overwrote newer data.
4. **Queue starvation.** One FIFO queue, with no limit for each account and no dedupe. The busy account's slow, rate-limited jobs filled the queue and held the workers, so the quiet accounts' jobs kept getting older.

## 4. The fix and why

### Protecting valid data (`RefreshProfileAction`, `ProfilePayloadParser`)

- **Only a 2xx response with a valid body can change data.** 429, 500, network errors and bad bodies change only the bookkeeping columns (`last_attempted_at`, `last_outcome`, `last_error`, `consecutive_failures`). `likes`, `revision` and `last_synced_at` stay as they were.
- **Missing is not zero.** The parser reads `likes`, `profile.likes` and the live API's `data.favoritedCount`. If none is present, the response is invalid. An explicit 0 is accepted. Values must be non-negative integers, or numeric strings in canonical form. If two locations disagree, the response is rejected rather than picking one.
- **Revision guard.** A response is written only if its revision is newer than the stored one. An older revision is logged as `stale_ignored`. The same revision with the same likes is `verified_unchanged`. The same revision with different likes is `revision_conflict`, and nothing is written. The write is a single conditional `UPDATE … WHERE likes = <what we read> AND revision = <what we read>` (compare-and-set). If another worker wrote in between, it matches 0 rows and the handler decides again on fresh data. One statement is atomic on every database and holds no lock while PHP runs.
- **Safe on redelivery.** If a worker dies after writing and Redis delivers the job again, the second run finds the same revision and changes nothing.
- **Two timestamps.** `last_synced_at` means "data confirmed by upstream". `last_attempted_at` means "we tried". The incident merged the two.
- **The real outcome of every attempt** goes to `profile_refresh_logs` and the application log (`profile.refresh`). That record, not the job's status, is the proof.

### Fixing the queue (`RefreshProfileJob`)

- **Workers never sleep on errors.** A 429 or 500 calls `release()` with a randomized delay: a random value between 1 and min(120 s, 2 s × 2^attempt), known as full jitter. Retries from many jobs don't all hit upstream at the same moment, and the worker is free at once for other accounts. If upstream does send Retry-After, it is respected (plus a few seconds of jitter).
- **A limit for each account.** A Redis funnel lets one account hold at most `PROFILE_PER_ACCOUNT_CONCURRENCY` workers. Its extra jobs are released for 1 to 3 seconds instead of blocking, so other accounts' jobs get through.
- **One queued refresh per profile** (`ShouldBeUnique`). A busy account can't stack duplicates in the queue.
- **Retries are capped.** Upstream attempts are counted separately from fairness releases (a counter keyed by job UUID). After `PROFILE_MAX_ATTEMPTS`, the job records `gave_up`, keeps the data, and the profile shows as failing.
- **Horizon:** a dedicated `profiles` supervisor, a long-wait alert at 60 s, and auto-balancing.

### RAM and scale

- Jobs carry only IDs (profile id, account), never models or payloads, so Redis payloads stay small.
- A profile response is a few KB. It is decoded once and stored as JSON in `raw_payload`.
- `profiles:refresh-due` uses `lazyById(500)`, so memory stays flat however many profiles there are.
- Horizon workers are capped at 64 MB and recycled after 1000 jobs or an hour.
- To scale, add Horizon processes. The account limit and the compare-and-set write keep that safe.

## 5. Evidence

All output below is from real runs on Windows 11, PHP 8.4, SQLite, Redis 5 and two `queue:work` workers.

### 5.1 Failing test before the fix

```
$env:REFRESH_HANDLER="legacy"; php artisan test --group=incident

   FAIL  Tests\Feature\IncidentRegressionTest
  ✓ incident case with data set "old format"
  ⨯ incident case with data set "new format"
  ⨯ incident case with data set "http 429"
  ⨯ incident case with data set "http 500"
  ⨯ incident case with data set "missing likes"
  ⨯ incident case with data set "out of order"
  ⨯ incident case with data set "duplicate delivery"
  ✓ incident case with data set "explicit zero"
  ⨯ incident case with data set "error after update"
  ✓ legacy handler behaviour is recorded
  ✓ fixed handler logs the real outcome of each attempt

  FAILED  [legacy] new_format: likes
  Failed asserting that 0 is identical to 121000.

  Tests:    7 failed, 4 passed (19 assertions)
```

### 5.2 Incident reproduction, broken vs fixed

```
php artisan incident:reproduce

| case               | expected (likes / rev / synced) | legacy: stored         | legacy: outcome                 | fixed: stored          | fixed: outcome               |
|--------------------|---------------------------------|------------------------|---------------------------------|------------------------|------------------------------|
| old_format         | 120,000 / 10 / yes              | OK  120,000 / 10 / yes | legacy_success                  | OK  120,000 / 10 / yes | verified_unchanged           |
| new_format         | 121,000 / 11 / yes              | BAD 0 / 11 / yes       | legacy_success                  | OK  121,000 / 11 / yes | updated                      |
| http_429           | 120,000 / 10 / no               | BAD 0 / 10 / yes       | legacy_success                  | OK  120,000 / 10 / no  | rate_limited                 |
| http_500           | 120,000 / 10 / no               | BAD 0 / 10 / yes       | legacy_success                  | OK  120,000 / 10 / no  | upstream_error               |
| missing_likes      | 120,000 / 10 / no               | BAD 0 / 11 / yes       | legacy_success                  | OK  120,000 / 10 / no  | invalid_response             |
| out_of_order       | 121,000 / 11 / yes              | BAD 120,000 / 10 / yes | legacy_success > legacy_success | OK  121,000 / 11 / yes | updated > stale_ignored      |
| duplicate_delivery | 121,000 / 11 / yes              | BAD 0 / 11 / yes       | legacy_success > legacy_success | OK  121,000 / 11 / yes | updated > verified_unchanged |
| explicit_zero      | 0 / 11 / yes                    | OK  0 / 11 / yes       | legacy_success                  | OK  0 / 11 / yes       | updated                      |
| error_after_update | 121,000 / 11 / yes              | BAD 0 / 11 / yes       | legacy_success > legacy_success | OK  121,000 / 11 / yes | updated > upstream_error     |

legacy  2/9 cases correct
fixed   9/9 cases correct
```

### 5.3 Full test suite (fixed handler)

```
php artisan test

  PASS  Tests\Unit\ProfilePayloadParserTest      (22 tests)
  PASS  Tests\Feature\IncidentRegressionTest     (11 tests)
  PASS  Tests\Feature\RefreshProfileJobTest      (8 tests)

  Tests:    43 passed (93 assertions)
```
The 43 include Laravel's two default example tests, which I removed afterwards, so a fresh run shows 41.

### 5.4 Workload, before and after

The same workload both times: 1 busy account (20 profiles × 5 refresh requests, slow upstream, 40% 429s) is queued ahead of 5 quiet accounts (3 profiles each). Upstream switches to `profile.likes` after 30 calls, returns 429 with no Retry-After or 500 with an empty body at random, and sometimes serves the previous revision.

**Summary**

| | Legacy (broken) | Fixed |
|---|---|---|
| Profiles with likes = 0 | **30 of 35** | **0** |
| Profiles matching upstream exactly | 5 | **35 of 35** |
| Profiles with a confirmed refresh | 0 | **35** |
| Bad writes (429/500/wrong format saved as success) | **96 of 115** | 0 |
| Upstream calls | 115 | 52 (duplicates dropped) |
| Quiet accounts' queue wait, p50 | **50.0 s** | **10.1 s** |
| Quiet accounts' queue wait, p95 | 50.7 s | 10.5 s |
| Busy account's queue wait, p95 | 46.4 s | 8.8 s |

With the broken job, every job showed DONE in the worker output, including the 96 that wrote bad data. That matches the brief: workers report completed jobs, but profiles show stale or empty data.

**Legacy run** (`profiles:report legacy-044155-p1lk`)

```
Run legacy-044155-p1lk: 115 upstream attempts logged
| outcome        | attempts |
| legacy_success | 115      |

Queue wait before the first upstream call (ms):
| group          | jobs | p50   | p95   | max   |
| busy account   | 100  | 25103 | 46440 | 48820 |
| other accounts | 15   | 49987 | 50713 | 50713 |

| data check                                        | value |
| profiles in run                                   | 35    |
| profiles with likes = 0                           | 30    |
| profiles matching upstream latest exactly         | 5     |
| profiles behind or different from upstream        | 26    |
| profiles with at least one confirmed refresh      | 0     |
| "successful" refreshes the legacy handler claimed | 115   |
|   of which were 429/500/wrong format (bad writes) | 96    |
| profiles currently failing (last outcome)         | 0     |
```

**Fixed run** (`profiles:report fixed-060308-l7dt`, final run after the compare-and-set fix)

```
Run fixed-060308-l7dt: 52 upstream attempts logged
| outcome            | attempts |
| verified_unchanged | 23       |
| rate_limited       | 12       |
| updated            | 12       |
| upstream_error     | 5        |

Queue wait before the first upstream call (ms):
| group          | jobs | p50   | p95   | max   |
| busy account   | 20   | 4974  | 8816  | 9245  |
| other accounts | 15   | 10090 | 10498 | 10498 |

| data check                                        | value |
| profiles in run                                   | 35    |
| profiles with likes = 0                           | 0     |
| profiles matching upstream latest exactly         | 34    |
| profiles behind or different from upstream        | 1     |
| profiles with at least one confirmed refresh      | 35    |
| "successful" refreshes the legacy handler claimed | 0     |
|   of which were 429/500/wrong format (bad writes) | 0     |
| profiles currently failing (last outcome)         | 0     |
```

All 12 rate-limited and 5 upstream-error responses were retried after a random delay, and every profile then got a confirmed refresh. None of them overwrote data. The jobs column adds up to 35, so every profile's first attempt was logged and no job crashed. The one "behind" profile last got an answer from the simulated lagging replica, which returned the revision already stored. That is correctly recorded as `verified_unchanged`, not as an update.


**Screenshots**

One profile hit by both handlers. The broken one stored 0 from a 429; the fixed one stored 120,222 at revision 11.

![profile detail](docs/profile-detail.png)

| Broken handler (after the legacy workload) | Fixed handler (after the fixed workload) |
|---|---|
| ![legacy](docs/legacy.png) | ![fixed](docs/fixed.png) |

Scout search:

![search](docs/search.png)

### 5.5 Live fetch of madison420ivy

Not run; see section 7. To run it, set `FANSAPI_DRIVER=fansapi`, `FANSAPI_KEY` and `FANSAPI_ACCOUNT`, then run `php artisan profiles:fetch madison420ivy`. It prints the outcome, likes, the number of fields stored and peak memory.

## 6. Decisions and trade-offs

- **A simulated upstream for the workload** instead of real calls. It is repeatable, costs no API credits, and can produce the exact failures from the brief on demand (format switch, 429 without Retry-After, 500 with an empty body, lagging replica). The live path is a separate driver.
- **Live data through FansAPI** rather than calling onlyfans.com directly. Talking to the OnlyFans web API directly means keeping up with its request signing and bot detection, and that is FansAPI's product. Check `FANSAPI_PROFILE_PATH` against the FansAPI docs.
- **The live API has no revision.** For that driver, the guard falls back to "valid value only". The revision rules apply whenever upstream provides one.
- **Rejecting conflicting formats** instead of preferring one. It is safer to skip one refresh than to store a guess.
- **Kept the broken handler and job in the code** (`Legacy*`) so the reproduction can be rerun at any time.

## 7. Unfinished / known limits

- The UI is deliberately basic (one list page with Scout search, one profile page). The brief says a dashboard isn't required.
- `profiles:report` loads a run's logs into memory. That's fine for a workload of a few hundred attempts. A large run would need SQL aggregation.
- The account limit is a fixed number. Weighted fairness (per-account queues, or priority for accounts that have waited longest) would be the next step.
- **Developed on Windows.** Horizon needs the `pcntl` extension, which Windows doesn't have, so the workload ran on two `php artisan queue:work redis --queue=profiles` workers. `config/horizon.php` (a `profiles` supervisor, a long-wait alert at 60 s, a 64 MB memory cap, worker recycling) is set up for Linux/production, but I didn't run it here.
- **The live fetch wasn't run** (no FansAPI key during the task). `FansApiProfileSource` calls the documented `GET /api/{account}/users/{username}` endpoint, and the parser already reads its `data.favoritedCount` shape, but this is untested against real responses.
- **The random workload is random.** The fixed runs happened to have no `stale_ignored` or `invalid_response` outcomes. Those cases are covered every time by the 9 incident cases (`incident:reproduce`, `IncidentRegressionTest`).
- **Jobs failed with "database is locked" on SQLite with two workers** (first fixed runs: worker output showed `FAIL`; `laravel.log` showed `SQLSTATE[HY000]: General error: 5 database is locked` on the profile `UPDATE`). The refresh originally read and wrote the row inside one transaction (`lockForUpdate`, which SQLite ignores). In SQLite, the upgrade from a read lock to a write lock fails immediately instead of waiting, so `busy_timeout` didn't help, and setting `transaction_mode => IMMEDIATE` in config didn't stop it either. Nothing bad was written: the transaction rolled back and the job ran again, so every profile still ended with a confirmed refresh. **Fix:** I removed the transaction and made the write a single compare-and-set `UPDATE` (section 4). A single statement waits for the other writer instead of failing. Spotted because the report's first-attempt count (32) didn't match the profile count (35). After the fix, the final run logged first attempts for all 35 profiles.
- **Fairness with only two workers is limited.** In the final run the quiet accounts waited about 10 s (p50): 5 times better than the broken run's 50 s, but still longer than the busy account. The per-account limit is 2 and there were only 2 workers, so the busy account could still use both while its jobs sat at the front of the queue. With more workers than the limit (production Horizon has up to 10), or `PROFILE_PER_ACCOUNT_CONCURRENCY=1` on a two-worker machine, the quiet accounts get a free worker straight away. Per-account queues, or picking the account that has waited longest, would be the next step.