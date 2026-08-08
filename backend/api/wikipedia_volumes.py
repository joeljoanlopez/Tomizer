"""Índice oficial de tomos leído de Wikipedia.

Por qué Wikipedia y no MangaDex: en MangaDex el campo `volume` de cada
capítulo lo rellena el grupo de scanlation que lo sube, así que el mapeo que
devuelve `/manga/{id}/aggregate` está incompleto (muchísimos capítulos caen
en el pseudo-volumen "none"), es incoherente entre grupos y depende del
idioma de la traducción. No sirve para decidir qué va en cada tomo.

Los artículos «List of <serie> chapters/volumes» de la Wikipedia en inglés
transcluyen la plantilla `{{Graphic novel list}}`, cuyo parámetro
`ChapterListColN` es el **índice de contenidos del tankōbon publicado**, con
referencia a la web de la editorial. Ese es el dato que queremos.

Se parsea el wikitext con `mwparserfromhell` en vez del HTML renderizado
porque en el wikitext los números de capítulo son explícitos (`start=N` de
`{{Numbered list}}`, o el número de cada viñeta), mientras que el HTML los
pinta con `<ol>` y hay que reconstruirlos.
"""

import asyncio
import re
import threading
import time

import mwparserfromhell as mw
import requests

from .chapter_numbers import chapter_sort_key, fmt_num, is_num, volume_sort_key
from .settings import HTTP_USER_AGENT, WIKIPEDIA_API

_TIMEOUT = 15
_TEMPLATE_NAME = "graphic novel list"

# Como mucho tantos subartículos se siguen para una serie partida por rangos
# (One Piece tiene 6). Es un tope de seguridad, no un límite esperado.
_MAX_SUBARTICLES = 12

# Wikipedia responde 429 en cuanto se le encadenan varias peticiones seguidas
# (comprobado: a la sexta consecutiva). Un artículo de serie larga necesita
# 1 + N llamadas, así que hace falta espaciarlas y reintentar.
_MIN_INTERVAL_SECONDS = 0.6
_MAX_RETRIES = 3
_CACHE_TTL_SECONDS = 15 * 60

_rate_lock = threading.Lock()
_last_request_at = 0.0

_cache: dict[str, tuple[float, object]] = {}
_cache_lock = threading.Lock()


class WikipediaError(Exception):
    pass


def _throttle() -> None:
    global _last_request_at
    with _rate_lock:
        wait = _MIN_INTERVAL_SECONDS - (time.monotonic() - _last_request_at)
        if wait > 0:
            time.sleep(wait)
        _last_request_at = time.monotonic()


def _api(params: dict) -> dict:
    params = {**params, "format": "json", "formatversion": "2"}
    last_error = ""
    for attempt in range(_MAX_RETRIES):
        _throttle()
        try:
            resp = requests.get(
                WIKIPEDIA_API,
                params=params,
                headers={"User-Agent": HTTP_USER_AGENT},
                timeout=_TIMEOUT,
            )
        except requests.RequestException as e:
            raise WikipediaError(f"No se pudo contactar con la API de Wikipedia: {e}") from e

        if resp.status_code == 429:
            # Respetar Retry-After si viene; si no, retroceso exponencial.
            try:
                delay = float(resp.headers.get("Retry-After", ""))
            except ValueError:
                delay = 0.0
            time.sleep(max(delay, 1.5 * (attempt + 1)))
            last_error = "429 (demasiadas peticiones)"
            continue
        if resp.status_code != 200:
            raise WikipediaError(f"La API de Wikipedia respondió {resp.status_code}: {resp.text[:200]}")

        payload = resp.json()
        if "error" in payload:
            raise WikipediaError(f"La API de Wikipedia devolvió error: {payload['error'].get('info')}")
        return payload

    raise WikipediaError(f"La API de Wikipedia sigue rechazando la petición tras {_MAX_RETRIES} intentos: {last_error}")


def _cached(key: str, produce):
    now = time.monotonic()
    with _cache_lock:
        hit = _cache.get(key)
        if hit and now - hit[0] < _CACHE_TTL_SECONDS:
            return hit[1]
    value = produce()
    with _cache_lock:
        _cache[key] = (now, value)
    return value


