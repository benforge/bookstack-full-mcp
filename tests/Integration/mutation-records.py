"""Check that scripts/coverage-php.sh records the Pest process of a mutant, and no other PHP process."""

import os
from pathlib import Path
import shutil
import signal
import subprocess
import tempfile
import time



def fail(message):
    raise SystemExit(message)


COVERAGE_PHP = Path("scripts/coverage-php.sh").resolve()
# The wrapper runs this PHP. The wrapper itself is first in PATH, as in a mutant process.
PHP = shutil.which("php") or fail("PHP is missing.")
FAKE_PEST = """#!/usr/bin/env php
<?php
// Stand-in for vendor/bin/pest: write the JUnit log that --log-junit names, then exit with the given code.
$arguments = array_slice($argv, 1);
$log = $arguments[array_search('--log-junit', $arguments, true) + 1] ?? null;
if ($log !== null) {
    file_put_contents($log, '<testsuites/>');
}
if (in_array('--wait', $arguments, true)) {
    sleep(30);
}
exit((int) getenv('FAKE_EXIT'));
"""
PHP_COMMAND = "<?php exit((int) getenv('FAKE_EXIT'));\n"


def run(work, command, **environment):
    """Run a command with the wrapper first in PATH, as the mutant process gets it."""
    records = work / "records"
    env = dict(os.environ, BSFM_COVERAGE_PHP=PHP, BSFM_COVERAGE_COLLECTOR=str(work / "collector.php"),
               HTTP_TEST_WORK=str(work), PATH=f"{work / 'bin'}:{os.environ['PATH']}", FAKE_EXIT="2")
    env.pop("PEST_MUTATION_TESTING", None)
    env.pop("BSFM_MUTATION_RECORDS", None)
    env.update(environment)
    # A mutant process gets these variables from the plugin and from scripts/check-mutation.sh.
    if "records" not in environment:
        env["BSFM_MUTATION_RECORDS"] = str(records)
    env.pop("records", None)
    for entry in records.iterdir():
        entry.unlink()
    result = subprocess.run(command, env=env, cwd=work, capture_output=True, text=True, timeout=60)
    return result, sorted(path.name for path in records.iterdir()), records


with tempfile.TemporaryDirectory() as directory:
    work = Path(directory).resolve()
    (work / "bin").mkdir()
    (work / "bin/php").symlink_to(COVERAGE_PHP)
    (work / "records").mkdir()
    (work / "collector.php").write_text("<?php\n")
    pest = work / "vendor/bin/pest"
    pest.parent.mkdir(parents=True)
    pest.write_text(FAKE_PEST)
    pest.chmod(0o755)
    (work / "artisan").write_text(PHP_COMMAND)
    mutant = {"PEST_MUTATION_TESTING": "/repository/src/OAuth/Token.php", "TEST_TOKEN": "3"}

    # The Pest process of a mutant: its exit code, mutated file and TEST_TOKEN, and its JUnit log.
    result, names, records = run(work, ["vendor/bin/pest", "--bail", "--filter=a|b"], **mutant)
    if result.returncode != 2:
        fail(f"Expected the exit code of Pest (2). Got {result.returncode}. {result.stderr}")
    record = [name for name in names if name.endswith(".record")]
    journal = [name for name in names if name.endswith(".xml")]
    if len(record) != 1 or len(journal) != 1 or record[0][:-len(".record")] != journal[0][:-len(".xml")]:
        fail(f"Expected one record and its JUnit log. Got {names}.")
    expected = "2\t/repository/src/OAuth/Token.php\t3\n"
    if (records / record[0]).read_text() != expected:
        fail(f"Expected the record {expected!r}. Got {(records / record[0]).read_text()!r}.")
    if (records / journal[0]).read_text() != "<testsuites/>":
        fail("Pest did not get --log-junit with the path of the JUnit log.")

    # A process that exits with 0 is a mutant that no test killed: record it too.
    result, names, records = run(work, ["vendor/bin/pest"], FAKE_EXIT="0", **mutant)
    record = [name for name in names if name.endswith(".record")]
    if result.returncode != 0 or len(record) != 1 or not (records / record[0]).read_text().startswith("0\t"):
        fail(f"Expected a record with exit code 0. Got {result.returncode} and {names}.")

    # A PHP command that a test starts in the mutant process adds no record and keeps its exit code.
    for command in (["php", "artisan"], ["php", "-r", "exit((int) getenv('FAKE_EXIT'));"], ["php", str(work / "artisan")]):
        result, names, _ = run(work, command, **mutant)
        if names != [] or result.returncode != 2:
            fail(f"Expected no record and exit code 2 from {command}. Got {names} and {result.returncode}. {result.stderr}")

    # Without a mutant or without a folder for the records, Pest runs as before.
    result, names, _ = run(work, ["vendor/bin/pest"])
    if names != [] or result.returncode != 2:
        fail(f"Expected no record outside a mutant process. Got {names} and {result.returncode}.")
    result, names, _ = run(work, ["vendor/bin/pest"], records="", **mutant)
    if names != [] or result.returncode != 2:
        fail(f"Expected no record without BSFM_MUTATION_RECORDS. Got {names} and {result.returncode}.")

    # A signal for the wrapper stops Pest too, as when the plugin ends a mutant that timed out.
    environment = dict(os.environ, BSFM_COVERAGE_PHP=PHP, BSFM_COVERAGE_COLLECTOR=str(work / "collector.php"),
                       HTTP_TEST_WORK=str(work), PATH=f"{work / 'bin'}:{os.environ['PATH']}",
                       BSFM_MUTATION_RECORDS=str(work / "records"), **mutant)
    for entry in (work / "records").iterdir():
        entry.unlink()
    with subprocess.Popen(["vendor/bin/pest", "--wait"], env=environment, cwd=work) as process:
        for _ in range(100):
            if any(entry.name.endswith(".record") for entry in (work / "records").iterdir()):
                break
            time.sleep(0.05)
        time.sleep(0.5)
        process.send_signal(signal.SIGTERM)
        try:
            code = process.wait(timeout=10)
        except subprocess.TimeoutExpired:
            process.kill()
            fail("The wrapper did not stop Pest after SIGTERM.")
    if code != 143:
        fail(f"Expected exit code 143 after SIGTERM. Got {code}.")

print("The wrapper records the Pest process of a mutant and no other PHP process.")
