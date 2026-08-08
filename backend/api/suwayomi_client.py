"""Cliente de la API de Suwayomi (servidor Tachidesk).

Todo lo que necesitamos -- qué manga tiene capítulos descargados, qué
capítulos son esos exactamente y sus páginas/portada -- se pide a la propia
API de Suwayomi en vez de adivinar la estructura de carpetas en
`MANGA_OUT_DIR`: ese layout varía según la fuente (cbz por capítulo, carpeta
de imágenes sueltas, con o sin subcarpeta por fuente...) y no es un contrato
estable. La API sí lo es:

- Metadata (biblioteca, detalle de manga, lista de capítulos) por GraphQL
  en `/api/graphql`.
- Contenido binario (portada, páginas) por los endpoints REST que Suwayomi
  usa para su propio lector web (`/api/v1/manga/{id}/thumbnail` y
  `/api/v1/manga/{id}/chapter/{sourceOrder}/page/{pageIndex}`), estables
  desde hace años y ajenos a si el capítulo se guardó como cbz o como
  carpeta de imágenes.

Campos y endpoints confirmados por introspección contra una instancia en
marcha (ver plan de implementación) -- no son una suposición del esquema.
"""

import asyncio

import requests

from .settings import SUWAYOMI_BASE_URL

GRAPHQL_URL = f"{SUWAYOMI_BASE_URL}/api/graphql"
_TIMEOUT = 15


class SuwayomiError(Exception):
    pass


def _graphql_sync(query: str, variables: dict | None = None) -> dict:
    try:
        resp = requests.post(
            GRAPHQL_URL,
            json={"query": query, "variables": variables or {}},
            timeout=_TIMEOUT,
        )
    except requests.RequestException as e:
        raise SuwayomiError(f"No se pudo contactar con Suwayomi ({GRAPHQL_URL}): {e}") from e

    if resp.status_code != 200:
        raise SuwayomiError(f"Suwayomi respondió {resp.status_code}: {resp.text[:300]}")

    payload = resp.json()
    if payload.get("errors"):
        raise SuwayomiError(f"Suwayomi devolvió errores GraphQL: {payload['errors']}")
    return payload["data"]


def _get_bytes_sync(path: str) -> tuple[bytes, str]:
    """Devuelve (contenido, content-type) -- el content-type importa para
    elegir la extensión correcta al escribir la página dentro del cbz (las
    imágenes pueden venir en jpeg, png o webp según la fuente)."""
    url = f"{SUWAYOMI_BASE_URL}{path}"
    try:
        resp = requests.get(url, timeout=_TIMEOUT)
    except requests.RequestException as e:
        raise SuwayomiError(f"No se pudo contactar con Suwayomi ({url}): {e}") from e
    if resp.status_code != 200:
        raise SuwayomiError(f"Suwayomi respondió {resp.status_code} para {url}")
    return resp.content, resp.headers.get("Content-Type", "image/jpeg")


_MANGA_LIST_QUERY = """
query {
  mangas {
    nodes {
      id
      title
      thumbnailUrl
      downloadCount
      inLibrary
      source { displayName }
    }
  }
}
"""

_MANGA_DETAIL_QUERY = """
query MangaDetail($id: Int!) {
  manga(id: $id) {
    id
    title
    author
    artist
    description
    genre
    status
    url
    realUrl
    thumbnailUrl
    downloadCount
    source { displayName name lang }
  }
}
"""

_CHAPTERS_QUERY = """
query DownloadedChapters($mangaId: Int!) {
  chapters(condition: {mangaId: $mangaId, isDownloaded: true}) {
    nodes {
      id
      name
      chapterNumber
      pageCount
      sourceOrder
      scanlator
    }
  }
}
"""


def _list_downloaded_manga_sync() -> list[dict]:
    data = _graphql_sync(_MANGA_LIST_QUERY)
    nodes = data["mangas"]["nodes"]
    downloaded = [n for n in nodes if (n.get("downloadCount") or 0) > 0]
    downloaded.sort(key=lambda n: n["title"].lower())
    return [
        {
            "id": n["id"],
            "title": n["title"],
            # Ruta propia de tomizer (proxied, ver main.py) -- el navegador del
            # usuario no puede resolver el hostname interno `suwayomi` de la
            # red de Docker, así que nunca se expone la URL de Suwayomi tal cual.
            "thumbnail_url": f"/api/suwayomi/manga/{n['id']}/thumbnail",
            "downloaded_chapters": n["downloadCount"],
            "in_library": n["inLibrary"],
            "source": (n.get("source") or {}).get("displayName"),
        }
        for n in downloaded
    ]


async def list_downloaded_manga() -> list[dict]:
    return await asyncio.to_thread(_list_downloaded_manga_sync)


def _get_manga_sync(manga_id: int) -> dict:
    data = _graphql_sync(_MANGA_DETAIL_QUERY, {"id": manga_id})
    m = data.get("manga")
    if m is None:
        raise SuwayomiError(f"Suwayomi no conoce el manga con id {manga_id}")
    source = m.get("source") or {}
    return {
        "id": m["id"],
        "title": m["title"],
        "author": m.get("author") or None,
        "artist": m.get("artist") or None,
        "description": m.get("description") or None,
        "genres": m.get("genre") or [],
        "status": m.get("status"),
        "url": m.get("url"),
        "real_url": m.get("realUrl"),
        "thumbnail_url": f"/api/suwayomi/manga/{m['id']}/thumbnail",
        "downloaded_chapters": m.get("downloadCount") or 0,
        "source_name": source.get("name"),
        "source_display_name": source.get("displayName"),
        "language": source.get("lang"),
        # Si la fuente es MangaDex, `url` trae directamente el UUID
        # (p.ej. "/manga/<uuid>/..."), lo que permite mapear a su API de
        # volúmenes sin pedirle nada al usuario.
        "mangadex_id": _mangadex_id_from_url(source.get("name"), m.get("url")),
    }


def _mangadex_id_from_url(source_name: str | None, url: str | None) -> str | None:
    if not url or not source_name or "mangadex" not in source_name.lower():
        return None
    parts = [p for p in url.split("/") if p]
    for p in parts:
        if len(p) == 36 and p.count("-") == 4:
            return p
    return None


async def get_manga(manga_id: int) -> dict:
    return await asyncio.to_thread(_get_manga_sync, manga_id)


def _chapter_sort_key(ch: dict):
    return ch["chapterNumber"]


def _get_downloaded_chapters_sync(manga_id: int) -> list[dict]:
    data = _graphql_sync(_CHAPTERS_QUERY, {"mangaId": manga_id})
    nodes = sorted(data["chapters"]["nodes"], key=_chapter_sort_key)
    return [
        {
            "id": n["id"],
            "name": n["name"],
            "chapter_number": n["chapterNumber"],
            "page_count": n["pageCount"],
            "source_order": n["sourceOrder"],
            "scanlator": n.get("scanlator"),
        }
        for n in nodes
    ]


async def get_downloaded_chapters(manga_id: int) -> list[dict]:
    return await asyncio.to_thread(_get_downloaded_chapters_sync, manga_id)


async def fetch_cover_bytes(manga_id: int) -> tuple[bytes, str]:
    return await asyncio.to_thread(_get_bytes_sync, f"/api/v1/manga/{manga_id}/thumbnail")


async def fetch_page_bytes(manga_id: int, source_order: int, page_index: int) -> tuple[bytes, str]:
    return await asyncio.to_thread(
        _get_bytes_sync, f"/api/v1/manga/{manga_id}/chapter/{source_order}/page/{page_index}"
    )
