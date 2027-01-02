"""Check the start and the stop of the BookStack server of the demonstration films, scripts/demo/bench.sh.

The tests start real PHP servers. The instance of the bench is a router that answers GET /status. A php command in
front of PATH skips the data steps (scripts/demo/seed.php and artisan), which need a full BookStack instance and
MySQL, and runs the real PHP for all the other commands.
"""

import os
import shutil
import signal
import socket
import subprocess
import tempfile
import time
from pathlib import Path
from unittest import TestCase, main

ROOT = Path(__file__).resolve().parents[2]
BENCH = ROOT / "scripts/demo/bench.sh"
PHP = shutil.which("php")
ROUTER = "vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"


def free_port():
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        return probe.getsockname()[1]


def running(pid):
    """True when the process exists and is not a zombie."""
    try:
        return Path(f"/proc/{pid}/stat").read_text().rsplit(")", 1)[1].split()[0] != "Z"
    except (FileNotFoundError, ProcessLookupError):
        return False


def processes_with(argument):
    """The PIDs of the running processes that have the argument on their command line."""
    pids = []
    for entry in Path("/proc").iterdir():
        try:
            if entry.name.isdigit() and argument in (entry / "cmdline").read_bytes().split(b"\0") and running(entry.name):
                pids.append(int(entry.name))
        except (FileNotFoundError, ProcessLookupError, PermissionError):
            continue
    return pids


def wait_until(condition, seconds=5):
    deadline = time.monotonic() + seconds
    while not condition() and time.monotonic() < deadline:
        time.sleep(0.1)
    return condition()


class DemoBench(TestCase):
    def setUp(self):
        self.folder = Path(tempfile.mkdtemp(prefix="bsfm-demo-bench-"))
        self.addCleanup(shutil.rmtree, self.folder, ignore_errors=True)
        self.work = self.folder / "work"
        self.router = self.work / "instance" / ROUTER
        self.addCleanup(self.stop_bench_servers)
        tools = self.folder / "bin"
        tools.mkdir()
        (tools / "php").write_text(f'#!/bin/sh\ncase "$1" in */scripts/demo/seed.php | artisan) exit 0 ;; esac\nexec {PHP} "$@"\n')
        (tools / "php").chmod(0o755)
        bookstack = self.folder / "bookstack"
        (bookstack / "vendor").mkdir(parents=True)
        (bookstack / "vendor/autoload.php").write_text("<?php\n")
        self.port = free_port()
        self.environment = {
            **os.environ, "PATH": f"{tools}:{os.environ['PATH']}", "DEMO_BOOKSTACK": str(bookstack),
            "DEMO_PORT": str(self.port), "DB_DATABASE": "bsfm_demo", "DB_USERNAME": "demo", "DB_PASSWORD": "demo",
            "DEMO_START_TIMEOUT": "3", "DEMO_STOP_TIMEOUT": "2",
        }

    def instance(self, status, delay=0):
        """An instance whose GET /status answers with the status code, after the delay in seconds."""
        self.router.parent.mkdir(parents=True)
        (self.work / "instance/public").mkdir()
        self.router.write_text(f"<?php\nsleep({delay});\nhttp_response_code({status});\necho 'status';\n")

    def bench(self, *arguments):
        return subprocess.run(["bash", str(BENCH), *arguments], env=self.environment, capture_output=True, text=True,
                              timeout=60, check=False)

    def servers(self):
        return processes_with(str(self.router).encode())

    def stop_bench_servers(self):
        for pid in self.servers():
            os.kill(pid, signal.SIGCONT)
            os.kill(pid, signal.SIGTERM)

    def other_server(self):
        """A PHP server of another bench."""
        other = self.folder / "other"
        other.mkdir()
        (other / "index.php").write_text("<?php echo 'other';\n")
        server = subprocess.Popen([PHP, "-S", f"127.0.0.1:{free_port()}", "-t", str(other)],
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        self.addCleanup(server.wait)
        self.addCleanup(server.terminate)
        self.assertTrue(wait_until(lambda: b"-S" in Path(f"/proc/{server.pid}/cmdline").read_bytes()))
        return server

    def test_down_sends_no_signal_to_the_server_of_a_stale_pid_file(self):
        server = self.other_server()
        self.work.mkdir(mode=0o700)
        (self.work / "bookstack.pid").write_text(f"{server.pid}\n")
        result = self.bench("down", str(self.work))
        time.sleep(0.5)
        self.assertIsNone(server.poll(), result.stdout + result.stderr)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("is not the BookStack server of", result.stdout)
        self.assertIn("no signal sent", result.stdout)

    def test_up_then_down_stops_the_server_and_its_workers(self):
        self.instance(200)
        result = self.bench("up", str(self.work))
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertGreaterEqual(len(self.servers()), 2)
        result = self.bench("down", str(self.work))
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(self.servers(), [])
        self.assertFalse((self.work / "bookstack.pid").exists())
        self.assertIn("BookStack stopped.", result.stdout)

    def test_up_stops_the_server_when_it_does_not_answer(self):
        self.instance(503)
        result = self.bench("up", str(self.work))
        self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertTrue(wait_until(lambda: self.servers() == [], 3), self.servers())
        self.assertFalse((self.work / "bookstack.pid").exists())
        self.assertIn("did not answer GET /status", result.stderr)

    def test_up_stops_the_server_when_it_answers_after_the_start_timeout(self):
        # The server accepts the connection at once, but answers after the start timeout.
        self.instance(200, delay=10)
        self.environment["DEMO_START_TIMEOUT"] = "1"
        started = time.monotonic()
        result = self.bench("up", str(self.work))
        seconds = time.monotonic() - started
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        # The start timeout, the stop timeout of 2 s, and the time to start the bench.
        self.assertLess(seconds, 4.5, result.stdout + result.stderr)
        self.assertNotIn("GET /status -> 200", result.stdout)
        self.assertIn("did not answer GET /status on 127.0.0.1", result.stderr)
        self.assertTrue(wait_until(lambda: self.servers() == [], 1), self.servers())
        self.assertFalse((self.work / "bookstack.pid").exists())

    def test_down_keeps_the_pid_file_when_the_server_does_not_stop(self):
        self.instance(200)
        self.assertEqual(self.bench("up", str(self.work)).returncode, 0)
        pid = int((self.work / "bookstack.pid").read_text())
        os.kill(pid, signal.SIGSTOP)
        result = self.bench("down", str(self.work))
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertTrue((self.work / "bookstack.pid").exists())
        self.assertIn("did not stop in 2 s", result.stderr)
        os.kill(pid, signal.SIGCONT)
        self.assertTrue(wait_until(lambda: not running(pid)))

    def test_run_stops_the_server_after_a_command_that_fails_and_keeps_the_instance(self):
        self.instance(200)
        self.work.mkdir(exist_ok=True)
        accounts = self.work.resolve() / "accounts.json"
        command = f'curl -fs -o /dev/null "$DEMO_URL/status" && [ "$DEMO_ACCOUNTS" = "{accounts}" ] && exit 3'
        result = self.bench("run", str(self.work), "sh", "-c", command)
        self.assertEqual(result.returncode, 3, result.stdout + result.stderr)
        self.assertEqual(self.servers(), [])
        self.assertFalse((self.work / "bookstack.pid").exists())
        self.assertTrue(self.router.exists())
        self.assertIn("BookStack stopped.", result.stdout)


if __name__ == "__main__":
    main()
