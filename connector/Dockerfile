FROM python:3.12-slim

WORKDIR /app

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

COPY src/ src/

ENV PYTHONPATH=/app/src \
    PYTHONUNBUFFERED=1

# Healthy while the spool heartbeat is fresh (the loop rewrites it every few seconds)
HEALTHCHECK --interval=30s --timeout=5s --retries=3 \
  CMD python -c "import os,sys,time; p=os.environ.get('SPOOL_PATH','/spool')+'/heartbeat.json'; sys.exit(0 if time.time()-os.path.getmtime(p) < 120 else 1)"

CMD ["python", "-m", "transcribe_connector.main"]
