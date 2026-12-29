"""Check that PCOV sees a continue statement in the installed module, with OPcache on."""

from http.client import HTTPConnection
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import time

with tempfile.TemporaryDirectory(dir=os.environ["TMPDIR"]) as directory:
    work = Path(directory).resolve()
    source = work / "modules/bookstack-full-mcp/src"
    source.mkdir(parents=True)
    probe = source / "Loop.php"
    probe.write_text("""<?php
foreach ([1, 2] as $number) {
    if ($number === 1) {
        continue;
    }
    echo $number;
}
echo opcache_is_script_cached(__FILE__) ? ' cached' : ' not cached';
""")
    env = dict(os.environ, HTTP_TEST_WORK=str(work), BSFM_HTTP_COVERAGE=str(work),
               BSFM_COVERAGE_PHP="php", BSFM_COVERAGE_COLLECTOR=str(Path("scripts/collect-http-coverage.php").resolve()))
    # Let OPcache cache the probe even when the file is less than two seconds old.
    command = ["scripts/coverage-php.sh", "-d", "opcache.file_update_protection=0",
               "-S", "127.0.0.1:0", "-t", str(source)]
    log = work / "server.log"
    with log.open("w") as output, subprocess.Popen(command, env=env, stderr=output) as server:
        try:
            for _ in range(100):
                address = re.search(r"127\.0\.0\.1:(\d+)", log.read_text())
                if address and server.poll() is None:
                    break
                time.sleep(0.05)
            else:
                raise SystemExit(f"PHP did not start. {log.read_text()}")

            client = HTTPConnection("127.0.0.1", int(address[1]), timeout=5)
            client.request("GET", "/Loop.php")
            response = client.getresponse()
            body = response.read()
            if response.status != 200 or not body.startswith(b"2"):
                raise SystemExit(f"The loop did not skip 1. {log.read_text()}")
            # Without OPcache, PHP compiles the module again for each request.
            if body != b"2 cached":
                raise SystemExit(f"Expected OPcache to cache the probe. Got {body!r}. {log.read_text()}")
            client.close()
            for _ in range(100):
                if not list(work.glob("pending-*")) and list(work.glob("http-*")):
                    break
                time.sleep(0.05)
            else:
                raise SystemExit(f"Missing HTTP coverage. {log.read_text()}")
        finally:
            server.terminate()

    report, = work.glob("http-*")
    lines = json.loads(report.read_text())["Loop.php"]["lines"]
    if 4 not in lines:
        raise SystemExit(f"Expected a hit on continue at Loop.php:4. Got {lines}.")
    print("HTTP coverage includes continue at Loop.php:4.")
