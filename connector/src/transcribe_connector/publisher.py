# publisher.py
"""Send "recording ready" messages to the transcription server's Service Bus queue."""

import json
import logging

from azure.servicebus import ServiceBusClient, ServiceBusMessage

logger = logging.getLogger(__name__)


class Publisher:
    def __init__(self, connection_string: str, queue: str):
        self._conn = connection_string
        self._queue = queue
        self._client = None
        self._sender = None

    def send(self, body: dict, message_id: str) -> None:
        try:
            self._ensure_sender().send_messages(
                ServiceBusMessage(
                    json.dumps(body),
                    message_id=message_id[:128],
                    content_type="application/json",
                    subject="recording",
                )
            )
        except Exception:
            # Drop the link so the next attempt reconnects from scratch
            self.close()
            raise

    def _ensure_sender(self):
        if self._sender is None:
            self._client = ServiceBusClient.from_connection_string(self._conn)
            self._sender = self._client.get_queue_sender(queue_name=self._queue)
            logger.info("service bus sender open on queue %s", self._queue)
        return self._sender

    def close(self) -> None:
        for obj in (self._sender, self._client):
            try:
                if obj is not None:
                    obj.close()
            except Exception:
                pass
        self._sender = None
        self._client = None
