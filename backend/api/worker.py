import asyncio
import logging

from . import jobs, volume_bundler, ws
from .db import log_path_for

log = logging.getLogger("worker")

POLL_INTERVAL_SECONDS = 2


async def run_job(job: dict) -> None:
    job_id = job["id"]
    options = job["options"] or {}

    jobs.mark_started(job_id, argv_redacted=[])
    ws.broadcast(job_id, {"type": "status", "status": jobs.STATUS_RUNNING})

    log_path = log_path_for(job_id)
    log_path.parent.mkdir(parents=True, exist_ok=True)

    with open(log_path, "a", buffering=1) as log_file:

        def emit(line: str) -> None:
            log_file.write(line + "\n")
            ws.broadcast(job_id, {"type": "log", "line": line})

        common = {
            "mangadex_id": options.get("mangadex_id"),
            "language": options.get("language") or "en",
            "map_source": options.get("map_source"),
            "map_ref": options.get("map_ref"),
            "list_index": options.get("list_index"),
            "log": emit,
        }

        try:
            if job.get("provider") == jobs.JOB_COVERS:
                result = await volume_bundler.refresh_volume_covers(options["manga_id"], **common)
            else:
                volume_map = {
                    vol: set(chs) for vol, chs in (options.get("volume_map") or {}).items()
                }
                result = await volume_bundler.bundle_manga_volumes(
                    options["manga_id"],
                    volume_map,
                    exact_match=bool(options.get("exact_match")),
                    **common,
                )
        except Exception as e:
            emit(f"ERROR: {e}")
            jobs.mark_finished(job_id, jobs.STATUS_FAILED, None, str(e))
            ws.broadcast(job_id, {"type": "status", "status": jobs.STATUS_FAILED})
            return

        outputs = [v["output"] for v in result["volumes"] if v.get("output")]
        if job.get("provider") == jobs.JOB_COVERS:
            updated = sum(1 for v in result["volumes"] if v.get("status") == "ok")
            emit(f"Listo: {updated} de {len(result['volumes'])} volumen(es) con portada nueva.")
        else:
            emit(f"Listo: {len(outputs)} volumen(es) generado(s).")
        jobs.update_job(job_id, output_paths=outputs)
        jobs.mark_finished(job_id, jobs.STATUS_SUCCESS, 0, None)
        ws.broadcast(job_id, {"type": "status", "status": jobs.STATUS_SUCCESS, "result": result})


async def worker_loop(stop_event: asyncio.Event) -> None:
    reconciled = jobs.reconcile_interrupted_jobs()
    if reconciled:
        log.warning("Se marcaron %s job(s) interrumpidos como failed", reconciled)

    while not stop_event.is_set():
        job = jobs.fetch_next_queued()
        if job is None:
            try:
                await asyncio.wait_for(stop_event.wait(), timeout=POLL_INTERVAL_SECONDS)
            except asyncio.TimeoutError:
                pass
            continue

        try:
            await run_job(job)
        except Exception as e:
            log.exception("Job %s falló de forma inesperada", job["id"])
            jobs.mark_finished(job["id"], jobs.STATUS_FAILED, None, str(e))
            ws.broadcast(job["id"], {"type": "status", "status": jobs.STATUS_FAILED})
