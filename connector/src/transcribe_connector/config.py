# config.py

from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    model_config = SettingsConfigDict(env_file=".env", extra="ignore")

    # Azure Service Bus (the queue's Send policy, pbx-send)
    servicebus_connection_string: str
    servicebus_queue: str = "transcribequeue"

    # BluStar API: one-file upload links into accessible/Transcripts/
    # Key from Nova: SysAdmin > Integrations, "Call Transcription"
    blustar_api_url: str = "https://api.blustarsystem.com"
    transcribe_integration_key: str
    blob_folder: str = "Transcripts/Audio"

    # Which PBX this is; travels with every message for the transcription server's logs
    pbx_id: str
    # CommCenter tenant for this PBX's calls: its client_key (e.g. 100 for Adams).
    # Blank = the transcription server's COMM_CENTER_TENANT_ID.
    commcenter_tenant_id: str = ""

    # Spool shared with the FreePBX module (bind mount of /var/spool/asterisk/blustar-transcribe)
    spool_path: str = "/spool"
    # Recordings may only be read from under here (bind-mounted read-only at the same path as on the host)
    recordings_path: str = "/var/spool/asterisk/monitor"

    poll_seconds: float = 5.0
    # Retry with backoff (30s doubling, capped at 30 min); after this many tries a job goes to failed/
    max_attempts: int = 20
    upload_timeout_seconds: float = 1800.0
