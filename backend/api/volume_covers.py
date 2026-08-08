"""Portada real de cada tomo, no la de la serie.

El `.cbz` de un tankōbon debe llevar la portada de **ese** tomo. Ni MangaDex ni
Suwayomi la dan por la vía obvia: `/manga/{id}?includes[]=cover_art` devuelve la
portada primaria del título (la del tomo 1, normalmente) y
`/api/v1/manga/{id}/thumbnail` es el thumbnail del manga entero. Usar cualquiera
de las dos deja los N volúmenes con la misma imagen.

Cadena de fuentes, por tomo y en este orden:

1. **MangaDex `/cover`** -- es el único endpoint cuyos `cover_art` traen
   `attributes.volume`. La cobertura depende mucho del locale (Chainsaw Man:
   23 tomos en `ja`, 12 en `en`), así que se prueban varios: primero el idioma
   original de la serie, que es el set más completo y consistente, después el
   idioma con el que se empaqueta y por último cualquier otro.
2. **ISBN de Wikipedia -> OpenLibrary** -- la misma plantilla
   `{{Graphic novel list}}` de la que sale el índice de capítulos publica el
   ISBN de cada tomo (ver `wikipedia_volumes`). Cubre tomos que MangaDex no
   tiene, a menor resolución.
3. **Portada de la serie** -- último recurso, la de siempre. Se registra en el
   log para que se vea qué tomos se han quedado sin portada propia.

Las imágenes se descargan **bajo demanda, una cada vez**: el backend está
limitado a 256 MB (ver `compose.yaml`) y una serie larga tiene 100+ tomos.
`build_resolver` solo hace las llamadas de índice, que son baratas.
"""

import asyncio
import io
from collections.abc import Callable

import requests
from PIL import Image

from . import mangadex_search, suwayomi_client, wikipedia_volumes
from .chapter_numbers import fmt_num, is_num
from .settings import HTTP_USER_AGENT, OPENLIBRARY_COVERS

_TIMEOUT = 20

# La portada se guarda como JPEG normalizado: las fuentes mezclan PNG, JPEG y
# WebP, y algunos lectores solo miran la extensión. 1600 px de lado largo cubre
# de sobra una pantalla de tablet sin inflar el `.cbz` (los originales de
# MangaDex rondan 1400x2000 y 1,6 MB en PNG).
_MAX_COVER_SIDE = 1600
_JPEG_QUALITY = 90

# ISBN japonés primero: es el que casa con las portadas del tankōbon original,
# que es lo que se prioriza también en MangaDex.
_ISBN_FIELDS = (("original", "ISBN original"), ("licensed", "ISBN de la edición traducida"))


class CoverError(Exception):
    pass


def _download_bytes(url: str) -> bytes:
    resp = requests.get(url, headers={"User-Agent": HTTP_USER_AGENT}, timeout=_TIMEOUT)
    if resp.status_code != 200:
        raise CoverError(f"No se pudo descargar {url} ({resp.status_code})")
    return resp.content


def _cover_to_jpeg(raw: bytes, max_side: int = _MAX_COVER_SIDE) -> bytes:
    img = Image.open(io.BytesIO(raw)).convert("RGB")
    if max_side and max(img.size) > max_side:
        img.thumbnail((max_side, max_side), Image.LANCZOS)
    out = io.BytesIO()
    img.save(out, format="JPEG", quality=_JPEG_QUALITY)
    return out.getvalue()


async def fetch_series_cover_jpeg(
    manga: dict, mangadex_id: str | None, log: Callable[[str], None]
) -> bytes | None:
    """Portada del título, sin distinguir tomo. Solo como último recurso."""
    if mangadex_id:
        try:
            url = await mangadex_search.get_cover_url(mangadex_id)
            if url:
                raw = await asyncio.to_thread(_download_bytes, url)
                return await asyncio.to_thread(_cover_to_jpeg, raw)
        except Exception as e:
            log(f"Aviso: no se pudo obtener la portada de MangaDex ({e}), se prueba con la de Suwayomi.")

    try:
        raw, _ct = await suwayomi_client.fetch_cover_bytes(manga["id"])
        return await asyncio.to_thread(_cover_to_jpeg, raw)
    except Exception as e:
        log(f"Aviso: no se pudo obtener ninguna portada ({e}), el volumen se genera sin ella.")
        return None


def _openlibrary_url(isbn: str) -> str:
    # `default=false` hace que responda 404 en vez de servir una imagen
    # placeholder, así que un no-200 es un fallo limpio y no una portada falsa.
    return f"{OPENLIBRARY_COVERS}/b/isbn/{isbn}-L.jpg?default=false"


