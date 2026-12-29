#!/usr/bin/env bash
# Give the mutation batches of a CI run to the matrix of the mutation jobs.
#
# MUTATION_BATCHES is all for all the batches, or batch names separated
# by spaces for these batches only. For these two forms, the script first
# refuses an invalid manifest or test suite, as scripts/mutation-batches.php
# does, and an unknown batch name. Then it writes the JSON list of the batch
# names to the batches output of the step. An empty value, or a value of
# spaces only, writes an empty list and does none of these checks.
set -euo pipefail

read -ra names <<<"${MUTATION_BATCHES:-}"
if [[ ${#names[@]} -eq 0 ]]; then
    batches='[]'
else
    if [[ ${names[*]} == all ]]; then
        names=()
    fi
    plan=$(php scripts/mutation-batches.php "${names[@]}")
    batches=$(cut -f1 <<<"$plan" | php -r 'echo json_encode(file("php://stdin", FILE_IGNORE_NEW_LINES), JSON_THROW_ON_ERROR);')
fi
echo "Mutation batches of the run: $batches"
echo "batches=$batches" >> "$GITHUB_OUTPUT"
