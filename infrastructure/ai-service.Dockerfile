# syntax=docker/dockerfile:1
# Python AI service (FastAPI). Internal only: docker-compose.yml publishes no port for it.
# Build context: the repository root.

FROM python:3.12-slim-bookworm

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1

WORKDIR /app

COPY ai-service/requirements.txt ./
RUN pip install -r requirements.txt

COPY ai-service/app ./app
COPY ai-service/data ./data

# Run as an ordinary user: the service only reads its own files.
RUN useradd --system --uid 10001 --no-create-home hiresense
USER hiresense

EXPOSE 8001
CMD ["uvicorn", "app.main:app", "--host", "0.0.0.0", "--port", "8001", "--workers", "2", "--no-server-header"]
