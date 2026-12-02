# main.py

import logging
import signal
import threading

from transcribe_connector.blob import BlobUploader
from transcribe_connector.config import Settings
from transcribe_connector.publisher import Publisher
from transcribe_connector.spool import Spool

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(name)s: %(message)s",
)
logging.getLogger("azure").setLevel(logging.WARNING)
logging.getLogger("httpx").setLevel(logging.WARNING)
logger = logging.getLogger(__name__)


def main() -> None:
    settings = Settings()

    uploader = BlobUploader(settings.blustar_api_url, settings.transcribe_integration_key,
                            settings.upload_timeout_seconds)
    publisher = Publisher(settings.servicebus_connection_string, settings.servicebus_queue)
    spool = Spool(
        root=settings.spool_path,
        recordings_root=settings.recordings_path,
        blob_folder=settings.blob_folder,
        pbx_id=settings.pbx_id,
        uploader=uploader,
        sender=publisher,
        max_attempts=settings.max_attempts,
        tenant_id=settings.commcenter_tenant_id,
    )

    stop = threading.Event()

    def handle_signal(signum, _frame):
        logger.info("Shutdown signal %d received", signum)
        stop.set()

    signal.signal(signal.SIGTERM, handle_signal)
    signal.signal(signal.SIGINT, handle_signal)

    logger.info("transcribe connector started: pbx=%s queue=%s spool=%s",
                settings.pbx_id, settings.servicebus_queue, settings.spool_path)

    while not stop.is_set():
        try:
            spool.run_once()
        except Exception:
            logger.exception("poll failed")
            spool.status.last_error = "poll failed, see container logs"
            try:
                spool.write_heartbeat(healthy=False)
            except Exception:
                pass
        stop.wait(settings.poll_seconds)

    publisher.close()
    uploader.close()
    logger.info("Shutdown complete")


if __name__ == "__main__":
    main()
