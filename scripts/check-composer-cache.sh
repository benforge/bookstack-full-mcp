#!/usr/bin/env bash
# Check the Composer cache of package archives before CI saves it.
# The folder must be the cache-files-dir of Composer, out of the Composer home,
# the workspace of the checkouts and the runner temp folder. It holds only the
# package archives that Composer writes: <vendor>/<package>/<SHA-1>.zip.
# Each archive must be a valid ZIP. A Composer install of the job, in the
# workspace or in the runner temp folder, must have installed its package, or
# the archive must be a restored file that did not change.
#
# With --list, just after the restore, the script writes the path and the
# SHA-256 of each restored file to the runner temp folder, and nothing else.
# Without a restored cache, the list is empty. The check reads this list, and
# fails if it is missing or unreadable. The restore tries the primary key
# first, then the most recent cache whose key starts with the restore key. It
# searches the current branch, then main. A pull request can also restore the
# caches of its base branch. Sections "Cache key matching" and "Restrictions
# for accessing a cache" of
# https://docs.github.com/en/actions/reference/workflows-and-actions/dependency-caching
# Only main saves, after this check. So a restored file was checked before.
set -euo pipefail

fail() {
    printf 'Refused Composer cache: %s\n' "$*" >&2
    exit 1
}

list=
if [[ "${1:-}" == --list ]]; then
    list=yes
    shift
fi
if [[ $# -ne 1 ]]; then
    echo "Usage: check-composer-cache.sh [--list] <cache-files-dir>" >&2
    exit 2
fi
restored=${RUNNER_TEMP:?}/composer-cache-restored.sha256
files_dir=$(composer config cache-files-dir)

if [[ -n "$list" ]]; then
    [[ "$(realpath -m -- "$1")" == "$(realpath -m -- "$files_dir")" ]] \
        || fail "$1 is not the cache-files-dir of Composer ($files_dir)."
    names=()
    if [[ -e "$1" || -L "$1" ]]; then
        [[ -d "$1" && ! -L "$1" ]] || fail "$1 is not a folder."
        mapfile -d '' names < <(find "$1" -type f -printf '%P\0')
        wait "$!" || fail "find could not list $1."
    fi
    # sha256sum -z ends each line with NUL and does not escape the file name, section OPTIONS of
    # https://manpages.ubuntu.com/manpages/noble/en/man1/sha256sum.1.html
    if [[ ${#names[@]} -gt 0 ]]; then
        (cd -- "$1" && sha256sum -z -- "${names[@]}") > "$restored"
    else
        : > "$restored"
    fi
    echo "Composer cache $1: ${#names[@]} restored files listed in $restored."
    exit 0
fi

[[ -d "$1" && ! -L "$1" ]] || fail "$1 is not a folder."
folder=$(realpath -e -- "$1")
[[ "$folder" == "$(realpath -m -- "$files_dir")" ]] || fail "$folder is not the cache-files-dir of Composer ($files_dir)."

home=$(composer config home)
for base in "$home" "${GITHUB_WORKSPACE:?}" "${RUNNER_TEMP:?}"; do
    base=$(realpath -m -- "$base")
    if [[ "$folder" == "$base" || "$folder" == "$base"/* ]]; then
        fail "$folder is in $base."
    fi
done

repository=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)
declare -A tracked=()
while read -r _ blob _; do
    tracked[$blob]=1
done < <(git -C "$repository" ls-files --stage)
wait "$!" || fail "git could not list the files of $repository."

mapfile -d '' entries < <(find "$folder" -mindepth 1 -printf '%P\0')
wait "$!" || fail "find could not list $folder."

# Each Composer install writes the packages that it installed in vendor/composer/installed.json.
# The folder of a package can hold the vendor folder of its own build: the check skips it.
mapfile -d '' records < <(find "$GITHUB_WORKSPACE" "$RUNNER_TEMP" -path '*/vendor/*/vendor' -prune \
    -o -path '*/vendor/composer/installed.json' -type f -print0)
wait "$!" || fail "find could not list the Composer installs of the job."
declare -A installed=()
if [[ ${#records[@]} -gt 0 ]]; then
    mapfile -t packages < <(php -r '
        foreach (array_slice($argv, 1) as $record) {
            $installed = json_decode((string) file_get_contents($record), true, flags: JSON_THROW_ON_ERROR);
            foreach ($installed["packages"] as $package) {
                echo $package["name"], "\n";
            }
        }
    ' -- "${records[@]}")
    wait "$!" || fail "php could not read the Composer installs of the job."
    for package in "${packages[@]}"; do
        installed[$package]=1
    done
fi

# Each line of the list is "<SHA-256>  <path>", and ends with NUL.
[[ -f "$restored" && ! -L "$restored" ]] || fail "$restored is missing: the step just after the restore writes it."
declare -A listed=()
if [[ -s "$restored" ]]; then
    [[ "$(tail -c 1 -- "$restored" | od -An -tx1 | tr -d ' \n')" == 00 ]] || fail "$restored is not a list of SHA-256 sums."
    while IFS= read -r -d '' line; do
        [[ "$line" =~ ^([0-9a-f]{64})\ \ (.+)$ ]] || fail "$restored is not a list of SHA-256 sums."
        listed[${BASH_REMATCH[2]}]=${BASH_REMATCH[1]}
    done < "$restored"
fi

name='[a-z0-9_.-]+'
archives=0
for entry in "${entries[@]}"; do
    path=$folder/$entry
    if [[ -L "$path" ]] || [[ ! -f "$path" && ! -d "$path" ]]; then
        fail "$entry is not a regular file or folder."
    fi
    if [[ -d "$path" ]]; then
        [[ "$entry" =~ ^$name(/$name)?$ ]] || fail "$entry is not a package archive of Composer."
        continue
    fi
    case "${entry##*/}" in
        auth.json | config.json) fail "$entry is a Composer configuration file." ;;
        bookstack-full-mcp*.zip) fail "$entry is a module ZIP." ;;
    esac
    [[ -z "${tracked[$(git hash-object --no-filters -- "$path")]:-}" ]] || fail "$entry is a file of the repository."
    [[ "$entry" =~ ^$name/$name/[0-9a-f]{40}\.zip$ ]] || fail "$entry is not a package archive of Composer."
    [[ "$(head -c 4 -- "$path" | od -An -tx1 | tr -d ' \n')" == 504b0304 ]] || fail "$entry is not a ZIP archive."
    # unzip -t reads the full structure, extracts each file in memory and compares its CRC.
    # Its exit code is 0 only when it finds no error and no warning, sections OPTIONS and DIAGNOSTICS of
    # https://manpages.ubuntu.com/manpages/noble/en/man1/unzip.1.html
    unzip -tqq "$path" > /dev/null 2>&1 || fail "$entry is not a valid ZIP archive."
    if [[ -z "${installed[${entry%/*}]:-}" ]]; then
        sum=$(sha256sum < "$path")
        [[ -n "${listed[$entry]:-}" && "${sum%% *}" == "${listed[$entry]}" ]] \
            || fail "$entry is not an archive of a package that Composer installed in this job," \
                "and not a restored file with the same SHA-256."
    fi
    archives=$((archives + 1))
done

echo "Composer cache $folder: $archives package archives, no other file."
