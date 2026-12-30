#!/usr/bin/env bash
# Collect coverage in PHP processes on the disposable BookStack host.
#
# scripts/check-mutation.sh also puts this script first in the PATH of the
# mutation batches as php, so that the Pest process of each mutant runs here.
# pest-plugin-mutate 5.0.2 counts as killed each mutant process that exits with
# a code other than 0. Thus record for each such process, in the folder
# BSFM_MUTATION_RECORDS of the batch:
# - "<id>.record": its exit code, the mutated file (PEST_MUTATION_TESTING) and
#   its location (TEST_TOKEN), separated by tabs;
# - "<id>.xml": its JUnit log.
# Only the Pest process is recorded. The PHP commands that a test starts in the
# mutant process, for example php artisan, have the same environment but run
# another script, and the BookStack servers have no mutant. They run as before.
set -euo pipefail

command=(
    "$BSFM_COVERAGE_PHP"
    # The optimizer can remove the jump for a continue statement before PCOV sees it.
    -d opcache.revalidate_freq=0 -d opcache.optimization_level=0
    -d pcov.enabled=1 -d "pcov.directory=$HTTP_TEST_WORK"
    -d 'pcov.exclude=~^(?!.*(?:modules|build)/bookstack-full-mcp/src/).*~'
    -d "auto_prepend_file=$BSFM_COVERAGE_COLLECTOR"
)

if [[ -z ${PEST_MUTATION_TESTING+set} || -z ${BSFM_MUTATION_RECORDS:-} ]] || [[ ${1:-} != pest && ${1:-} != */pest ]]; then
    exec "${command[@]}" "$@"
fi

# The random file name identifies the process. It gives no time order.
record=$(mktemp --suffix=.record "$BSFM_MUTATION_RECORDS/XXXXXXXX")
# Run PHP in the background so that a signal for this script reaches PHP at once.
# The standard input stays that of this script.
"${command[@]}" "$@" --log-junit "${record%.record}.xml" <&0 &
child=$!
trap 'kill -TERM "$child" 2>/dev/null || true' TERM INT HUP
status=0
while kill -0 "$child" 2>/dev/null; do
    wait "$child" || status=$?
done
printf '%s\t%s\t%s\n' "$status" "$PEST_MUTATION_TESTING" "${TEST_TOKEN:-}" >"$record"
exit "$status"
