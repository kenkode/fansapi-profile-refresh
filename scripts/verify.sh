#!/usr/bin/env bash
# Runs every check from the brief and saves the output in ./evidence/
#
#   ./scripts/verify.sh                  # everything (needs Redis running)
#   ./scripts/verify.sh --skip-workload  # tests and incident cases only
#
# Run from the project root. The script starts and stops its own two workers.
# On Linux you can use Horizon instead: run `php artisan horizon` yourself and pass --use-horizon.

set -u
cd "$(dirname "$0")/.."
mkdir -p evidence

SKIP_WORKLOAD=0
USE_HORIZON=0
for arg in "$@"; do
  case "$arg" in
    --skip-workload) SKIP_WORKLOAD=1 ;;
    --use-horizon) USE_HORIZON=1 ;;
  esac
done

step() { printf '\n%s\n %s\n%s\n' "$(printf '=%.0s' {1..70})" "$1" "$(printf '=%.0s' {1..70})"; }

step "0. Environment"
{ php artisan --version --no-ansi; php -r 'echo "PHP ".PHP_VERSION.PHP_EOL;'; } | tee evidence/0-environment.txt
php artisan config:clear --no-ansi >/dev/null

step "1. Full test suite (fixed handler): should all pass"
php artisan test --colors=never 2>&1 | tee evidence/1-tests-fixed.txt
FIXED_EXIT=${PIPESTATUS[0]}

step "2. Incident tests against the BROKEN handler: 7 should fail"
REFRESH_HANDLER=legacy php artisan test --group=incident --colors=never 2>&1 | tee evidence/2-tests-legacy.txt
LEGACY_EXIT=${PIPESTATUS[0]}

step "3. Incident cases, broken vs fixed"
php artisan incident:reproduce --no-ansi 2>&1 | tee evidence/3-incident-reproduce.txt
INCIDENT_EXIT=${PIPESTATUS[0]}

if [ "$SKIP_WORKLOAD" -eq 0 ]; then
  step "4. Workload: legacy, then fixed"

  PIDS=()
  if [ "$USE_HORIZON" -eq 0 ]; then
    for n in 1 2; do
      php artisan queue:work redis --queue=profiles --no-ansi > "evidence/worker-$n.log" 2>&1 &
      PIDS+=($!)
    done
    trap 'kill "${PIDS[@]}" 2>/dev/null' EXIT
    sleep 3
  fi

  php artisan profiles:workload --handler=legacy --no-ansi | tee evidence/4a-workload-legacy.txt
  php artisan profiles:wait --no-ansi
  php artisan profiles:report --no-ansi | tee -a evidence/4a-workload-legacy.txt

  php artisan profiles:workload --handler=fixed --no-ansi | tee evidence/4b-workload-fixed.txt
  php artisan profiles:wait --no-ansi
  php artisan profiles:report --no-ansi | tee -a evidence/4b-workload-fixed.txt

  if [ "$USE_HORIZON" -eq 0 ]; then
    FAILS=$(cat evidence/worker-*.log 2>/dev/null | grep -cw FAIL || true)
    echo "Worker jobs that ended in FAIL (exception): $FAILS" | tee evidence/4c-worker-failures.txt
  fi
fi

step "Summary"
{
  [ "$FIXED_EXIT" -eq 0 ] && echo "Full suite (fixed):               PASS" || echo "Full suite (fixed):               FAIL"
  [ "$LEGACY_EXIT" -ne 0 ] && echo "Incident tests on broken handler: FAILS as expected" || echo "Incident tests on broken handler: unexpectedly passed"
  [ "$INCIDENT_EXIT" -eq 0 ] && echo "incident:reproduce (fixed 9/9):   PASS" || echo "incident:reproduce (fixed 9/9):   FAIL"
} | tee evidence/summary.txt

echo
echo "Evidence saved in ./evidence/ - paste it into README section 5."