def _page_url(title: str) -> str:
    return "https://en.wikipedia.org/wiki/" + requests.utils.quote(title.replace(" ", "_"), safe=":()_,-")


# --------------------------------------------------------------------------
# Búsqueda de artículo
# --------------------------------------------------------------------------


def _search_sync(query: str, limit: int) -> list[dict]:
    # `insource:/ChapterList/` filtra los artículos que traen índice de
    # capítulos por tomo. Sin él salen también las listas que solo tienen
    # fechas e ISBN de cada tomo, que no nos sirven de nada.
    payload = _api(
        {
            "action": "query",
            "list": "search",
            "srsearch": f"insource:/ChapterList/ {query}",
            "srnamespace": 0,
            "srlimit": limit,
            "srprop": "snippet",
        }
    )
    results = (payload.get("query") or {}).get("search") or []
    return [
        {
            "page": r["title"],
            "url": _page_url(r["title"]),
            # El snippet viene con <span class="searchmatch"> alrededor de los
            # términos; el frontend lo pinta como texto plano.
            "snippet": re.sub(r"<[^>]+>", "", r.get("snippet") or ""),
        }
        for r in results
    ]


async def search_series(query: str, limit: int = 10) -> list[dict]:
    query = query.strip()
    if len(query) < 2:
        return []
    return await asyncio.to_thread(_cached, f"search:{limit}:{query.lower()}", lambda: _search_sync(query, limit))


# --------------------------------------------------------------------------
# Parseo del índice de tomos
# --------------------------------------------------------------------------

_LEADING_NUM = re.compile(r"(\d+(?:\.\d+)?)")
# "* 12. Título", "* 12–14. Título", "* Chapter 12: Título"
_BULLET_NUM = re.compile(
    r"^(?:chapter|ch\.?|episode)?\s*(\d+(?:\.\d+)?)\s*(?:[-–—]\s*(\d+(?:\.\d+)?)\s*)?[.:)]",
    re.IGNORECASE,
)
_HEADING = re.compile(r"^==+ ?(.*?) ?==+\s*$", re.M)


def _clean(value) -> str:
    """Quita refs, comentarios y plantillas de un valor de parámetro.

    Hace falta porque en los artículos reales aparecen cosas como
    `VolumeNumber = 3<ref name="vol3"/>` o `start = 162 <!-- comentario -->`,
    que rompen un `int()` directo.
    """
    return mw.parse(str(value)).strip_code().strip()


def _first_number(value) -> str | None:
    m = _LEADING_NUM.search(_clean(value))
    return m.group(1) if m else None


_ISBN_JUNK = re.compile(r"[^0-9Xx]")


def _isbn(value) -> str | None:
    """ISBN sin guiones ni espacios, tal y como lo quieren las APIs de portadas.

    En los artículos viene como `978-4-08-881780-4`, a veces con `<ref>` o
    comentarios detrás -- de ahí el `_clean` previo.
    """
    raw = _ISBN_JUNK.sub("", _clean(value)).upper()
    return raw if len(raw) in (10, 13) else None


def _expand(start: str, end: str | None) -> list[str]:
    a = float(start)
    b = float(end) if end is not None else a
    if b < a:
        a, b = b, a
    out = []
    n = a
    while n <= b + 1e-9:
        out.append(fmt_num(n))
        n += 1
    return out


