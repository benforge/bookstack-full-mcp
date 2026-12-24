# Agent instructions

## Language

Write everything in this repository in English: code, comments, commits, branches and documentation.

## Harness

Install the development tools, then run the full harness:

```sh
composer install
composer check
```

The harness must be green before you submit a change.
See [Checks](CONTRIBUTING.md#checks) for the tools and the PHP Insights score requirements.

## Rules

- Write the test first. Run it and check that it fails for the expected reason.
- The distributed code in `src/` must run on PHP 8.3. PHPStan and Rector check this target.
- Do not add a production dependency without approval.
- Commits follow Conventional Commits.
