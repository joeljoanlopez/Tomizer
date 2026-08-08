"""Búsqueda de mangas y portadas contra la API pública de MangaDex.

Dos usos, ambos de solo lectura y sin autenticación, igual que haría un
navegador en mangadex.org:

- Portada en buena resolución para incrustar en el `.cbz`.
- Mapeo capítulo→volumen como **respaldo** de Wikipedia (ver
  `wikipedia_volumes`, que es la fuente principal por ser el índice oficial
  del tomo publicado). El de MangaDex lo etiqueta cada grupo de scanlation al
  subir el capítulo, así que suele estar incompleto: por eso aquí se expone
  también el pseudo-volumen "none" con los capítulos sin volumen asignado, en
  vez de esconderlos.
"""

import asyncio

import requests

from .chapter_numbers import chapter_sort_key, fmt_num, is_num
from .settings import HTTP_USER_AGENT, MANGADEX_API, MANGADEX_UPLOADS

CONTENT_RATINGS = ["safe", "suggestive", "erotica"]
_HEADERS = {"User-Agent": HTTP_USER_AGENT}

# `/cover` pagina de 100 en 100 y hay series que se pasan: One Piece devuelve
# `total: 115`. El tope es un seguro contra un bucle infinito si la API
# empezara a devolver un `total` incoherente, no un límite esperado.
_COVER_PAGE_SIZE = 100
_MAX_COVERS = 600


class SearchError(Exception):
    pass


def _pick_title(attrs: dict) -> str:
    title = attrs.get("title") or {}
    if title.get("en"):
        return title["en"]
    if title:
        return next(iter(title.values()))
    for alt in attrs.get("altTitles") or []:
        if alt:
            return next(iter(alt.values()))
    return "(sin título)"


def _get(path: str, params: dict) -> dict:
    try:
        resp = requests.get(f"{MANGADEX_API}{path}", params=params, headers=_HEADERS, timeout=10)
    except requests.RequestException as e:
        raise SearchError(f"No se pudo contactar con la API de MangaDex: {e}") from e
    if resp.status_code != 200:
        raise SearchError(f"La API de MangaDex respondió {resp.status_code}: {resp.text[:200]}")
    return resp.json()


def _cover_file_url(manga_id: str, file_name: str, size: int | None) -> str:
    """`size=None` devuelve el original. MangaDex solo sirve dos reescalados
    (.256 y .512); para la portada que se incrusta en el `.cbz` interesa el
    original, que ronda los 1400x2000."""
    suffix = f".{size}.jpg" if size else ""
    return f"{MANGADEX_UPLOADS}/covers/{manga_id}/{file_name}{suffix}"


def _cover_url(manga_id: str, relationships: list, size: int | None = 256) -> str | None:
    for rel in relationships:
        if rel.get("type") == "cover_art":
            file_name = (rel.get("attributes") or {}).get("fileName")
            if file_name:
                return _cover_file_url(manga_id, file_name, size)
    return None


def _manga_detail_sync(manga_id: str) -> dict:
    return _get(f"/manga/{manga_id}", {"includes[]": ["cover_art"]}).get("data") or {}


def _cover_url_sync(manga_id: str) -> str | None:
    """Portada **de la serie** en alta resolución -- a diferencia de
    `_to_result`, que usa la miniatura .256 para no cargar los resultados de
    búsqueda con imágenes pesadas.

    Ojo: esta es la portada primaria del título (normalmente la del tomo 1),
    no la de un tomo concreto. Para eso está `get_volume_covers`.
    """
    data = _manga_detail_sync(manga_id)
    return _cover_url(manga_id, data.get("relationships") or [], size=512)


async def get_cover_url(manga_id: str) -> str | None:
    return await asyncio.to_thread(_cover_url_sync, manga_id)


def _original_language_sync(manga_id: str) -> str | None:
    return (_manga_detail_sync(manga_id).get("attributes") or {}).get("originalLanguage")


async def get_original_language(manga_id: str) -> str | None:
    return await asyncio.to_thread(_original_language_sync, manga_id)


