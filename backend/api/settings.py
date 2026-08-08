import os
from pathlib import Path

CONFIG_DIR = Path(os.environ.get("MANGA_CONFIG_DIR", "/config"))
MANGA_OUT_DIR = os.environ.get("MANGA_OUT_DIR", "/manga-out")

JOBS_DB_PATH = CONFIG_DIR / "jobs.db"
JOBS_LOGS_DIR = CONFIG_DIR / "job-logs"

SUWAYOMI_BASE_URL = os.environ.get("SUWAYOMI_BASE_URL", "http://suwayomi:4567")

MANGADEX_API = os.environ.get("MANGADEX_API", "https://api.mangadex.org")
MANGADEX_UPLOADS = os.environ.get("MANGADEX_UPLOADS", "https://uploads.mangadex.org")

# Respaldo de portadas por tomo cuando MangaDex no las tiene: se busca por el
# ISBN que Wikipedia publica de cada tankōbon (ver `volume_covers`).
OPENLIBRARY_COVERS = os.environ.get("OPENLIBRARY_COVERS", "https://covers.openlibrary.org")

# La API de MediaWiki rechaza con 403 las peticiones sin User-Agent
# descriptivo (política de Wikimedia), así que no es opcional.
WIKIPEDIA_API = os.environ.get("WIKIPEDIA_API", "https://en.wikipedia.org/w/api.php")
HTTP_USER_AGENT = os.environ.get(
    "HTTP_USER_AGENT",
    "tomizer/1.0 (self-hosted manga volume bundler; uso personal, sin scraping masivo)",
)
