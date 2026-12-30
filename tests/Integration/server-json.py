"""Check the MCP Registry entry against the pinned schema and the manual setup rules."""

import hashlib
import json
from pathlib import Path
from unittest import TestCase, main

import jsonschema

ROOT = Path(__file__).resolve().parents[2]
SCHEMA_URL = "https://static.modelcontextprotocol.io/schemas/2025-12-11/server.schema.json"
SCHEMA_SHA256 = "3fba09590c99f61735d234822279f4223fab9e300c0a81e81c91ab62a4114de0"
REPOSITORY = "https://github.com/benforge/bookstack-full-mcp"


class RegistryEntry(TestCase):
    def setUp(self):
        path = ROOT / "server.json"
        self.assertTrue(path.is_file(), "Missing server.json")
        self.server = json.loads(path.read_text(encoding="utf-8"))

    def test_pinned_schema(self):
        schema = (ROOT / "tests/Fixtures/server-2025-12-11.schema.json").read_bytes()
        self.assertEqual(hashlib.sha256(schema).hexdigest(), SCHEMA_SHA256)
        jsonschema.validate(self.server, json.loads(schema))
        self.assertEqual(self.server["$schema"], SCHEMA_URL)

    def test_manual_installation(self):
        self.assertEqual(self.server["name"], "io.github.benforge/bookstack-full-mcp")
        self.assertEqual(self.server["repository"]["source"], "github")
        self.assertEqual(self.server["repository"]["url"], REPOSITORY)
        self.assertEqual(self.server["websiteUrl"], f"{REPOSITORY}/blob/main/docs/guide/install.md#install-the-zip")
        self.assertNotIn("packages", self.server)
        self.assertNotIn("remotes", self.server)

    def test_compact_size_in_bytes(self):
        compact = json.dumps(self.server, ensure_ascii=False, separators=(",", ":"))
        self.assertLessEqual(len(compact.encode("utf-8")), 131_072)


if __name__ == "__main__":
    main()
