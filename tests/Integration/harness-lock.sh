#!/usr/bin/env bash
# Check that the heavy checks take the repository harness lock.
# Run from the root of the repository with a private TMPDIR. Needs Git, flock and Composer.
set -euo pipefail

# The name has a space, as the paths of some worktrees do.
scratch=$(mktemp -d "${TMPDIR:?Set TMPDIR to a private directory on disk}/harness lock.XXXXXX")
scratch=$(cd "$scratch" && pwd -P)
log="$scratch/log"
declare -a stray=()
cleanup() {
    local pid
    [[ ! -e $scratch/HEAD ]] || mv "$scratch/HEAD" "$repo/.git/HEAD"
    [[ ! -s $log.service ]] || stray+=("$(< "$log.service")")
    for pid in "${stray[@]}"; do
        kill "$pid" 2>/dev/null || true
    done
    find "$scratch" -depth -delete
}
trap cleanup EXIT
# A heavy check that runs this probe must not change its results.
unset BSFM_HARNESS_UNLOCKED
export BSFM_HARNESS_LOCK_WAIT=1 GIT_CEILING_DIRECTORIES="$scratch"
heavy=(scripts/check-http.sh scripts/check-coverage.sh scripts/check-mutation.sh)

repo="$scratch/repo"
git init -q "$repo"
mkdir "$repo/scripts"
cp composer.json "$repo/"
cp scripts/harness-lock.sh "${heavy[@]}" "$repo/scripts/"
export FAKE_LOG="$log"

# A heavy check stand-in. Usage: fake <exit code> [service] [command...]
# It logs whether the lock is busy, can start a service in the background, then runs the command.
cat > "$repo/scripts/fake.sh" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
status=$1
shift
if [[ -z ${FAKE_LOCK:-} ]]; then
    echo ran >> "$FAKE_LOG"
elif flock -n "$FAKE_LOCK" true; then
    echo free >> "$FAKE_LOG"
else
    echo busy >> "$FAKE_LOG"
fi
if [[ ${1:-} == service ]]; then
    shift
    sleep 60 > /dev/null 2>&1 < /dev/null &
    echo "$!" > "$FAKE_LOG.service"