class CoverResolver:
    """Resuelve la portada de un tomo recorriendo la cadena de fuentes.

    Se construye con `build_resolver`, que deja ya cargados los índices; aquí
    solo quedan las descargas, que se hacen tomo a tomo.
    """

    def __init__(
        self,
        *,
        manga: dict,
        mangadex_id: str | None,
        mangadex_covers: dict[str, dict[str, str]],
        locale_order: list[str],
        isbns: dict[str, dict[str, str | None]],
        log: Callable[[str], None],
    ) -> None:
        self._manga = manga
        self._mangadex_id = mangadex_id
        self._mangadex_covers = mangadex_covers
        self._locale_order = locale_order
        self._isbns = isbns
        self._log = log
        self._series_cover: bytes | None = None
        self._series_cover_tried = False

    @staticmethod
    def _key(volume: str) -> str:
        return fmt_num(volume) if is_num(volume) else str(volume)

    async def _download(self, url: str) -> bytes | None:
        """Nunca propaga: una portada que falla no debe tumbar el empaquetado."""
        try:
            raw = await asyncio.to_thread(_download_bytes, url)
            return await asyncio.to_thread(_cover_to_jpeg, raw)
        except Exception as e:
            self._log(f"  Aviso: no se pudo usar la portada de {url} ({e}).")
            return None

    async def _series(self) -> bytes | None:
        if not self._series_cover_tried:
            self._series_cover_tried = True
            self._series_cover = await fetch_series_cover_jpeg(
                self._manga, self._mangadex_id, self._log
            )
        return self._series_cover

    async def cover_for(self, volume: str) -> tuple[bytes | None, str]:
        """`(JPEG, etiqueta de origen)`. La etiqueta va al log tal cual."""
        key = self._key(volume)

        for locale in self._locale_order:
            url = (self._mangadex_covers.get(locale) or {}).get(key)
            if not url:
                continue
            data = await self._download(url)
            if data:
                return data, f"MangaDex ({locale})"

        volume_isbns = self._isbns.get(key) or {}
        for field, label in _ISBN_FIELDS:
            isbn = volume_isbns.get(field)
            if not isbn:
                continue
            data = await self._download(_openlibrary_url(isbn))
            if data:
                return data, f"OpenLibrary ({label} {isbn})"

        data = await self._series()
        if data:
            return data, "genérica de la serie (no se encontró la portada de este tomo)"
        return None, "no disponible"


def _locale_order(original_language: str | None, language: str, available: list[str]) -> list[str]:
    """Idioma original primero, luego el de empaquetado, luego el resto.

    El original es el set más completo y consistente en MangaDex; mezclar
    ediciones dentro de una misma serie queda peor que usar todo el tankōbon
    japonés. El resto va ordenado para que dos ejecuciones den lo mismo.
    """
    order = [lang for lang in (original_language, language) if lang]
    order += sorted(loc for loc in available if loc not in order)
    return order


async def build_resolver(
    *,
    manga: dict,
    mangadex_id: str | None,
    language: str,
    map_source: str | None,
    map_ref: str | None,
    list_index: int | None,
    log: Callable[[str], None],
) -> CoverResolver:
    """Carga los índices de portadas. No descarga ninguna imagen."""
    mangadex_covers: dict[str, dict[str, str]] = {}
    original_language: str | None = None

    if mangadex_id:
        try:
            mangadex_covers = await mangadex_search.get_volume_covers(mangadex_id)
            original_language = await mangadex_search.get_original_language(mangadex_id)
        except Exception as e:
            log(f"Aviso: no se pudo listar las portadas por tomo de MangaDex ({e}).")

    # Import diferido: `volume_bundler` importa este módulo, así que hacerlo
    # arriba sería una dependencia circular.
    from .volume_bundler import SOURCE_WIKIPEDIA

    isbns: dict[str, dict[str, str | None]] = {}
    # Solo Wikipedia publica los ISBN, y solo se puede volver a leer el artículo
    # si el mapeo vino de ahí. `get_volume_map` está cacheado, así que en la
    # práctica esto no supone una petición extra.
    if map_source == SOURCE_WIKIPEDIA and map_ref:
        try:
            data = await wikipedia_volumes.get_volume_map(map_ref, list_index)
            isbns = data.get("isbns") or {}
        except Exception as e:
            log(f"Aviso: no se pudieron leer los ISBN de Wikipedia ({e}).")

    covered = sum(len(v) for v in mangadex_covers.values())
    if covered or isbns:
        log(
            f"Portadas por tomo disponibles: {covered} en MangaDex "
            f"({', '.join(f'{loc}:{len(v)}' for loc, v in sorted(mangadex_covers.items())) or 'ninguna'}), "
            f"{len(isbns)} ISBN en Wikipedia."
        )
    else:
        log("Aviso: no hay ninguna portada por tomo disponible; se usará la de la serie en todos.")

    return CoverResolver(
        manga=manga,
        mangadex_id=mangadex_id,
        mangadex_covers=mangadex_covers,
        locale_order=_locale_order(original_language, language, list(mangadex_covers)),
        isbns=isbns,
        log=log,
    )
