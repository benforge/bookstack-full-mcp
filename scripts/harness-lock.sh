#!/usr/bin/env bash
# Run a heavy check under the repository harness lock, <git common dir>/harness.lock.
#
# Usage: scripts/harness-lock.sh <command> [argument...]
# A heavy check script can instead source this file with its arguments as its first step:
#     source "$(dirname "${BASH_SOURCE[0]}")/harness-lock.sh" "$@"
#
# All the worktrees of a repository share the lock. Wait at most BSFM_HARNESS_LOCK_WAIT
# seconds for it, 420 by default and at most 420, then exit with code 75. Exit with code 2
# before the command on a wrong wait, a Git error or a lock file that does not open.
# When an ancestor process holds the lock, run at once: composer check runs
# scripts/check-http.sh, and a caller can still use flock -o.
# The command does not get the lock file descriptor, so a service that the command starts
# in the background does not keep the lock. Outside a Git repository, for example in the
# git archive copy of CI, run without the lock: see harness_lock_common_dir.

harness_lock_wait=${BSFM_HARNESS_LOCK_WAIT:-420}
harness_lock_script=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)/harness-lock.sh

# Print the Git common folder. Return 1 outside a Git repository and 2 when Git fails.
# Outside a Git repository means that the search of Git finds no repository and that the
# project root, the parent folder of scripts/, has no .git entry. Git adds "(or any ..." to
# "not a git repository" only when its search finds no repository. Any other Git error is
# a Git error, for example a GIT_DIR or a .git file that names a missing folder, or a .git
# folder without HEAD.
# Keep the diagnostics of Git, for example its traces, out of the path.
harness_lock_common_dir() {
    local error status=0 scripts=${harness_lock_script%/*}
    local root=${scripts%/*}
    { error=$(LC_ALL=C git -C "$scripts" rev-parse --path-format=absolute --git-common-dir \
        2>&1 >&3 3>&-); } 3>&1 || status=$?
    if (( status == 0 )); then
        return 0
    elif (( status == 128 )) && [[ $error == *'fatal: not a git repository (or any '* ]] \
        && [[ ! -e $root/.git && ! -L $root/.git ]]; then
        return 1
    else
        printf 'Cannot find the harness lock: %s\n' "$error" >&2
        return 2
    fi
}

# Return 0 when this process or one of its ancestors holds a lock on the lock file.
harness_lock_held() {
    local lock=$1 pid=$$ fd key value
    while (( pid > 1 )); do
        for fd in /proc/"$pid"/fd/*; do
            if [[ $fd -ef $lock ]] && grep -qs '^lock:.*FLOCK' "/proc/$pid/fdinfo/${fd##*/}"; then
                return 0
            fi
        done
        value=0
        while read -r key value; do
            [[ $key != PPid: ]] || break
        done < "/proc/$pid/status"
        pid=$value
    done
    return 1
}

# Take the lock, then run the command without the lock file descriptor.
harness_lock_run() {
    local lock=$1 fd status=0
    shift
    if ! exec {fd}>> "$lock"; then
        printf 'Cannot open the harness lock %s.\n' "$lock" >&2
        return 2
    fi
    flock -w "$harness_lock_wait" -E 75 "$fd" || status=$?
    if (( status == 75 )); then
        printf 'The harness lock %s stayed busy for %s s. Run the command again.\n' "$lock" "$harness_lock_wait" >&2
    fi
    if (( status != 0 )); then
        return "$status"
    fi
    "$@" {fd}>&- || status=$?
    return "$status"
}

# Return 0 when the caller can run without taking the lock itself, and 3 when it must.
harness_lock_check() {
    local status=0
    if [[ ! $harness_lock_wait =~ ^[0-9]{1,3}$ ]] || (( 10#$harness_lock_wait > 420 )); then
        echo 'Set BSFM_HARNESS_LOCK_WAIT to a whole number of seconds, at most 420 s.' >&2
        return 2
    fi
    harness_lock=$(harness_lock_common_dir)/harness.lock || status=$?
    if (( status == 1 )); then
        [[ -n ${BSFM_HARNESS_UNLOCKED:-} ]] || echo 'Not in a Git repository: run without the harness lock.' >&2
        export BSFM_HARNESS_UNLOCKED=1
        return 0
    fi
    if (( status != 0 )); then
        return "$status"
    fi
    if harness_lock_held "$harness_lock"; then
        return 0
    fi
    return 3
}

harness_lock_status=0
harness_lock_check || harness_lock_status=$?
if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
    if (( $# == 0 )); then
        echo 'Usage: scripts/harness-lock.sh <command> [argument...]' >&2
        exit 2
    fi
    case $harness_lock_status in
        0) exec "$@" ;;
        3) harness_lock_run "$harness_lock" "$@"; exit $? ;;
        *) exit "$harness_lock_status" ;;
    esac
else
    case $harness_lock_status in
        0) ;;
        3) exec "$harness_lock_script" "$0" "$@" ;;
        *) exit "$harness_lock_status" ;;
    esac
fi