def _chapters_from_list_field(value) -> tuple[list[str], int]:
    """`(números explícitos, nº de entradas)` de un `ChapterListColN`.

    Cuatro formatos conviven en los artículos reales y hay que soportar los
    cuatro (verificado con Chainsaw Man, Blue Lock, The Apothecary Diaries y
    Berserk):

      {{Numbered list|start=5|item|item}}   -> 5, 6
      * 5. "Título"                          -> 5
      * Chapter 5: "Título"                  -> 5
      * 2–5. "Título (1–4)"                  -> 2, 3, 4, 5
      * "Título"                             -> sin número (ver `_parse_chunk`)

    El recuento de entradas se devuelve aparte porque hay series cuyo índice
    no numera nada (Sakamoto Days) y es lo único con lo que reconstruir la
    numeración.
    """
    numbers: list[str] = []
    items = 0

    code = mw.parse(str(value))
    for tpl in code.filter_templates():
        if tpl.name.strip().lower().replace("_", " ") not in ("numbered list", "ordered list"):
            continue
        entries = [p for p in tpl.params if not p.showkey]
        items += len(entries)
        start_raw = _first_number(tpl.get("start").value) if tpl.has("start") else None
        if start_raw is not None:
            start = float(start_raw)
            numbers += [fmt_num(start + i) for i in range(len(entries))]
    if items:
        return numbers, items

    for line in str(value).splitlines():
        line = line.strip()
        # Solo viñetas de primer nivel: las anidadas ("**") son notas.
        if not line.startswith("*") or line.startswith("**"):
            continue
        raw = line.lstrip("*").strip()
        if not raw:
            continue
        items += 1
        # Sobre el texto crudo, no sobre `_clean`: `strip_code()` borra las
        # plantillas enteras, así que una viñeta que solo contiene
        # `{{Nihongo|...}}` -- el caso de Berserk -- quedaría vacía y no se
        # contaría como capítulo.
        m = _BULLET_NUM.match(_clean(raw) or raw)
        if m:
            expanded = _expand(m.group(1), m.group(2))
            numbers += expanded
            # "002–005." es una entrada pero cuatro capítulos.
            items += len(expanded) - 1
    return numbers, items


def _merge(into: dict[str, list[str]], vol: str, chapters: list[str]) -> None:
    merged = dict.fromkeys(into.get(vol, []) + chapters)
    into[vol] = sorted(merged, key=chapter_sort_key)


def _parse_chunk(
    wikitext: str,
) -> tuple[dict[str, list[str]], dict[str, dict[str, str | None]], list[str], int]:
    """`({volumen: [capítulos]}, {volumen: ISBNs}, tomos sin numerar, extras)`.

    Los ISBN se sacan de la misma plantilla que el índice de capítulos porque
    son la mejor pista para encontrar la portada del tankōbon cuando MangaDex
    no la tiene (ver `volume_covers`): `ISBN` es la edición original japonesa
    y `LicensedISBN` la traducida (Viz en inglés).
    """
    # (volumen, explícitos, nº entradas, ISBNs)
    entries: list[tuple[str, list[str], int, dict[str, str | None]]] = []
    for tpl in mw.parse(wikitext).filter_templates():
        if tpl.name.strip().lower().replace("_", " ") != _TEMPLATE_NAME:
            continue
        if not tpl.has("VolumeNumber"):
            continue
        vol = _first_number(tpl.get("VolumeNumber").value)
        if vol is None:
            continue
        isbns = {
            "original": _isbn(tpl.get("ISBN").value) if tpl.has("ISBN") else None,
            "licensed": _isbn(tpl.get("LicensedISBN").value) if tpl.has("LicensedISBN") else None,
        }
        explicit: list[str] = []
        items = 0
        # Ordenado por número de columna: ChapterListCol1 antes que Col2, que
        # es el orden en que se leen los capítulos del tomo. Numérico, no
        # alfabético: "Col10" va después de "Col2", no antes.
        params = [p for p in tpl.params if str(p.name).strip().lower().startswith("chapterlist")]
        params.sort(key=lambda p: float(_first_number(str(p.name)) or 0))
        for param in params:
            nums, count = _chapters_from_list_field(param.value)
            explicit += nums
            items += count
        if items:
            entries.append((fmt_num(vol), explicit, items, isbns))

    if not entries:
        return {}, {}, [], 0

    # Si NINGÚN tomo trae números, se reconstruyen contando entradas de forma
    # acumulada: es la única manera de mapear series como Sakamoto Days, cuyo
    # índice solo lista títulos.
    #
    # Si algunos tomos SÍ los traen (Berserk numera desde el tomo 5, porque en
    # la edición japonesa los episodios anteriores no llevan número), no se
    # inventa nada: inferir chocaría con la numeración real. Esos tomos se
    # reportan para que el usuario los complete a mano.
    infer_all = not any(explicit for _vol, explicit, _items, _isbns in entries)

    volumes: dict[str, list[str]] = {}
    isbns_by_volume: dict[str, dict[str, str | None]] = {}
    unnumbered: list[str] = []
    extras = 0
    cursor = 0
    for vol, explicit, items, isbns in entries:
        if any(isbns.values()):
            isbns_by_volume[vol] = isbns
        if explicit:
            _merge(volumes, vol, explicit)
            cursor = max([cursor] + [int(float(c)) for c in explicit if is_num(c)])
            # Entradas del tomo que no llevan número: casi siempre omakes o
            # capítulos "Bonus". No se pueden mapear por número, pero conviene
            # decir cuántos hay porque suelen ser los `x.5` descargados.
            extras += max(0, items - len(explicit))
        elif infer_all:
            inferred = [fmt_num(cursor + i + 1) for i in range(items)]
            _merge(volumes, vol, inferred)
            cursor += items
        else:
            unnumbered.append(vol)
    return volumes, isbns_by_volume, unnumbered, extras


