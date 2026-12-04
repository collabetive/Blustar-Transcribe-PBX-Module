# blob.py
"""Upload a recording to blob storage through a one-file link from the BluStar API.

The PBX never holds a storage key: it asks POST /integrations/transcribe/v1/uploadLink
for a short-lived create+write link to exactly one blob, then PUTs the file to it.
"""

import logging
import os
from urllib.parse import urlsplit, urlunsplit

import httpx

logger = logging.getLogger(__name__)


class BlobUploader:
    def __init__(self, api_url: str, integration_key: str, upload_timeout: float):
        self._api = api_url.rstrip("/")
        self._key = integration_key
        self._client = httpx.Client(timeout=httpx.Timeout(30.0))
        self._upload_timeout = httpx.Timeout(30.0, read=upload_timeout, write=upload_timeout)

    def close(self) -> None:
        self._client.close()

    def upload(self, local_path: str, blob_path: str) -> None:
        url = self._upload_link(blob_path)
        size = os.path.getsize(local_path)
        with open(local_path, "rb") as f:
            try:
                resp = self._client.put(
                    url,
                    content=f,
                    headers={
                        "x-ms-blob-type": "BlockBlob",
                        "Content-Type": content_type_for(blob_path),
                        "Content-Length": str(size),
                    },
                    timeout=self._upload_timeout,
                )
            except httpx.HTTPError as e:
                # The exception text can carry the URL, whose SAS is a credential
                raise RuntimeError(f"PUT {blob_path} failed: {type(e).__name__}: {redact(str(e))}") from None
        if resp.status_code != 201:
            raise RuntimeError(f"PUT {blob_path} returned {resp.status_code}: {resp.text[:300]}")
        logger.info("uploaded %s (%d bytes)", blob_path, size)

    def _upload_link(self, blob_path: str) -> str:
        resp = self._client.post(
            f"{self._api}/integrations/transcribe/v1/uploadLink",
            json={"path": blob_path},
            headers={"X-Api-Key": self._key},
        )
        if resp.status_code != 200:
            raise RuntimeError(f"uploadLink returned {resp.status_code}: {resp.text[:300]}")
        url = resp.json().get("url")
        if not url:
            raise RuntimeError("uploadLink response has no url")
        return url


def content_type_for(path: str) -> str:
    lower = path.lower()
    if lower.endswith(".wav"):
        return "audio/wav"
    if lower.endswith(".mp3"):
        return "audio/mpeg"
    if lower.endswith(".gsm"):
        return "audio/gsm"
    return "application/octet-stream"


def redact(text: str) -> str:
    """Drop query strings (SAS tokens) from any URL in text."""
    out = []
    for word in text.split():
        if word.startswith(("http://", "https://")) and "?" in word:
            p = urlsplit(word)
            word = urlunsplit((p.scheme, p.netloc, p.path, "", ""))
        out.append(word)
    return " ".join(out)