fi
if (( $# > 0 )); then
    "$@"
fi
exit "$status"
SH
# A heavy check script that takes the lock as the real ones do.
cat > "$repo/scripts/fake-heavy.sh" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/harness-lock.sh" "$@"
exec "$(dirname "${BASH_SOURCE[0]}")/fake.sh" "$@"
SH
chmod +x "$repo/scripts/fake.sh" "$repo/scripts/fake-heavy.sh"
git -C "$repo" add -A
git -C "$repo" -c user.name=probe -c user.email=probe@example.invalid -c commit.gpgsign=false commit -qm probe
tree="$scratch/tree"
git -C "$repo" worktree add -q "$tree"
lock="$(git -C "$tree" rev-parse --path-format=absolute --git-common-dir)/harness.lock"
export FAKE_LOCK="$lock"

fail() {
    printf '%s\n' "$1" >&2
    cat "$scratch/output" >&2
    exit 1
}

# Usage: expect <description> <exit code> <expected log> <command...>
# Run the command from the main worktree, then check its exit code, its log and the free lock.
expect() {
    local description=$1 expected=$2 logged=$3 status=0
    shift 3
    : > "$log"
    (cd "$repo" && "$@") > "$scratch/output" 2>&1 || status=$?
    [[ $status -eq $expected ]] || fail "$description: exit $status, expected $expected."
    [[ $(paste -sd ' ' "$log") == "$logged" ]] || fail "$description: log '$(paste -sd ' ' "$log")', expected '$logged'."
    flock -n "$lock" true || fail "$description: the lock stays busy after the command."
    printf '%s: exit %s.\n' "$description" "$status"
}

expect 'Free lock, success' 0 busy scripts/harness-lock.sh scripts/fake.sh 0
expect 'Free lock, failure' 3 busy scripts/harness-lock.sh scripts/fake.sh 3
expect 'Free lock, heavy check script' 4 busy scripts/fake-heavy.sh 4
expect 'Free lock, from another worktree' 0 busy "$tree/scripts/harness-lock.sh" scripts/fake.sh 0
expect 'Free lock, Git trace' 0 busy env GIT_TRACE=1 scripts/harness-lock.sh scripts/fake.sh 0
expect 'Free lock, Git trace, heavy check script' 0 busy env GIT_TRACE=1 scripts/fake-heavy.sh 0

# Usage: stops <exit code> <expected text> <command...>
# Run the command from the main worktree, then check its exit code, its output and that it did not run.
stops() {
    local expected=$1 text=$2 status=0
    shift 2
    : > "$log"
    (cd "$repo" && "$@") > "$scratch/output" 2>&1 < /dev/null || status=$?
    [[ $status -eq $expected ]] || fail "$*: exit $status, expected $expected."
    grep -Fq "$text" "$scratch/output" || fail "$*: no '$text'."
    [[ ! -s $log ]] || fail "$* ran."
    printf '%s: exit %s and %s\n' "$*" "$status" "$text"
}

# A relative TMPDIR can hide a separator in the Git search limit.
mkdir "$scratch/qa:dev"
ln -s "$scratch/qa:dev" "$repo/temp"
stops 1 'Set TMPDIR to a folder without ":"' env TMPDIR=temp bash "$PWD/tests/Integration/check-policy.sh"

# A lock file that does not open stops the command before any check.
rm "$lock"
mkdir "$lock"
stops 2 "Cannot open the harness lock $lock." scripts/harness-lock.sh scripts/fake.sh 0
stops 2 "Cannot open the harness lock $lock." scripts/fake-heavy.sh 0
rmdir "$lock"

# A wait for the lock above 7 minutes stops the command before any check.
expect 'Free lock, wait of 420 s' 0 busy env BSFM_HARNESS_LOCK_WAIT=420 scripts/harness-lock.sh scripts/fake.sh 0
for wait in 421 0421 99999999999999999999; do
    stops 2 'at most 420 s' env BSFM_HARNESS_LOCK_WAIT="$wait" scripts/harness-lock.sh scripts/fake.sh 0
done
stops 2 'at most 420 s' env BSFM_HARNESS_LOCK_WAIT=421 scripts/fake-heavy.sh 0
stops 2 'at most 420 s' env BSFM_HARNESS_LOCK_WAIT=421 composer check

expect 'Lock of an ancestor wrapper' 0 'busy busy' \
    scripts/harness-lock.sh scripts/fake.sh 0 scripts/harness-lock.sh scripts/fake.sh 0
expect 'Lock of an ancestor wrapper, heavy check script' 0 'busy busy' \
    scripts/harness-lock.sh scripts/fake.sh 0 scripts/fake-heavy.sh 0
expect 'Lock of an ancestor flock -o' 0 busy \
    flock -w 420 -E 75 -o "$lock" scripts/harness-lock.sh scripts/fake.sh 0
expect 'Lock of an ancestor flock -o, heavy check script' 0 busy \
    flock -w 420 -E 75 -o "$lock" scripts/fake-heavy.sh 0

expect 'Service in the background' 0 busy scripts/harness-lock.sh scripts/fake.sh 0 service
kill -0 "$(< "$log.service")" || fail 'The background service stopped with the command.'

# Hold the lock in another process, then check that each heavy command stops before any check.
bash -c 'exec 9>> "$1" && flock 9 && exec sleep 60' holder "$lock" &
stray+=("$!")
for _ in {1..50}; do
    flock -n "$lock" true || break
    sleep 0.1
done
flock -n "$lock" true && fail 'The other process did not take the lock.'

# Usage: busy <command...>
# Run the command from the main worktree, then check that it stopped with code 75 and the lock path.
busy() {
    stops 75 "The harness lock $lock stayed busy for 1 s." "$@"
}

busy scripts/harness-lock.sh scripts/fake.sh 0
busy scripts/fake-heavy.sh 0
busy "$tree/scripts/fake-heavy.sh" 0
for command in "${heavy[@]}"; do
    busy "$command"
done
busy composer check
busy composer coverage
busy composer mutation

# Usage: broken <command...>
# Run the command from the main worktree, then check that it stopped on the Git error before any check.
# The text of Git after "fatal: " changes between Git versions, so the check does not read it.
broken() {
    stops 2 'Cannot find the harness lock: fatal: ' "$@"
    grep -q '^Cannot find the harness lock: fatal: ' "$scratch/output" || fail "$*: no line with the Git error."
    ! grep -Fq 'Not in a Git repository' "$scratch/output" || fail "$*: the Git error shows as no repository."
}

# A GIT_DIR that names a missing folder, then a worktree without its metadata folder.
missing=(env GIT_DIR="$scratch/missing")
broken "${missing[@]}" scripts/harness-lock.sh scripts/fake.sh 0
broken "${missing[@]}" scripts/fake-heavy.sh 0
broken "${missing[@]}" scripts/check-http.sh
# Composer clears GIT_DIR, so composer check takes the lock of the repository of its scripts.
busy "${missing[@]}" composer check
mv "$repo/.git/worktrees/tree" "$scratch/metadata"
broken "$tree/scripts/harness-lock.sh" scripts/fake.sh 0
broken "$tree/scripts/fake-heavy.sh" 0
broken composer --working-dir="$tree" check
mv "$scratch/metadata" "$repo/.git/worktrees/tree"
# A repository without .git/HEAD: Git finds no repository, but the .git folder is there.
mv "$repo/.git/HEAD" "$scratch/HEAD"
broken scripts/harness-lock.sh scripts/fake.sh 0
broken scripts/fake-heavy.sh 0
broken scripts/check-http.sh
mv "$scratch/HEAD" "$repo/.git/HEAD"
kill "${stray[-1]}"
wait "${stray[-1]}" || true
grep -Fq 'BSFM_HARNESS_LOCK_WAIT:-420' scripts/harness-lock.sh || fail 'The default wait is not 420 s.'

# Outside a Git repository, run without the lock and say it once.
plain="$scratch/plain"
mkdir -p "$plain/scripts"
cp "$repo"/scripts/{harness-lock.sh,fake.sh,fake-heavy.sh} "$plain/scripts/"
unset FAKE_LOCK
: > "$log"
status=0
(cd "$plain" && scripts/harness-lock.sh scripts/fake-heavy.sh 5) > "$scratch/output" 2>&1 || status=$?
[[ $status -eq 5 && $(paste -sd ' ' "$log") == ran ]] || fail "Outside Git: exit $status, expected 5 and one run."
[[ $(< "$scratch/output") == 'Not in a Git repository: run without the harness lock.' ]] \
    || fail 'Outside Git: expected one line.'
echo 'Outside Git: exit 5 and one line.'
