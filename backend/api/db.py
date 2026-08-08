import sqlite3
import threading

from .settings import JOBS_DB_PATH, JOBS_LOGS_DIR

_lock = threading.Lock()
_conn: sqlite3.Connection | None = None

SCHEMA = """
CREATE TABLE IF NOT EXISTS jobs (
    id TEXT PRIMARY KEY,
    status TEXT NOT NULL,
    url TEXT NOT NULL,
    options_json TEXT NOT NULL,
    argv_redacted_json TEXT,
    created_at TEXT NOT NULL,
    started_at TEXT,
    finished_at TEXT,
    exit_code INTEGER,
    error_message TEXT,
    output_paths_json TEXT
);
"""


def _ensure_column(conn: sqlite3.Connection, table: str, column: str, ddl: str) -> None:
    cols = {row["name"] for row in conn.execute(f"PRAGMA table_info({table})")}
    if column not in cols:
        conn.execute(f"ALTER TABLE {table} ADD COLUMN {ddl}")


def get_conn() -> sqlite3.Connection:
    global _conn
    if _conn is None:
        JOBS_DB_PATH.parent.mkdir(parents=True, exist_ok=True)
        JOBS_LOGS_DIR.mkdir(parents=True, exist_ok=True)
        _conn = sqlite3.connect(str(JOBS_DB_PATH), check_same_thread=False)
        _conn.row_factory = sqlite3.Row
        _conn.execute("PRAGMA journal_mode=WAL")
        _conn.execute("PRAGMA foreign_keys=ON")
        with _lock:
            _conn.executescript(SCHEMA)
            # Migraciones aditivas idempotentes (soporte multi-proveedor).
            _ensure_column(
                _conn, "jobs", "provider", "provider TEXT NOT NULL DEFAULT 'mangadex'"
            )
            _ensure_column(_conn, "jobs", "argv_json", "argv_json TEXT")
            _conn.commit()
    return _conn


def log_path_for(job_id: str):
    return JOBS_LOGS_DIR / f"{job_id}.log"
