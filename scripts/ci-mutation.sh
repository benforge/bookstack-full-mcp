#!/usr/bin/env bash
# Run the mutation batches of a CI run after composer check.
#
# MUTATION_BATCHES is all for all the batches, batch names separated by
# spaces for these batches only, or empty for no batch.
set -euo pipefail

read -ra batches <<<"${MUTATION_BATCHES:-}"
case "${batches[*]}" in
    '') echo 'This run has no mutation batch.' ;;
    all) composer mutation -v ;;
    *) composer mutation -v -- "${batches[@]}" ;;
esac
