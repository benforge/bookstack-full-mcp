#!/usr/bin/env bash
# Run in a disposable copy after composer install.
set -euo pipefail

work=$(mktemp -d "${TMPDIR:?Set TMPDIR to a private directory on disk}/marker-harness.XXXXXX")
trap 'find "$work" -depth -delete' EXIT
mkdir -p "$work/.github/workflows" "$work/scripts" "$work/src" "$work/tests"
cat > "$work/src/Words.php" <<'PHP'
<?php

return ['@phpstan-ignore', '@file_get_contents', 'markTestSkipped', 'continue-on-error: true'];
PHP

cat > "$work/phpinsights.php" <<'PHP'
<?php

return [
    'requirements' => [
        'min-quality' => 82,
        'min-complexity' => 83,
        'min-architecture' => 94,
        'min-style' => 87,
    ],
];
PHP

expect_result() {
    local expected=$1 status=0
    php scripts/check-markers.php "$work" > "$work/output" 2>&1 || status=$?
    if [[ -z "$expected" && "$status" -eq 0 ]]; then
        echo 'The check accepted words in PHP test data.'
    elif [[ -n "$expected" && "$status" -eq 1 ]] && grep -Fq "$expected" "$work/output"; then
        printf 'The check rejected "%s" (exit %s).\n' "$expected" "$status"
    else
        printf 'Unexpected result for "%s" (exit %s).\n' "${expected:-PHP test data}" "$status" >&2
        cat "$work/output" >&2
        return 1
    fi
}

witness() {
    local file=$1 content=$2 diagnostic=$3
    printf '%s\n' "$content" > "$work/$file"
    local result=0
    expect_result "$diagnostic" || result=$?
    unlink "$work/$file"
    return "$result"
}

expect_result ''
witness src/Ignore.php '<?php /* @phpstan-ignore argument.type */' 'analysis suppression'
witness src/Operator.php '<?php @file_get_contents("fixture");' 'PHP error suppression'
witness tests/Skip.php '<?php it("fixture")->skip();' 'skipped test'
witness phpstan-baseline.neon 'parameters: {}' 'analysis baseline'
witness phpstan.neon $'parameters:\n    excludePaths:\n        - tests/Http/bin' 'targeted analysis exclusion'
witness .github/workflows/sample.yml $'jobs:\n  example:\n    continue-on-error: true' 'tolerated CI failure'
witness .github/workflows/sample.yml $'jobs:\n  example:\n    steps:\n      - run: echo sample # zizmor: ignore[adhoc-packages]' 'analysis suppression'
sed -i 's/min-quality.*82/min-quality\x27 => 81/' "$work/phpinsights.php"
expect_result 'min-quality is below 82'

# Restore the configuration before testing each independent marker.
sed -i "s/min-quality.*81/min-quality' => 82/" "$work/phpinsights.php"
failures=0
probe() {
    witness "$@" || failures=1
}
probe tests/Ignore.php '<?php arch("fixture")->ignoring("example");' 'targeted analysis exclusion'
probe tests/Only.php '<?php it("fixture")->only();' 'exclusive test selection'
probe src/Ignore.php '<?php #[CodeCoverageIgnore] function sample(): void {}' 'analysis suppression'
probe src/Style.php '<?php // @codingStandardsIgnoreLine' 'analysis suppression'
probe src/Mutation.php $'<?php\n\n/**\n * @pest-mutate-ignore\n */\nfunction sample(): void {}' 'src/Mutation.php:4'
probe src/Mutation.php '<?php return "@pest-mutate-ignore: sample";' 'src/Mutation.php:1'
probe rector.php '<?php return $config->withSkipPath("src");' 'targeted analysis exclusion'
probe composer-dependency-analyser.php '<?php return $config->ignoreErrorsOnPackage("example/package");' 'analysis suppression'
probe composer-dependency-analyser.php '<?php return $config->ignoreErrorsOnPath("src");' 'analysis suppression'
probe phpunit.xml '<phpunit><source><exclude><directory>src</directory></exclude></source></phpunit>' 'targeted PHPUnit exclusion'
probe phpunit.http.xml '<phpunit><groups><exclude><group>sample</group></exclude></groups></phpunit>' 'targeted PHPUnit exclusion'
# \x2d writes the dash, so that this file does not contain the option itself.
probe composer.json $'{"scripts": {"test": "pest --do-not-fail-on\x2ddeprecation"}}' \
    $'composer.json: test failure override (--do-not-fail-on\x2ddeprecation)'
probe scripts/sample.sh $'vendor/bin/pest --do-not-fail-on\x2dwarning' \
    $'scripts/sample.sh: test failure override (--do-not-fail-on\x2dwarning)'
probe .github/workflows/sample.yml $'jobs:\n  example:\n    steps:\n      - run: vendor/bin/phpunit --do-not-fail-on\x2dphpunit-deprecation' \
    $'.github/workflows/sample.yml: test failure override (--do-not-fail-on\x2dphpunit-deprecation)'
probe tests/run.sh $'php vendor/bin/pest -c phpunit.http.xml --do-not-fail-on\x2dnotice' \
    $'tests/run.sh: test failure override (--do-not-fail-on\x2dnotice)'

cp "$work/phpinsights.php" "$work/config"
for key in exclude remove; do
    sed "/^return \[/a\    '$key' => ['sample']," "$work/config" > "$work/phpinsights.php"
    expect_result "phpinsights.php: targeted analysis exclusion ($key)" || failures=1
done
exit "$failures"
