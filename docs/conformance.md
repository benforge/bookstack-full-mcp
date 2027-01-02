# MCP conformance

The `MCP conformance` workflow runs the official MCP conformance suite against the installed module.
The [official tests badge](../scripts/badges.py) shows whether all [configured profiles](../tests/Conformance/profiles.json) passed.
Pull requests and pushes to `main` or a [candidate branch](../CONTRIBUTING.md#checks) use the pinned suite.
On a push to `main`, a successful push or pull request run of this workflow on the same commit lets CI skip the suite.
The jobs then check the Composer cache keys and fill any missing caches.
The weekly run on `main` uses the latest npm release. Each job makes a lock file for the selected release and installs from it.
The workflow has one job for each profile:

- `2026-07-28`, with `server/discover` and no handshake.
- `2025-11-25`, with `initialize`.
- `2025-06-18`, with `initialize`, for Codex.

When the suite runs, each job builds a disposable BookStack v26.12.1 instance with test accounts and test content, on PHP 8.5.
It writes the suite version, profile status and scenario verdicts to the job summary.
The summary also has a source field for the suite:

- For the latest npm release, it gives the `gitHead` of this release.
  If the workflow cannot get the version or the `gitHead`, the summary gives `unavailable` in place of that value.
- For the reviewed pinned version, it gives the reviewed source commit.
- For another pinned version, it gives no source commit and says that the source is to verify.

The public summary omits check details and raw suite output.

## The pinned suite

`tests/Conformance/package.json` pins `@modelcontextprotocol/conformance` 0.2.0.
`tests/Conformance/package-lock.json` pins the suite and its dependencies with their integrity hashes.
The workflow installs them with `npm ci --ignore-scripts`.

Before the pin, we examined these sources:

- The npm release 0.2.0 has the integrity `sha512-Z9uY8+/QmyzxQ48gC5dof0gsg3GVwbyOVF2AHe2GmHFzFLaRpz926sPqRkhjAJ9V6rMkqn76U/cnhgHSFKeXGg==` and an SLSA provenance attestation.
- Its `gitHead` is `42652fa94e5797dab97380c765564ecb2d4ccbbe`. The tag `v0.2.0` of [modelcontextprotocol/conformance](https://github.com/modelcontextprotocol/conformance) points to the same commit.
- We read the server scenarios, the authorization server scenarios and the requirement sets of this commit.

A change of the pinned version is a change to review.
The workflow keeps the reviewed version and its source commit.
For another pinned version, the job summary gives no source commit and says that the source is to verify.
After the review, update the reviewed version and its source commit in the workflow with the pin.
Each week, [Dependabot](../.github/dependabot.yml) looks for a release that is at least 7 days old, and opens a pull request that changes the pin.
This pull request runs the pinned suite with the new release.
The weekly run selects one release for all three profiles and installs that exact version in each job.
It uses the same scenario decisions as the pinned run. A new scenario needs a review.

To run the same jobs on demand, open the workflow in GitHub Actions and select **Run workflow**.
Select `main` and choose `latest` to run the weekly check. Choose `pinned` to run the pinned suite.
Use **Run workflow** on the Composer and BookStack host workflows to run their nightly matrices on demand.

## Verdicts

`tests/Conformance/profiles.json` gives a decision for each scenario that the suite lists for a profile:

- `run` scenarios are required. `expect: pass` needs at least one passed check and no failed check.
  `expect: skip` needs a skip signal of the suite for each check. The reason tells why the suite cannot check the module.
- `ignore` names a check of a required scenario that the suite cannot run on the module, with its reason.
  If an ignored check passes, the control fails, so that the entry goes away.
- `not_applicable` scenarios do not run. Each one has its reason.

`tests/Conformance/bin/run.sh` runs each required scenario alone and records the exit code and the output of the suite.
The verdict uses the report (`checks.json`), this exit code and this output:

- The report must be a JSON list, and each check a JSON object.
  An object with number keys, such as `{"0": {...}}`, is not a list.
- Each check of the report needs an `id` and one of the statuses of the suite 0.2.0:
  `SUCCESS`, `FAILURE`, `WARNING`, `INFO` or `SKIPPED`.
- The suite 0.2.0 exits with code 1 when a check of the scenario fails, and with code 0 when no check fails.
  Another code, or a code that does not agree with the report, shows an error or an incomplete run.
  For example, a run that writes a passed report and then stops with code 137 fails the control.
- The suite 0.2.0 also exits with code 1 when its command line reports an error, also after it saved the report.
  The output must show the normal end of the run: after the report, the suite prints `Test Results:`
  and one line `Passed: <passed>/<passed + failed>, <failed> failed, <warnings> warnings`, then it exits.
  The control fails without this summary, when the summary does not agree with the report,
  and when the output has the line `Server test error:` or `Authorization server test error:`.
  The table gives the problem, never the output of the suite.
- A skip signal is a check with the status `SKIPPED`, or the check that the suite 0.2.0 writes, alone,
  when a scenario cannot run on a server without sessions:
  `server-session-lifecycle-skipped` (`INFO`) for `server-session-lifecycle`, and
  `server-sse-multiple-streams-session` (`WARNING`) for `server-sse-multiple-streams`.
  A report without a passed check is not a skip signal.

The local table also gives the exit code of each required scenario. Each verdict is one of:
`passed`, `skipped`, `failed`, `missing`, `invalid report`, `inconclusive`, `not applicable`, `unclassified` or `unknown`.
A skipped scenario is not a success. The job fails in these cases:

- A required scenario fails, or it gives another verdict than its expected verdict.
- The exit code of the suite does not agree with the report of a required scenario (`failed`).
- The output of the suite does not show the normal end of the run with this report (`failed`).
- A required scenario has no checks (`missing`).
- A check of the report is not a JSON object or has no `id` or no known status, or the report is not a JSON list (`invalid report`).
- No check passed, and a check is not a skip signal (`inconclusive`).
- The suite lists a scenario without a decision (`unclassified`), or a decision names a scenario that the suite does not list (`unknown`).

`python3 -I tests/Integration/conformance-runner.py` checks these verdicts with a double of the suite. It needs no instance.

## How the job reaches the module

In server mode, the suite sends no access token, and it has no option to send one.
The MCP endpoint of the module needs a token.
`tests/Conformance/bin/token.php` gets a token with the `mcp:read` scope for the test account `writer`, through the OAuth flow of the module.
`tests/Conformance/bin/relay.php` adds this token to each request of the suite.
It keeps the method, the path, the body and the other headers, also `Host` and `Origin`.
The token stays in a private file of the run. The relay never writes it to a log.

The authorization server leg sends its requests to the module directly.

## Scenarios that do not apply

The reasons are in `tests/Conformance/profiles.json`. In short:

- Many scenarios call tools of the reference server of the suite, for example `test_simple_text` or `test_missing_capability`.
  The module exposes only the tools of its closed catalog.
- The module declares only the `tools` capability. The scenarios for `prompts`, `resources`, `logging` and `completions` do not apply.
  The module answers `-32601` (Method not found) to the methods of the `prompts`, `resources` and `completions` capabilities.
- The `input-required-result-*` scenarios need tools that ask the client for input. The tools of the module do not.
- The module is stateless and gives no `Mcp-Session-Id`. With the handshake profiles, `server-session-lifecycle` and, for 2025-11-25, `server-sse-multiple-streams` give the skip signal of the suite. Their expected verdict is `skipped`.
- `authorization-code-grant` needs a person who signs in to BookStack in a browser. The HTTP checks in `tests/Http` cover the authorization code flow with PKCE.

## Scope selection and challenges

A request without a token gets HTTP 401 with `scope="mcp:read mcp:write"` in `WWW-Authenticate`.
Both the protected resource and the authorization server advertise only these scopes in `scopes_supported`.
Clients that follow the [MCP scope selection strategy](https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization#scope-selection-strategy) request administrative access separately.

Every MCP request needs `mcp:read`. Content changes also need `mcp:write`.
The audit log, the accounts, and the roles need `mcp:read` and [`mcp:admin`](guide/connect.md#give-administrative-access).
On HTTP 403 with `insufficient_scope`, the [scope challenge](https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization#scope-challenge-handling) keeps the granted scopes and adds the missing scope.
For example, a content writer who asks for the audit log gets `scope="mcp:read mcp:write mcp:admin"`.
The client needs fresh consent to add a scope. A refresh can keep or reduce access.

## Unsupported OAuth capabilities

The authorization server metadata of the module shows what it supports:
the authorization code grant with PKCE S256, the refresh token grant, public clients (`none`),
Client ID Metadata Documents, revocation and the `iss` parameter of RFC 9207.
These capabilities are not available. The suite has scenarios for some of them, but these scenarios do not test an MCP server:

| Capability | State |
| --- | --- |
| Dynamic Client Registration | Not available. |
| Confidential clients (`client_secret_basic`, `client_secret_post`) | Not available. The module accepts public clients with PKCE only. |
| Client credentials and JWT bearer grants, workload identity | Not available. They are extensions of the suite. |
| DPoP (RFC 9449) | Not available. The authorization server scenario `dpop` is in the draft revision only. |
| Enterprise-managed authorization | Not available. It is an extension of the suite. |

## Limits of the suite 0.2.0

- Server mode cannot send an access token. The relay is necessary.
- The suite marks a check that it cannot run as a failure, for example "Not testable: server does not list the diagnostic tool". `ignore` holds these checks with their reason.
- The `caching` scenario of 2026-07-28 calls `prompts/list`, `resources/list` and `resources/templates/list` without reading the capabilities.
  It marks the `-32601` answer of the module as a failure.
  The specification requires the caching hints on the results of these methods only, and the module gives no results for them.
  `ignore` holds the three checks `sep-2549-prompts-list-caching-hints`, `sep-2549-resources-list-caching-hints` and `sep-2549-resources-templates-list-caching-hints`.
  The other checks of `caching` stay required, for example the caching hints of `tools/list`.
- The suite has requirement sets for 2025-11-25 and 2026-07-28 only. The job runs 2025-06-18 with `--spec-version 2025-06-18`.
  The suite says that its 2025-11-25 set is a reconstruction from release 0.2.0-alpha.10.
- `dns-rebinding-protection` is for servers on localhost without authentication. The module has authentication. The scenario passes through the relay, because the relay keeps `Host` and `Origin`.

## Run it on a local instance

Install the suite, then run one profile through the runner of the installed module:

```sh
(cd tests/Conformance && npm ci --ignore-scripts)
CONFORMANCE_PROFILE=2026-07-28 tests/Http/bin/run-installed.sh 0 -- tests/Conformance/bin/run.sh
```

The runner needs the environment of `tests/Http/bin/setup.sh`.
`CONFORMANCE_PORT` sets the port of the relay (default 8046).
