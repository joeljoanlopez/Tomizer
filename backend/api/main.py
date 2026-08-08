import asyncio
import contextlib
import logging

from fastapi import Body, FastAPI, HTTPException, WebSocket, WebSocketDisconnect
from fastapi.responses import PlainTextResponse, Response

from . import jobs, suwayomi_client, volume_bundler, wikipedia_volumes, ws, worker
from .chapter_numbers import chapter_sort_key, volume_sort_key
from .db import log_path_for
from .jobs import JOB_BUNDLE, JOB_COVERS
from .mangadex_search import SearchError, search_manga

logging.basicConfig(level=logging.INFO)

_stop_event = asyncio.Event()
_worker_task: asyncio.Task | None = None


@contextlib.asynccontextmanager
async def lifespan(app: FastAPI):
    global _worker_task
    _worker_task = asyncio.create_task(worker.worker_loop(_stop_event))
    yield
    _stop_event.set()
    if _worker_task:
        await _worker_task


app = FastAPI(title="tomizer", lifespan=lifespan)


@app.get("/api/suwayomi/manga")
async def suwayomi_manga_list():
    try:
        return {"manga": await suwayomi_client.list_downloaded_manga()}
    except suwayomi_client.SuwayomiError as e:
        raise HTTPException(502, str(e))


@app.get("/api/suwayomi/manga/{manga_id}")
async def suwayomi_manga_detail(manga_id: int):
    try:
        return await suwayomi_client.get_manga(manga_id)
    except suwayomi_client.SuwayomiError as e:
        raise HTTPException(502, str(e))


@app.get("/api/suwayomi/manga/{manga_id}/thumbnail")
async def suwayomi_manga_thumbnail(manga_id: int):
    """Proxy de la portada: el navegador del usuario no puede resolver el
    hostname `suwayomi` de la red interna de Docker, así que nunca se le
    da directamente la URL de Suwayomi (ver `suwayomi_client.list_downloaded_manga`)."""
    try:
        data, content_type = await suwayomi_client.fetch_cover_bytes(manga_id)
    except suwayomi_client.SuwayomiError as e:
        raise HTTPException(502, str(e))
    return Response(content=data, media_type=content_type)


@app.get("/api/suwayomi/manga/{manga_id}/chapters")
async def suwayomi_manga_chapters(manga_id: int):
    try:
        return {"chapters": await suwayomi_client.get_downloaded_chapters(manga_id)}
    except suwayomi_client.SuwayomiError as e:
        raise HTTPException(502, str(e))


@app.get("/api/search")
async def search(q: str = ""):
    q = q.strip()
    if len(q) < 2:
        return {"results": []}
    try:
        results = await search_manga(q)
    except SearchError as e:
        raise HTTPException(502, str(e))
    return {"results": results}


@app.get("/api/wikipedia/search")
async def wikipedia_search(q: str = ""):
    """Artículos de Wikipedia que traen índice de capítulos por tomo."""
    try:
        return {"results": await wikipedia_volumes.search_series(q)}
    except wikipedia_volumes.WikipediaError as e:
        raise HTTPException(502, str(e))


def _to_volume_rows(volumes: dict[str, list[str]]) -> list[dict]:
    rows = []
    for vol in sorted(volumes, key=volume_sort_key):
        chapters = sorted(volumes[vol], key=chapter_sort_key)
        rows.append(
            {
                "volume": vol,
                "count": len(chapters),
                "first_chapter": chapters[0] if chapters else None,
                "last_chapter": chapters[-1] if chapters else None,
                "chapters": chapters,
            }
        )
    return rows


@app.get("/api/volumes/map")
async def volumes_map(source: str, ref: str = "", language: str = "en", list_index: int | None = None):
    """Mapeo capítulo→volumen de la fuente pedida.

    Mismo camino que usa el job al empaquetar (`volume_bundler.resolve_volume_map`),
    así que la tabla que ve el usuario es exactamente el mapeo que se aplicará.
    """
    if not ref.strip():
        raise HTTPException(400, "Falta 'ref' (artículo de Wikipedia, id de MangaDex o rango manual)")

    try:
        data = await volume_bundler.resolve_volume_map(
            source, ref=ref, language=language, list_index=list_index
        )
    except volume_bundler.VolumeBundlerError as e:
        # `manual` solo falla por un rango mal escrito -> culpa del cliente.
        # Las otras dos dependen de una API externa -> 502.
        raise HTTPException(400 if source == volume_bundler.SOURCE_MANUAL else 502, str(e))

    return {
        "source": data["source"],
        "ref": data.get("ref"),
        "url": data.get("url"),
        "list_index": data.get("list_index"),
        "list_title": data.get("list_title"),
        "available_lists": data.get("available_lists") or [],
        "warnings": data.get("warnings") or [],
        "volumes": _to_volume_rows(data["volumes"]),
    }


