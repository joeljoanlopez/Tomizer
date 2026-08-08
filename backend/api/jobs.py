import json
import uuid
from datetime import datetime, timezone

from .db import get_conn, _lock

STATUS_QUEUED = "queued"
STATUS_RUNNING = "running"
STATUS_SUCCESS = "success"
STATUS_FAILED = "failed"
STATUS_CANCELLED = "cancelled"

TERMINAL_STATUSES = {STATUS_SUCCESS, STATUS_FAILED, STATUS_CANCELLED}

# Qué hace el job. Se guarda en la columna `provider`, que es la que ya
# existía; `bundle` es el valor histórico y por eso es el que asume el worker
# cuando encuentra un job sin tipo reconocible.
JOB_BUNDLE = "bundle"
JOB_COVERS = "covers"


def _now() -> str:
    return datetime.now(timezone.utc).isoformat()


def new_job_id() -> str:
    return uuid.uuid4().hex


def row_to_dict(row) -> dict:
    d = dict(row)
    for key in ("options_json", "argv_redacted_json", "output_paths_json", "argv_json"):
        if d.get(key):
            d[key.removesuffix("_json")] = json.loads(d[key])
        else:
            d[key.removesuffix("_json")] = None
        del d[key]
    return d


def create_job(provider: str, url: str, options: dict, argv: list[str]) -> dict:
    conn = get_conn()
    job_id = new_job_id()
    with _lock:
        conn.execute(
            """INSERT INTO jobs (id, status, provider, url, options_json, argv_json, created_at)
               VALUES (?, ?, ?, ?, ?, ?, ?)""",
            (job_id, STATUS_QUEUED, provider, url, json.dumps(options), json.dumps(argv), _now()),
        )
        conn.commit()
    return get_job(job_id)


def get_job(job_id: str) -> dict | None:
    conn = get_conn()
    row = conn.execute("SELECT * FROM jobs WHERE id = ?", (job_id,)).fetchone()
    return row_to_dict(row) if row else None


def list_jobs(limit: int = 100) -> list[dict]:
    conn = get_conn()
    rows = conn.execute(
        "SELECT * FROM jobs ORDER BY created_at DESC LIMIT ?", (limit,)
    ).fetchall()
    return [row_to_dict(r) for r in rows]


def fetch_next_queued() -> dict | None:
    conn = get_conn()
    row = conn.execute(
        "SELECT * FROM jobs WHERE status = ? ORDER BY created_at ASC LIMIT 1",
        (STATUS_QUEUED,),
    ).fetchone()
    return row_to_dict(row) if row else None


def update_job(job_id: str, **fields) -> None:
    if not fields:
        return
    conn = get_conn()
    columns = []
    values = []
    for key, value in fields.items():
        if key in ("argv_redacted", "output_paths"):
            columns.append(f"{key}_json = ?")
            values.append(json.dumps(value) if value is not None else None)
        else:
            columns.append(f"{key} = ?")
            values.append(value)
    values.append(job_id)
    with _lock:
        conn.execute(f"UPDATE jobs SET {', '.join(columns)} WHERE id = ?", values)
        conn.commit()


def mark_started(job_id: str, argv_redacted: list[str]) -> None:
    update_job(
        job_id,
        status=STATUS_RUNNING,
        started_at=_now(),
        argv_redacted=argv_redacted,
    )


def mark_finished(
    job_id: str, status: str, exit_code: int | None, error_message: str | None = None
) -> None:
    update_job(
        job_id,
        status=status,
        finished_at=_now(),
        exit_code=exit_code,
        error_message=error_message,
    )


def reconcile_interrupted_jobs() -> int:
    """Marca como `failed` cualquier job que quedara `running` tras un reinicio."""
    conn = get_conn()
    with _lock:
        cur = conn.execute(
            """UPDATE jobs SET status = ?, finished_at = ?, error_message = ?
               WHERE status = ?""",
            (
                STATUS_FAILED,
                _now(),
                "Interrumpido por reinicio del servidor",
                STATUS_RUNNING,
            ),
        )
        conn.commit()
        return cur.rowcount