def _volume_covers_sync(manga_id: str, size: int | None) -> dict[str, dict[str, str]]:
    """`{locale: {volumen: url}}` con las portadas de cada tomo.

    `/manga/{id}?includes[]=cover_art` NO sirve para esto: devuelve solo la
    portada primaria de la serie. Las de cada tankōbon están en `/cover`, cuyo
    `attributes.volume` es justo lo que hace falta para no repetir la misma
    imagen en todos los `.cbz`.

    Se separa por locale porque la cobertura varía mucho entre ediciones
    (Chainsaw Man: 23 tomos en `ja`, 12 en `en`); quien llama decide el orden
    de preferencia.
    """
    out: dict[str, dict[str, str]] = {}
    offset = 0
    while offset < _MAX_COVERS:
        payload = _get(
            "/cover",
            {
                "manga[]": [manga_id],
                "limit": _COVER_PAGE_SIZE,
                "offset": offset,
                # Orden explícito: sin él la paginación no está garantizada y
                # una portada podría salir dos veces o ninguna.
                "order[volume]": "asc",
            },
        )
        data = payload.get("data") or []
        if not data:
            break
        for cover in data:
            attrs = cover.get("attributes") or {}
            volume, file_name = attrs.get("volume"), attrs.get("fileName")
            if not volume or not file_name:
                continue
            key = fmt_num(volume) if is_num(volume) else str(volume)
            locale = attrs.get("locale") or "?"
            # La primera gana: un mismo tomo puede tener varias portadas
            # subidas (reediciones, ediciones especiales).
            out.setdefault(locale, {}).setdefault(key, _cover_file_url(manga_id, file_name, size))
        offset += len(data)
        if offset >= (payload.get("total") or 0):
            break
    return out


async def get_volume_covers(manga_id: str, size: int | None = None) -> dict[str, dict[str, str]]:
    return await asyncio.to_thread(_volume_covers_sync, manga_id, size)


def _to_result(manga: dict) -> dict:
    attrs = manga["attributes"]
    tags = [
        (t["attributes"]["name"].get("en") or next(iter(t["attributes"]["name"].values())))
        for t in attrs.get("tags") or []
    ]
    return {
        "id": manga["id"],
        "title": _pick_title(attrs),
        "year": attrs.get("year"),
        "status": attrs.get("status"),
        "content_rating": attrs.get("contentRating"),
        "tags": tags,
        "cover_url": _cover_url(manga["id"], manga.get("relationships") or []),
        "available_languages": attrs.get("availableTranslatedLanguages") or [],
    }


def _search_sync(query: str, limit: int) -> list[dict]:
    data = _get(
        "/manga",
        {
            "title": query,
            "limit": limit,
            "includes[]": ["cover_art"],
            "contentRating[]": CONTENT_RATINGS,
        },
    ).get("data") or []
    return [_to_result(m) for m in data]


async def search_manga(query: str, limit: int = 24) -> list[dict]:
    return await asyncio.to_thread(_search_sync, query, limit)


def _volume_sort_key(volume: dict):
    label = volume["volume"]
    if label == "none":
        return (1, 0.0)
    return (0, float(label)) if is_num(label) else (0, float("inf"))


def _chapter_info_sync(manga_id: str, language: str) -> dict:
    raw_volumes = (
        _get(
            f"/manga/{manga_id}/aggregate",
            {"translatedLanguage[]": [language or "en"]},
        ).get("volumes")
        or {}
    ).values()

    volumes = []
    all_chapters: set[str] = set()
    for v in raw_volumes:
        # No usar el "count" de la API tal cual: incluye traducciones
        # duplicadas del mismo número de capítulo por distintos grupos de
        # scanlation. Lo que el usuario espera como "número de capítulos"
        # es la cantidad de números de capítulo distintos.
        chapters = sorted((v.get("chapters") or {}).keys(), key=chapter_sort_key)
        all_chapters.update(chapters)
        volumes.append(
            {
                "volume": v.get("volume", "none"),
                "count": len(chapters),
                "first_chapter": chapters[0] if chapters else None,
                "last_chapter": chapters[-1] if chapters else None,
                # La lista completa es lo que consume el resolver de
                # `volume_bundler`; antes se recalculaba aparte y la tabla que
                # veía el usuario no era el mapeo que se empaquetaba.
                "chapters": chapters,
            }
        )

    volumes.sort(key=_volume_sort_key)
    chapters_flat = sorted(all_chapters, key=chapter_sort_key)
    return {
        "total_chapters": len(chapters_flat),
        "volumes": volumes,
        "chapters": chapters_flat,
    }


async def get_manga_chapter_info(manga_id: str, language: str) -> dict:
    return await asyncio.to_thread(_chapter_info_sync, manga_id, language)
