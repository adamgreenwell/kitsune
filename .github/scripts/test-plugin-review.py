"""Exercise the manual workflow's inspection step without credentials or a submission."""

import hashlib
import json
import os
import subprocess
import tempfile
import unittest
from io import BytesIO
from pathlib import Path
from zipfile import ZipFile


def digest(data):
    return hashlib.sha256(data).hexdigest()


class PluginReview(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.work = Path(folder.name) / "plugin-review"
        self.work.mkdir()
        self.reports = self.work / "reports"
        example = Path("packages/plugin-sdk/examples/scope-notes")
        tracked = subprocess.check_output(["git", "ls-files", "-z", "--", example])
        paths = [Path(os.fsdecode(name)) for name in tracked.split(b"\0") if name]
        self.files = {path.relative_to(example).as_posix(): path.read_bytes() for path in paths}

    def inspect(self, expected, mismatch=None):
        package = BytesIO()
        with ZipFile(package, "w") as archive:
            for path, data in self.files.items():
                archive.writestr("example/" + path, data)
        artifact = self.work / "submission.zip"
        with ZipFile(artifact, "w") as archive:
            archive.writestr("distribution.zip", package.getvalue())

        outer = digest(artifact.read_bytes())
        inner = digest(package.getvalue())
        metadata = {"id": 12, "digest": "sha256:" + outer, "workflow_run": {"id": 34}}
        (self.work / "artifact.json").write_text(json.dumps(metadata))
        env = dict(os.environ, RUNNER_TEMP=str(self.work.parent), PACKAGE_VERSION="v0.0.1",
                   ARTIFACT_SHA256=outer, DISTRIBUTION_SHA256=inner)
        if mismatch:
            env[mismatch] = "0" * 64
        result = subprocess.run(["bash", ".github/scripts/inspect-plugin.sh"], env=env,
                                capture_output=True, text=True)
        self.assertEqual(result.returncode, expected, result.stderr)
        if mismatch:
            self.assertIn("differ from the expected digest", result.stderr)
            self.assertFalse((self.work / "package").exists())
            self.assertFalse(self.reports.exists())
            return

        def report(name):
            return json.loads((self.reports / name).read_text())

        self.assertEqual(report("provenance.json"), {
            "artifact_id": metadata["id"], "artifact_digest": metadata["digest"],
            "workflow_run": metadata["workflow_run"], "distribution_digest": "sha256:" + inner,
            "version_declared_by_operator": env["PACKAGE_VERSION"],
        })
        receipt = report("package.json")
        self.assertEqual(receipt["files"], {name: digest(data) for name, data in self.files.items()})
        self.assertEqual(receipt["package"]["version"], env["PACKAGE_VERSION"])
        self.assertEqual(report("scanner-exit-status.txt"), expected)
        return report("source.json")

    def test_example(self):
        report = self.inspect(0)
        self.assertGreater(report["files"], 0)
        self.assertEqual(report["issues"], [])
        self.assertEqual(report["review"], [])

    def test_manifest_must_include_the_shared_template_scope(self):
        manifest = json.loads(self.files["composer.json"])
        manifest["extra"]["kitsune"]["scoping"] = ["site"]
        self.files["composer.json"] = json.dumps(manifest).encode()
        report = self.inspect(1)
        self.assertIn(("src/NoteTemplate.php", "model-scope-outside-manifest"),
                      [(issue["file"], issue["rule"]) for issue in report["issues"]])

    def test_missing_enforcement(self):
        path = "src/Note.php"
        self.files[path] = self.files[path].replace(b"use EnforcesScope;", b"")
        report = self.inspect(1)
        self.assertIn("missing-model-enforcement", [issue["rule"] for issue in report["issues"]])

    def test_strict_review(self):
        self.files["src/Query.php"] = b"<?php Illuminate\\Support\\Facades\\DB::table('notes')->count();"
        report = self.inspect(3)
        self.assertIn("review-query-boundary", [issue["rule"] for issue in report["review"]])

    def test_transport_digest(self):
        self.inspect(2, "ARTIFACT_SHA256")

    def test_package_digest(self):
        self.inspect(2, "DISTRIBUTION_SHA256")


if __name__ == "__main__":
    unittest.main()
