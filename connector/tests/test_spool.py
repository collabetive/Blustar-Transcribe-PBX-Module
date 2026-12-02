import json
import os

import pytest

from transcribe_connector.blob import redact
from transcribe_connector.spool import Spool, backoff_seconds


class FakeUploader:
    def __init__(self, fail=None):
        self.calls = []
        self.fail = fail

    def upload(self, local_path, blob_path):
        if self.fail:
            raise self.fail
        self.calls.append((local_path, blob_path))


class FakeSender:
    def __init__(self, fail=None):
        self.calls = []
        self.fail = fail

    def send(self, body, message_id):
        if self.fail:
            raise self.fail
        self.calls.append((body, message_id))


@pytest.fixture
def env(tmp_path):
    rec_root = tmp_path / "monitor"
    (rec_root / "2026" / "12" / "02").mkdir(parents=True)
    spool_root = tmp_path / "spool"
    return rec_root, spool_root


def make_spool(env, uploader=None, sender=None, max_attempts=3):
    rec_root, spool_root = env
    return Spool(str(spool_root), str(rec_root), "Transcripts/Audio", "pbx-test",
                 uploader or FakeUploader(), sender or FakeSender(), max_attempts, tenant_id="100")


def add_job(env, name="q5000-5551234-20261202-101500-1700000000.123.wav", **extra):
    rec_root, spool_root = env
    rec = rec_root / "2026" / "12" / "02" / name
    rec.write_bytes(b"RIFF")
    job = {"version": 1, "recordingPath": str(rec), "fileName": name, "agentExt": "201",
           "agentName": "Pat", "queue": "5000", "sizeBytes": 4, "queuedAt": "2026-12-02T10:15:00Z"}
    job.update(extra)
    (spool_root / "pending").mkdir(parents=True, exist_ok=True)
    (spool_root / "pending" / f"{name}.json").write_text(json.dumps(job))
    return name


def read_result(env, name):
    return json.loads((env[1] / "results" / f"{name}.json").read_text())


def test_success_uploads_then_sends_then_clears(env):
    up, tx = FakeUploader(), FakeSender()
    spool = make_spool(env, up, tx)
    name = add_job(env)

    spool.run_once()

    assert up.calls[0][1] == f"Transcripts/Audio/{name}"
    body, mid = tx.calls[0]
    assert body["fileName"] == name and body["blobPath"] == f"Transcripts/Audio/{name}"
    assert body["agentExt"] == "201" and body["pbxId"] == "pbx-test" and body["tenantId"] == "100"
    assert mid == f"pbx-test:{name}"
    assert not (env[1] / "pending" / f"{name}.json").exists()
    assert read_result(env, name)["status"] == "success"
    hb = json.loads((env[1] / "heartbeat.json").read_text())
    assert hb["pending"] == 0 and hb["sent"] == 1


def test_send_failure_keeps_job_and_skips_reupload(env):
    up, tx = FakeUploader(), FakeSender(fail=ConnectionError("bus down"))
    spool = make_spool(env, up, tx)
    name = add_job(env)

    spool.run_once(now=1000)

    job = json.loads((env[1] / "pending" / f"{name}.json").read_text())
    assert job["uploaded"] is True and job["attempts"] == 1
    assert job["nextAttemptAt"] == 1000 + backoff_seconds(1)

    # Not due yet: nothing happens
    tx.fail = None
    spool.run_once(now=1001)
    assert tx.calls == []

    # Due: sends without uploading again
    spool.run_once(now=1000 + backoff_seconds(1))
    assert len(up.calls) == 1 and len(tx.calls) == 1
    assert read_result(env, name)["status"] == "success"


def test_gives_up_after_max_attempts(env):
    spool = make_spool(env, FakeUploader(fail=RuntimeError("uploadLink returned 503")), max_attempts=2)
    name = add_job(env)

    spool.run_once(now=0)
    spool.run_once(now=10_000)

    assert not (env[1] / "pending" / f"{name}.json").exists()
    assert (env[1] / "failed" / f"{name}.json").exists()
    res = read_result(env, name)
    assert res["status"] == "error" and "503" in res["error"]


def test_missing_recording_fails_immediately(env):
    spool = make_spool(env)
    name = add_job(env)
    os.remove(env[0] / "2026" / "12" / "02" / name)

    spool.run_once()

    assert read_result(env, name)["status"] == "error"
    assert (env[1] / "failed" / f"{name}.json").exists()


def test_recording_outside_monitor_dir_is_refused(env, tmp_path):
    up = FakeUploader()
    spool = make_spool(env, up)
    secret = tmp_path / "secret.wav"
    secret.write_bytes(b"x")
    name = add_job(env, recordingPath=str(secret))

    spool.run_once()

    assert up.calls == []
    assert "outside" in read_result(env, name)["error"]


def test_temp_files_are_ignored(env):
    spool = make_spool(env)
    (env[1] / "pending").mkdir(parents=True, exist_ok=True)
    (env[1] / "pending" / ".x.wav.json.tmp").write_text("{")
    spool.run_once()
    assert list((env[1] / "results").iterdir()) == []


def test_backoff_caps_at_30_minutes():
    assert backoff_seconds(1) == 30
    assert backoff_seconds(2) == 60
    assert backoff_seconds(50) == 1800


def test_redact_strips_sas():
    msg = "error for url https://acct.blob.core.windows.net/accessible/x.wav?sig=SECRET&se=1 boom"
    assert "SECRET" not in redact(msg)
    assert "https://acct.blob.core.windows.net/accessible/x.wav" in redact(msg)