@app.post("/api/volumes/bundle")
async def volumes_bundle(payload: dict = Body(...)):
    suwayomi_manga_id = payload.get("suwayomi_manga_id")
    if not suwayomi_manga_id:
        raise HTTPException(400, "'suwayomi_manga_id' es obligatorio")

    language = payload.get("language") or "en"
    mangadex_id = payload.get("mangadex_id")
    map_source = payload.get("map_source")
    map_ref = payload.get("map_ref")
    list_index = payload.get("list_index")
    exact_match = bool(payload.get("exact_match"))

    try:
        manga = await suwayomi_client.get_manga(suwayomi_manga_id)
    except suwayomi_client.SuwayomiError as e:
        raise HTTPException(502, str(e))

    mangadex_id = mangadex_id or manga.get("mangadex_id")

    # El frontend manda el mapa que el usuario tiene delante (ya editado si lo
    # ha tocado). Solo se resuelve aquí cuando no lo manda -- para clientes
    # que llamen a la API a pelo.
    volume_map = payload.get("volume_map")
    if volume_map:
        volume_map = {str(vol): [str(c) for c in chs] for vol, chs in volume_map.items() if chs}
        if not volume_map:
            raise HTTPException(400, "El mapeo de volúmenes está vacío")
    else:
        if not map_source:
            raise HTTPException(400, "Indica 'volume_map' o 'map_source'")
        try:
            resolved = await volume_bundler.resolve_volume_map(
                map_source,
                ref=map_ref or (mangadex_id if map_source == volume_bundler.SOURCE_MANGADEX else None),
                language=language,
                list_index=list_index,
            )
        except volume_bundler.VolumeBundlerError as e:
            raise HTTPException(400, str(e))
        volume_map = resolved["volumes"]
        map_ref = resolved.get("ref") or map_ref

    options = {
        "manga_id": suwayomi_manga_id,
        "mangadex_id": mangadex_id,
        "language": language,
        "map_source": map_source,
        "map_ref": map_ref,
        # Necesario para volver a leer el artículo de Wikipedia al resolver las
        # portadas: sin él se cogería otra tabla del artículo (ver
        # `wikipedia_volumes._pick_list`).
        "list_index": list_index,
        "exact_match": exact_match,
        "volume_map": {
            vol: sorted(volume_map[vol], key=chapter_sort_key)
            for vol in sorted(volume_map, key=volume_sort_key)
        },
    }
    return jobs.create_job(JOB_BUNDLE, manga["title"], options, [])


@app.post("/api/volumes/covers/refresh")
async def volumes_refresh_covers(payload: dict = Body(...)):
    """Rehace solo la portada de los `.cbz` ya generados.

    Mismo payload que `/api/volumes/bundle` menos `volume_map`: los tomos se
    descubren de los ficheros que hay en disco, así que no hace falta ningún
    mapeo de capítulos ni volver a tocar Suwayomi para las páginas.
    """
    suwayomi_manga_id = payload.get("suwayomi_manga_id")
    if not suwayomi_manga_id:
        raise HTTPException(400, "'suwayomi_manga_id' es obligatorio")

    try:
        manga = await suwayomi_client.get_manga(suwayomi_manga_id)
    except suwayomi_client.SuwayomiError as e:
        raise HTTPException(502, str(e))

    options = {
        "manga_id": suwayomi_manga_id,
        "mangadex_id": payload.get("mangadex_id") or manga.get("mangadex_id"),
        "language": payload.get("language") or "en",
        "map_source": payload.get("map_source"),
        "map_ref": payload.get("map_ref"),
        "list_index": payload.get("list_index"),
    }
    return jobs.create_job(JOB_COVERS, manga["title"], options, [])


@app.get("/api/jobs")
async def list_jobs():
    return jobs.list_jobs()


@app.get("/api/jobs/{job_id}")
async def get_job(job_id: str):
    job = jobs.get_job(job_id)
    if job is None:
        raise HTTPException(404, "job no encontrado")
    return job


@app.get("/api/jobs/{job_id}/log", response_class=PlainTextResponse)
async def get_job_log(job_id: str, tail: int = 1000):
    path = log_path_for(job_id)
    if not path.exists():
        return ""
    lines = path.read_text(errors="replace").splitlines()
    return "\n".join(lines[-tail:])


@app.websocket("/ws/jobs/{job_id}")
async def ws_job_log(websocket: WebSocket, job_id: str):
    await websocket.accept()

    job = jobs.get_job(job_id)
    if job is None:
        await websocket.send_json({"type": "error", "message": "job no encontrado"})
        await websocket.close()
        return

    path = log_path_for(job_id)
    if path.exists():
        backlog = path.read_text(errors="replace")
        await websocket.send_json({"type": "backlog", "text": backlog})

    if job["status"] in jobs.TERMINAL_STATUSES:
        await websocket.send_json({"type": "status", "status": job["status"]})
        await websocket.close()
        return

    queue = ws.subscribe(job_id)
    try:
        while True:
            try:
                message = await asyncio.wait_for(queue.get(), timeout=15.0)
            except asyncio.TimeoutError:
                # ping para detectar clientes/proxies muertos
                await websocket.send_json({"type": "ping"})
                continue

            await websocket.send_json(message)
            if message.get("type") == "status" and message.get("status") in jobs.TERMINAL_STATUSES:
                break
    except WebSocketDisconnect:
        pass
    finally:
        ws.unsubscribe(job_id, queue)
        with contextlib.suppress(Exception):
            await websocket.close()
