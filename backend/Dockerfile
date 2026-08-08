FROM python:3.12-slim-bookworm

WORKDIR /app

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

COPY api/ /app/api/

ENV MANGA_CONFIG_DIR=/config \
    MANGA_OUT_DIR=/manga-out \
    SUWAYOMI_BASE_URL=http://suwayomi:4567 \
    PYTHONUNBUFFERED=1

EXPOSE 8000

CMD ["uvicorn", "api.main:app", "--host", "0.0.0.0", "--port", "8000"]
