# spool.py
"""The job spool shared with the FreePBX module.

    <spool>/pending/<recording>.json   written by the module after each recorded call
    <spool>/results/<recording>.json   outcome, imported into the module's Transfer Logs
    <spool>/failed/<recording>.json    jobs that ran out of attempts (kept for inspection)
    <spool>/heartbeat.json             rewritten every poll; the module's Test Connection reads it

A job is uploaded to blob storage, then announced on Service Bus, then removed.
Each step is idempotent (the blob is overwritten, the transcription server
dedupes on file name), so a crash between steps only repeats work.
"""

import json
import logging
import os
import time
from dataclasses import dataclass, field
from datetime import datetime, timezone
from typing import Protocol

logger = logging.getLogger(__name__)

BACKOFF_BASE_SECONDS = 30
BACKOFF_MAX_SECONDS = 30 * 60


class Uploader(Protocol):
    def upload(self, local_path: str, blob_path: str) -> None: ...


class Sender(Protocol):
    def send(self, body: dict, message_id: str) -> None: ...


class PermanentError(Exception):
    """The job can never succeed; do not retry it."""


def utcnow() -> str:
    return datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def backoff_seconds(attempts: int) -> float:
    return min(BACKOFF_BASE_SECONDS * (2 ** max(attempts - 1, 0)), BACKOFF_MAX_SECONDS)


def write_json_atomic(path: str, data: dict) -> None:
    tmp = os.path.join(os.path.dirname(path), "." + os.path.basename(path) + ".tmp")
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(data, f)
    os.chmod(tmp, 0o644)
    os.replace(tmp, path)


@dataclass
class Status:
    pending: int = 0
    last_sent_at: str = ""
    last_error: str = ""
    sent: int = 0
    failed: int = 0
    started_at: str = field(default_factory=utcnow)


class Spool:
    def __init__(self, root: str, recordings_root: str, blob_folder: str, pbx_id: str,
                 uploader: Uploader, sender: Sender, max_attempts: int, tenant_id: str = ""):
        self.root = root
        self.pending_dir = os.path.join(root, "pending")
        self.results_dir = os.path.join(root, "results")
        self.failed_dir = os.path.join(root, "failed")
        self.recordings_root = os.path.realpath(recordings_root)
        self.blob_folder = blob_folder.strip("/")
        self.pbx_id = pbx_id
        self.tenant_id = tenant_id
        self.uploader = uploader
        self.sender = sender
        self.max_attempts = max_attempts
        self.status = Status()
        for d in (self.pending_dir, self.results_dir, self.failed_dir):
            os.makedirs(d, exist_ok=True)

    # ── one poll ──

    def run_once(self, now: float | None = None) -> None:
        now = time.time() if now is None else now
        jobs = self._pending_jobs()
        self.status.pending = len(jobs)
        for path in jobs:
            self._process(path, now)
        self.status.pending = len(self._pending_jobs())
        self.write_heartbeat()

    def _pending_jobs(self) -> list[str]:
        try:
            names = [n for n in os.listdir(self.pending_dir) if n.endswith(".json") and not n.startswith(".")]
        except FileNotFoundError:
            return []
        paths = [os.path.join(self.pending_dir, n) for n in names]
        return sorted(paths, key=lambda p: os.path.getmtime(p) if os.path.exists(p) else 0)

    def _process(self, path: str, now: float) -> None:
        try:
            with open(path, encoding="utf-8") as f:
                job = json.load(f)
        except FileNotFoundError:
            return
        except (OSError, ValueError) as e:
            self._fail(path, {"fileName": os.path.basename(path)[:-5]}, f"unreadable job file: {e}")
            return

        if job.get("nextAttemptAt", 0) > now:
            return

        try:
            self._deliver(path, job)
        except PermanentError as e:
            self._fail(path, job, str(e))
        except Exception as e:
            job["attempts"] = job.get("attempts", 0) + 1
            job["lastError"] = f"{type(e).__name__}: {e}"[:1000]
            self.status.last_error = f"{job.get('fileName')}: {job['lastError']}"
            if job["attempts"] >= self.max_attempts:
                self._fail(path, job, f"gave up after {job['attempts']} attempts: {job['lastError']}")
                return
            delay = backoff_seconds(job["attempts"])
            job["nextAttemptAt"] = now + delay
            logger.warning("%s: attempt %d failed, retrying in %ds: %s",
                           job.get("fileName"), job["attempts"], delay, job["lastError"])
            write_json_atomic(path, job)

    def _deliver(self, path: str, job: dict) -> None:
        file_name = job.get("fileName") or ""
        if not file_name or file_name != os.path.basename(file_name) or file_name.startswith("."):
            raise PermanentError(f"bad fileName {file_name!r}")

        recording = os.path.realpath(job.get("recordingPath") or "")
        if not recording.startswith(self.recordings_root + os.sep):
            raise PermanentError(f"recording {job.get('recordingPath')!r} is outside {self.recordings_root}")

        blob_path = f"{self.blob_folder}/{file_name}"

        if not job.get("uploaded"):
            if not os.path.isfile(recording):
                raise PermanentError(f"recording not found: {recording}")
            self.uploader.upload(recording, blob_path)
            job["uploaded"] = True
            job["blobPath"] = blob_path
            write_json_atomic(path, job)  # a later retry skips straight to the send

        self.sender.send(
            {
                "version": 1,
                "fileName": file_name,
                "blobPath": blob_path,
                "pbxId": self.pbx_id,
                "tenantId": self.tenant_id,
                "agentExt": job.get("agentExt", ""),
                "agentName": job.get("agentName", ""),
                "queue": job.get("queue", ""),
                "recordedAtUtc": job.get("queuedAt", ""),
                "sizeBytes": job.get("sizeBytes", 0),
            },
            message_id=f"{self.pbx_id}:{file_name}",
        )

        self._result(file_name, "success", "")
        os.remove(path)
        self.status.sent += 1
        self.status.last_sent_at = utcnow()
        self.status.last_error = ""
        logger.info("sent %s (%s)", file_name, blob_path)

    def _fail(self, path: str, job: dict, error: str) -> None:
        file_name = job.get("fileName") or os.path.basename(path)[:-5]
        logger.error("%s: failed permanently: %s", file_name, error)
        job["lastError"] = error
        job["failedAt"] = utcnow()
        write_json_atomic(os.path.join(self.failed_dir, os.path.basename(path)), job)
        os.remove(path)
        self._result(file_name, "error", error)
        self.status.failed += 1
        self.status.last_error = f"{file_name}: {error}"

    def _result(self, file_name: str, status: str, error: str) -> None:
        safe = os.path.basename(file_name) or "unknown"
        write_json_atomic(
            os.path.join(self.results_dir, f"{safe}.json"),
            {"fileName": file_name, "status": status, "error": error, "at": utcnow()},
        )

    def write_heartbeat(self, healthy: bool = True) -> None:
        s = self.status
        write_json_atomic(
            os.path.join(self.root, "heartbeat.json"),
            {
                "pbxId": self.pbx_id,
                "healthy": healthy,
                "pending": s.pending,
                "sent": s.sent,
                "failed": s.failed,
                "lastSentAt": s.last_sent_at,
                "lastError": s.last_error,
                "startedAt": s.started_at,
                "updatedAt": utcnow(),
            },
        )
