# BluStar Transcribe Connector

Runs on the PBX in Docker. Sends each call recording to BluStar for transcription without the PBX ever talking to the
transcription server directly.

```
FreePBX module (after each recorded call)          transcribe-connector (Docker, this)              Transcription server
┌───────────────────────────────┐   spool    ┌──────────────────────────────────────┐   ┌───────────────────────────┐
│ transcription-upload.sh       │──pending/─▶│ 1. uploadLink (BluStar API)          │   │ api: Service Bus consumer │
│  └ agent lookup + queue job   │            │ 2. PUT recording → accessible/        │   │  └ readLink, download     │
│ Transfer Logs ◀── results/ ───│◀───────────│      Transcripts/Audio/<file>         │   │  └ CommCenter + worker    │
│ Test Connection ◀ heartbeat ──│            │ 3. message → commcenter/transcribequeue│──▶│  └ transcript → blob      │
└───────────────────────────────┘            └──────────────────────────────────────┘   └───────────────────────────┘
```

- The PBX uploads the audio itself, with a one-file link from the BluStar API, so it holds no storage key.
- The message carries the blob path, file name, PBX id and the agent who answered (ext, name, queue).
- Failures retry with backoff (30s doubling, capped at 30 min) for `MAX_ATTEMPTS` (20) tries, then the job moves
  to `failed/` and shows as an error in the module's Transfer Logs. Nothing is lost while the internet is down.

## Install on a PBX

1. Install or upgrade the **BluStar Transcription** FreePBX module (1.1.0+). In **Admin → BluStar Transcription**,
   set **Delivery** to **Connector (Service Bus)** and save. The module creates `/var/spool/asterisk/blustar-transcribe`.
2. Copy `docker-compose.yml` and `.env.example` to the PBX (e.g. `/opt/blustar-transcribe-connector/`),
   rename `.env.example` to `.env` and fill it in.
3. `docker compose pull && docker compose up -d`
4. Back in the module, click **Test Connection**. It reads the connector's heartbeat.

If FreePBX records somewhere other than `/var/spool/asterisk/monitor`, change both the volume in
`docker-compose.yml` and `RECORDINGS_PATH` in `.env` to that path.

## Build and push

```bash
./build.sh            # collabetive-1.tail90e289.ts.net:5000/blustar-transcribe-connector:latest
./build.sh 1.0.0      # a specific tag
```

## Tests

```bash
pip install -r requirements-dev.txt
PYTHONPATH=src pytest tests
```