def _parse_lists(wikitext: str) -> list[dict]:
    """Una entrada por cada tabla de tomos del artículo.

    Hace falta separarlas: un mismo artículo puede documentar la serie
    principal y un spin-off, cada uno con su propia numeración de tomos que
    empieza en 1. `List of Blue Lock chapters` incluye «Blue Lock: Episode
    Nagi», y fusionarlos daba tomos con capítulos de las dos series.

    Cada tabla arranca con `{{Graphic novel list/header}}`, así que se corta
    por ahí y se etiqueta con el último encabezado de sección anterior.
    """
    starts = [m.start() for m in re.finditer(r"\{\{\s*Graphic novel list/header", wikitext, re.I)]
    if not starts:
        return []
    bounds = starts + [len(wikitext)]

    lists = []
    for start, end in zip(starts, bounds[1:]):
        headings = _HEADING.findall(wikitext[:start])
        title = _clean(headings[-1]) if headings else ""
        volumes, isbns, unnumbered, extras = _parse_chunk(wikitext[start:end])
        if volumes:
            lists.append(
                {
                    "title": title,
                    "volumes": volumes,
                    "isbns": isbns,
                    "unnumbered": unnumbered,
                    "extras": extras,
                }
            )
    return lists


def _wikitext_sync(page: str) -> str:
    payload = _api({"action": "parse", "page": page, "prop": "wikitext", "redirects": 1})
    parse = payload.get("parse")
    if not parse or "wikitext" not in parse:
        raise WikipediaError(f"El artículo {page!r} no existe en Wikipedia")
    return parse["wikitext"]


def _subarticle_titles(page: str, wikitext: str) -> list[str]:
    """Subartículos de una serie partida por rangos de capítulo.

    `List of One Piece chapters` no lleva ninguna tabla: es un índice que
    enlaza a `List of One Piece chapters (1–186)`, `(187–388)`... Se detectan
    por prefijo del propio título más un paréntesis.
    """
    prefix = page.rstrip() + " ("
    seen: list[str] = []
    for link in mw.parse(wikitext).filter_wikilinks():
        title = str(link.title).strip()
        if title.startswith(prefix) and title not in seen:
            seen.append(title)
    return seen[:_MAX_SUBARTICLES]


def _describe(volumes: dict[str, list[str]]) -> int:
    return sum(len(v) for v in volumes.values())


def _is_coherent(volumes: dict[str, list[str]]) -> bool:
    """¿La numeración de capítulos es continua a lo largo de toda la obra?

    Un índice de tankōbon nunca repite un número de capítulo entre tomos. Las
    novelas ligeras sí: cada volumen numera sus capítulos desde 1. Si el
    artículo documenta las dos cosas (`List of The Apothecary Diaries
    volumes` trae novela y manga), esto es lo que las distingue -- y el manga
    es el único de los dos que sirve para mapear capítulos descargados.
    """
    flat = [c for chapters in volumes.values() for c in chapters]
    return len(flat) == len(set(flat))


