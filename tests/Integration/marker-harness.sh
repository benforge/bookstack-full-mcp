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
        'min-quality' => 82.8,
        'min-complexity' => 88.5,
        'min-architecture' => 94.1,
        'min-style' => 98.7,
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
sed -i 's/min-quality.*82.8/min-quality\x27 => 82.7/' "$work/phpinsights.php"
expect_result 'min-quality is below 82.8'

# Restore the configuration before testing each independent marker.
sed -i "s/min-quality.*82.7/min-quality' => 82.8/" "$work/phpinsights.php"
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

# Build the flags here because the marker check reads this script too.
for option in covered-only ignore except mutators class mutation-id ignore-min-score-on-zero-mutations mutator id; do
    probe scripts/sample.sh $'#!/bin/sh\n'"vendor/bin/pest --mutate --$option" \
        "scripts/sample.sh:2 mutation scope (--$option)"
done
probe .github/workflows/sample.yaml $'jobs:\n  example:\n    steps:\n      - run: pest --mutate --'ignore=src \
    '.github/workflows/sample.yaml:4 mutation scope (--'ignore')'
probe composer.json $'{\n"scripts":{"mutation":"pest --mutate --''except=Example"}}' \
    'composer.json:2 mutation scope (--'except')'
probe scripts/run $'#!/bin/bash\npest --mutate --'class=Example 'scripts/run:2 mutation scope (--'class')'
for setting in coveredOnly ignore except mutator class mutationId ignoreMinScoreOnZeroMutations; do
    probe tests/Pest.php $'<?php\npest()->mutation()\n    ->'"$setting();" "tests/Pest.php:3 mutation scope ($setting)"
done
probe tests/Pest.php $'<?php\npest()->mutation()->min(80, true);' 'tests/Pest.php:2 mutation scope (min)'
probe pest.mutate.php $'<?php\nreturn ["excluded_mutators" => ["Example"]];' 'pest.mutate.php:2 mutation scope (excluded_mutators)'
probe phpunit.mutation.xml $'<phpunit><source>\n<exclude><directory>src</directory></exclude></source></phpunit>' \
    'phpunit.mutation.xml:2 mutation scope (exclude)'
probe phpunit.mutation.xml $'<phpunit><source><include>\n<directory>src/OAuth</directory></include></source></phpunit>' \
    'phpunit.mutation.xml:2 mutation scope (directory)'
probe phpunit.mutation.xml $'<phpunit><php>\n<env name="PEST_MUTATE_COVERED_ONLY" value="1"/></php></phpunit>' \
    'phpunit.mutation.xml:2 mutation scope (PEST_MUTATE_COVERED_ONLY)'
probe tests/Pest.php $'<?php\nmutates(Example::class);' 'tests/Pest.php:2 mutation scope (mutates)'
probe tests/Pest.php $'<?php\npest()->mutate()->path("src/OAuth");' 'tests/Pest.php:2 mutation scope (path)'
probe scripts/setup.php $'<?php\npest()->mutate()->ignore("src");' 'scripts/setup.php:2 mutation scope (ignore)'
witness tests/Collection.php '<?php return $collection->except("example");' '' || failures=1
witness scripts/sample.sh 'npm ci --ignore-scripts' ''
cp "$work/phpinsights.php" "$work/config"
# Write the approved relaxations and minimums, then one entry that replaces or adds a setting.
insights() {
    local entry=$1 diagnostic=$2
    {
        cat <<'PHP'
<?php

return [
    'remove' => [
        \PHP_CodeSniffer\Standards\Generic\Sniffs\Files\LineLengthSniff::class,
        \SlevomatCodingStandard\Sniffs\Functions\StaticClosureSniff::class,
    ],
    'config' => [
        \NunoMaduro\PhpInsights\Domain\Insights\MethodCyclomaticComplexityIsHigh::class => ['maxMethodComplexity' => 8],
        \SlevomatCodingStandard\Sniffs\Functions\FunctionLengthSniff::class => ['maxLinesLength' => 30],
    ],
PHP
        sed -n '/requirements/,/^    \],/p' "$work/config"
        printf '    %s\n' "$entry" '];'
    } > "$work/phpinsights.php"
    expect_result "$diagnostic" || failures=1
}
insights '' ''
insights "'exclude' => ['src']," 'phpinsights.php: targeted analysis exclusion (exclude)'
insights "'paths' => ['src']," 'phpinsights.php: unapproved setting (paths)'
insights "'add' => []," 'phpinsights.php: unapproved setting (add)'
insights "'remove' => ['Sample\\\\Sniff']," 'phpinsights.php: unapproved removal (Sample\Sniff)'
insights "'config' => ['Sample\\\\Sniff' => []]," 'phpinsights.php: unapproved configuration (Sample\Sniff)'
complexity='\NunoMaduro\PhpInsights\Domain\Insights\MethodCyclomaticComplexityIsHigh::class'
insights "'config' => [$complexity => ['maxMethodComplexity' => 9]]," \
    'phpinsights.php: unapproved configuration (NunoMaduro\PhpInsights\Domain\Insights\MethodCyclomaticComplexityIsHigh)'
insights "'config' => [$complexity => ['maxMethodComplexity' => 8, 'exclude' => ['src']]]," \
    'phpinsights.php: unapproved configuration (NunoMaduro\PhpInsights\Domain\Insights\MethodCyclomaticComplexityIsHigh)'
sed -i "/min-style/a\        'disable-security-check' => true," "$work/config"
insights '' 'phpinsights.php: unapproved setting (requirements.disable-security-check)'
sed -i '/disable-security-check/d' "$work/config"
sed -i "s/min-style' => 98.7/min-style' => 99/" "$work/config"
insights '' ''
sed -i "s/min-style' => 99/min-style' => 98.6/" "$work/config"
insights '' 'phpinsights.php: min-style is below 98.7 or is missing.'
exit "$failures"