def _pick_list(lists: list[dict]) -> int:
    """Índice de la tabla que se usa por defecto.

    Primero las coherentes (ver `_is_coherent`), y entre ellas la más larga:
    en los artículos con spin-off la serie principal siempre tiene más
    capítulos que el spin-off.
    """
    return max(
        range(len(lists)),
        key=lambda i: (_is_coherent(lists[i]["volumes"]), _describe(lists[i]["volumes"])),
    )


def _volume_map_sync(page: str, list_index: int | None) -> dict:
    wikitext = _wikitext_sync(page)
    lists = _parse_lists(wikitext)
    sources = [page]
    warnings: list[str] = []

    if not lists:
        # Serie partida en subartículos: cada uno aporta un tramo de tomos de
        # la MISMA serie, así que aquí sí se fusionan.
        merged: dict[str, list[str]] = {}
        merged_isbns: dict[str, dict[str, str | None]] = {}
        unnumbered: list[str] = []
        extras = 0
        subs = _subarticle_titles(page, wikitext)
        for sub in subs:
            try:
                for part in _parse_lists(_wikitext_sync(sub)):
                    for vol, chapters in part["volumes"].items():
                        _merge(merged, vol, chapters)
                    merged_isbns.update(part["isbns"])
                    unnumbered += part["unnumbered"]
                    extras += part["extras"]
            except WikipediaError as e:
                # No se silencia: un subartículo perdido son tomos perdidos.
                warnings.append(f"No se pudo leer el subartículo {sub!r}: {e}")
                continue
            sources.append(sub)
        if merged:
            lists = [
                {
                    "title": page,
                    "volumes": merged,
                    "isbns": merged_isbns,
                    "unnumbered": unnumbered,
                    "extras": extras,
                }
            ]

    if not lists:
        raise WikipediaError(
            f"El artículo {page!r} no tiene índice de capítulos por tomo "
            "(puede que solo liste fechas e ISBN de cada tomo)"
        )

    if list_index is None:
        list_index = _pick_list(lists)
    if not 0 <= list_index < len(lists):
        raise WikipediaError(f"El artículo {page!r} solo tiene {len(lists)} tabla(s) de tomos")

    chosen = lists[list_index]
    volumes = chosen["volumes"]
    if chosen["unnumbered"]:
        warnings.append(
            "Wikipedia no numera los capítulos de estos tomos, así que quedan vacíos: "
            + ", ".join(chosen["unnumbered"])
            + ". Añádelos a mano si los tienes descargados."
        )
    if chosen["extras"]:
        warnings.append(
            f"El índice incluye {chosen['extras']} entrada(s) sin número (omakes, capítulos «Bonus»). "
            "No se pueden mapear por número, pero si los tienes descargados como x.5 la asignación "
            "por rango los mete en su tomo."
        )
    if not _is_coherent(volumes):
        warnings.append(
            f"La tabla {chosen['title'] or '(sin título)'!r} repite números de capítulo entre tomos: "
            "puede ser una lista de novela ligera, donde cada volumen numera desde 1. Revisa el mapeo."
        )
    return {
        "page": page,
        "url": _page_url(page),
        "sources": sources,
        "list_index": list_index,
        "list_title": chosen["title"],
        # Para que el frontend pueda ofrecer las demás tablas del artículo
        # (spin-offs) sin volver a pedir nada.
        "available_lists": [
            {
                "index": i,
                "title": lst["title"],
                "volumes": len(lst["volumes"]),
                "chapters": _describe(lst["volumes"]),
                "coherent": _is_coherent(lst["volumes"]),
            }
            for i, lst in enumerate(lists)
        ],
        "warnings": warnings,
        "volumes": {vol: volumes[vol] for vol in sorted(volumes, key=volume_sort_key)},
        # ISBN por tomo: no se usa para mapear capítulos, solo para buscar la
        # portada del tankōbon cuando MangaDex no la tiene (`volume_covers`).
        "isbns": chosen["isbns"],
    }


async def get_volume_map(page: str, list_index: int | None = None) -> dict:
    return await asyncio.to_thread(
        _cached, f"map:{page}:{list_index}", lambda: _volume_map_sync(page, list_index)
    )
