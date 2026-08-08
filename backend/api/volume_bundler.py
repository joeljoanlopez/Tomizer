"""Empaquetador de volúmenes.

Suwayomi descarga por capítulo, no por volumen (el propio storage backend
de Tachidesk no tiene concepto de "volumen"). Este módulo junta los
capítulos que Suwayomi ya tiene descargados de un manga en un `.cbz` por
volumen -- con portada y `ComicInfo.xml` -- usando, por orden de preferencia:

1. El índice oficial de tomos que publica Wikipedia (ver
   `wikipedia_volumes`): es el sumario del tankōbon real, referenciado a la
   web de la editorial.
2. El mapeo capítulo→volumen de `/manga/{id}/aggregate` de MangaDex, como
   respaldo cuando Wikipedia no documenta la serie. Poco fiable: lo etiqueta
   cada grupo de scanlation al subir el capítulo, así que suele estar
   incompleto.
3. Un mapeo manual introducido por el usuario, cuando ninguna de las dos
   fuentes tiene el título.

Nunca se descarga nada nuevo ni se toca/borra lo que Suwayomi ya tiene: los
capítulos y páginas se leen de la propia API de Suwayomi (ver
`suwayomi_client`), nunca del disco directamente, así que este módulo no
depende de cómo Suwayomi organice sus carpetas internamente.
"""

import asyncio
import re
import zipfile
from collections.abc import Callable
from pathlib import Path
from xml.sax.saxutils import escape

from . import mangadex_search, suwayomi_client, volume_covers, wikipedia_volumes
from .chapter_numbers import chapter_sort_key as _chapter_num_sort_key
from .chapter_numbers import fmt_num as _fmt_num
from .chapter_numbers import is_num as _is_num
from .chapter_numbers import volume_sort_key as _volume_sort_key
from .settings import MANGA_OUT_DIR

_INVALID_FILENAME_CHARS = re.compile(r'[\\/:*?"<>|]')

SOURCE_WIKIPEDIA = "wikipedia"
SOURCE_MANGADEX = "mangadex"
SOURCE_MANUAL = "manual"


class VolumeBundlerError(Exception):
    pass


def parse_manual_ranges(spec: str) -> dict[str, set[str]]:
    """Formato: `"1:1-7;2:8-15,15.5;3:16"` -> `{"1": {"1",...,"7"}, ...}`."""
    volume_map: dict[str, set[str]] = {}
    for part in spec.split(";"):
        part = part.strip()
        if not part:
            continue
        vol, sep, rng = part.partition(":")
        vol, rng = vol.strip(), rng.strip()
        if not sep or not vol or not rng:
            raise VolumeBundlerError(f"Rango mal formado (se esperaba 'volumen:rango'): {part!r}")

        chapters: set[str] = set()
        for piece in rng.split(","):
            piece = piece.strip()
            if not piece:
                continue
            if "-" in piece:
                start, _, end = piece.partition("-")
                try:
                    start_f, end_f = float(start), float(end)
                except ValueError:
                    raise VolumeBundlerError(f"Rango numérico inválido: {piece!r}") from None
                n = start_f
                while n <= end_f + 1e-9:
                    chapters.add(_fmt_num(n))
                    n += 1
            else:
                try:
                    chapters.add(_fmt_num(float(piece)))
                except ValueError:
                    raise VolumeBundlerError(f"Número de capítulo inválido: {piece!r}") from None
        volume_map[vol] = chapters
    return volume_map


async def mangadex_volume_map(manga_id: str, language: str = "en") -> dict[str, list[str]]:
    """Mapeo de MangaDex, normalizado igual que el de Wikipedia.

    Los capítulos que MangaDex deja sin volumen van al pseudo-volumen
    "none" y aquí se descartan, porque no se puede saber a qué tomo
    pertenecen. Antes esto pasaba en silencio; ahora quien llama compara el
    total con los capítulos descargados y avisa (ver `main.volumes_map`).
    """
    try:
        info = await mangadex_search.get_manga_chapter_info(manga_id, language)
    except mangadex_search.SearchError as e:
        raise VolumeBundlerError(str(e)) from e

    volume_map: dict[str, list[str]] = {}
    for vol in info["volumes"]:
        label = vol["volume"]
        if label == "none" or not vol["chapters"]:
            continue
        key = _fmt_num(label) if _is_num(label) else label
        volume_map[key] = sorted(vol["chapters"], key=_chapter_num_sort_key)
    return volume_map


async def resolve_volume_map(
    source: str,
    *,
    ref: str | None = None,
    language: str = "en",
    list_index: int | None = None,
) -> dict:
    """Devuelve `{"volumes": {vol: [caps]}, ...}` para la fuente pedida.

    Único punto donde se decide de dónde sale el mapeo, para que la vista
    previa que ve el usuario y lo que se empaqueta salgan del mismo sitio.
    """
    if source == SOURCE_WIKIPEDIA:
        if not ref:
            raise VolumeBundlerError("Falta el artículo de Wikipedia")
        try:
            data = await wikipedia_volumes.get_volume_map(ref, list_index)
        except wikipedia_volumes.WikipediaError as e:
            raise VolumeBundlerError(str(e)) from e
        return {**data, "source": SOURCE_WIKIPEDIA, "ref": ref}

    if source == SOURCE_MANGADEX:
        if not ref:
            raise VolumeBundlerError("Falta el id de MangaDex")
        volumes = await mangadex_volume_map(ref, language)
        if not volumes:
            raise VolumeBundlerError(
                "MangaDex no tiene ningún capítulo con volumen asignado para este título "
                f"en el idioma {language!r}. Prueba con Wikipedia o con un rango manual."
            )
        return {
            "source": SOURCE_MANGADEX,
            "ref": ref,
            "url": f"https://mangadex.org/title/{ref}",
            "warnings": [],
            "volumes": volumes,
        }

    if source == SOURCE_MANUAL:
        volumes = parse_manual_ranges(ref or "")
        return {
            "source": SOURCE_MANUAL,
            "ref": None,
            "url": None,
            "warnings": [],
            "volumes": {v: sorted(chs, key=_chapter_num_sort_key) for v, chs in volumes.items()},
        }

    raise VolumeBundlerError(f"Fuente de mapeo desconocida: {source!r}")


def bucket_by_range(
    volume_map: dict[str, set[str] | list[str]], chapter_numbers: list[str]
) -> dict[str, set[str]]:
    """Reasigna capítulos al tomo cuyo rango [primero, último] los contiene.

    Sin esto, cruzar el conjunto exacto de la fuente contra lo descargado
    pierde todo lo que la fuente no lista: los capítulos extra (`15.5`,
    `22.1`, omakes) y los que falten por un hueco de la fuente. Cuentan como
    capítulos "no asignados" y nunca entran en ningún `.cbz`.

    Los capítulos por debajo del primer tomo o por encima del último NO se
    fuerzan al tomo más cercano: se dejan fuera a propósito (típicamente son
    one-shots o capítulos aún no recopilados) y quien llama los reporta.
    """
    ranges = []
    for vol, chapters in volume_map.items():
        nums = sorted((c for c in chapters if _is_num(c)), key=float)
        if nums:
            ranges.append((float(nums[0]), float(nums[-1]), vol))
    ranges.sort()

    out: dict[str, set[str]] = {vol: set(chapters) for vol, chapters in volume_map.items()}
    if not ranges:
        return out

    for num in chapter_numbers:
        if not _is_num(num):
            continue
        value = float(num)
        for i, (start, end, vol) in enumerate(ranges):
            if start <= value <= end:
                out[vol].add(_fmt_num(value))
                break
            # Hueco entre dos tomos: se lo queda el anterior, que es donde
            # caen los extras publicados entre tomo y tomo (p.ej. 15.5).
            if value < start:
                if i > 0:
                    out[ranges[i - 1][2]].add(_fmt_num(value))
                break
    return out


def _safe_filename(name: str) -> str:
    return _INVALID_FILENAME_CHARS.sub("_", name).strip()


_EXT_BY_CONTENT_TYPE = {
    "image/jpeg": ".jpg",
    "image/png": ".png",
    "image/webp": ".webp",
    "image/gif": ".gif",
    "image/avif": ".avif",
}


def _ext_for_content_type(content_type: str) -> str:
    return _EXT_BY_CONTENT_TYPE.get((content_type or "").split(";")[0].strip().lower(), ".jpg")


# El `!` (0x21) ordena antes que cualquier dígito, que es como Kavita, Komga y
# Calibre eligen qué imagen del `.cbz` es la portada: la primera por nombre.
COVER_NAME = "!0000_cover.jpg"


_SOURCE_LABELS = {
    SOURCE_WIKIPEDIA: "índice oficial de tomos (Wikipedia)",
    SOURCE_MANGADEX: "volúmenes etiquetados en MangaDex",
    SOURCE_MANUAL: "rango introducido a mano",
}


def _comic_info_xml(
    *,
    manga: dict,
    volume: str,
    page_count: int,
    language: str,
    mangadex_id: str | None,
    map_source: str | None = None,
    map_ref: str | None = None,
) -> bytes:
    web_url = f"https://mangadex.org/title/{mangadex_id}" if mangadex_id else (manga.get("real_url") or "")
    parts = ['<?xml version="1.0" encoding="utf-8"?>', "<ComicInfo>"]
    parts.append(f"  <Series>{escape(manga['title'])}</Series>")
    parts.append(f"  <Volume>{escape(str(volume))}</Volume>")
    parts.append(f"  <Number>{escape(str(volume))}</Number>")
    if manga.get("description"):
        parts.append(f"  <Summary>{escape(manga['description'])}</Summary>")
    if manga.get("author"):
        parts.append(f"  <Writer>{escape(manga['author'])}</Writer>")
    if manga.get("artist"):
        parts.append(f"  <Penciller>{escape(manga['artist'])}</Penciller>")
    if manga.get("genres"):
        parts.append(f"  <Genre>{escape(', '.join(manga['genres']))}</Genre>")
    if language:
        parts.append(f"  <LanguageISO>{escape(language)}</LanguageISO>")
    if web_url:
        parts.append(f"  <Web>{escape(web_url)}</Web>")
    if map_source:
        # Queda registrado de dónde salió el reparto de capítulos, que es lo
        # primero que se quiere saber si un tomo sale con capítulos raros.
        note = f"Capítulos asignados según {_SOURCE_LABELS.get(map_source, map_source)}"
        if map_ref:
            note += f": {map_ref}"
        parts.append(f"  <Notes>{escape(note)}</Notes>")
    parts.append(f"  <PageCount>{page_count}</PageCount>")
    parts.append("  <Manga>YesAndRightToLeft</Manga>")
    parts.append("</ComicInfo>")
    return "\n".join(parts).encode("utf-8")


async def _write_volume_cbz(
    *,
    manga: dict,
    chapters: list[dict],
    cover_jpeg: bytes | None,
    volume: str,
    language: str,
    mangadex_id: str | None,
    map_source: str | None,
    map_ref: str | None,
    dest: Path,
    log: Callable[[str], None],
) -> int:
    page_i = 0
    tmp_dest = dest.with_suffix(".cbz.tmp")
    try:
        with zipfile.ZipFile(tmp_dest, "w", zipfile.ZIP_DEFLATED) as zf:
            if cover_jpeg:
                zf.writestr(COVER_NAME, cover_jpeg)

            for ch in chapters:
                log(f"  Volumen {volume}: capítulo {_fmt_num(ch['chapter_number'])} ({ch['page_count']} páginas)...")
                for page_idx in range(ch["page_count"]):
                    data, content_type = await suwayomi_client.fetch_page_bytes(
                        manga["id"], ch["source_order"], page_idx
                    )
                    page_i += 1
                    zf.writestr(f"{page_i:04d}{_ext_for_content_type(content_type)}", data)

            comic_info = _comic_info_xml(
                manga=manga,
                volume=volume,
                # La portada también es una imagen del zip, así que cuenta como
                # página: sin el +1, `PageCount` iba desfasado en 1.
                page_count=page_i + (1 if cover_jpeg else 0),
                language=language,
                mangadex_id=mangadex_id,
                map_source=map_source,
                map_ref=map_ref,
            )
            zf.writestr("ComicInfo.xml", comic_info)
    except Exception:
        tmp_dest.unlink(missing_ok=True)
        raise
    tmp_dest.replace(dest)
    return page_i


async def bundle_manga_volumes(
    manga_id: int,
    volume_map: dict[str, set[str]],
    *,
    mangadex_id: str | None = None,
    language: str = "en",
    map_source: str | None = None,
    map_ref: str | None = None,
    list_index: int | None = None,
    exact_match: bool = False,
    log: Callable[[str], None] = lambda line: None,
) -> dict:
    if not volume_map:
        raise VolumeBundlerError("El mapeo de volúmenes está vacío")

    try:
        manga = await suwayomi_client.get_manga(manga_id)
    except suwayomi_client.SuwayomiError as e:
        raise VolumeBundlerError(str(e)) from e

    mangadex_id = mangadex_id or manga.get("mangadex_id")

    try:
        chapters = await suwayomi_client.get_downloaded_chapters(manga_id)
    except suwayomi_client.SuwayomiError as e:
        raise VolumeBundlerError(str(e)) from e

    by_num: dict[str, dict] = {}
    unmatched = []
    for ch in chapters:
        num = ch["chapter_number"]
        if num is None or num < 0:
            unmatched.append(ch["name"])
            continue
        by_num[_fmt_num(num)] = ch

    log(f"{manga['title']}: {len(by_num)} capítulo(s) descargado(s) en Suwayomi.")
    if map_source:
        log(f"Mapeo capítulo→volumen: {map_source}" + (f" ({map_ref})" if map_ref else ""))

    if not exact_match:
        before = sum(len(v) for v in volume_map.values())
        volume_map = bucket_by_range(volume_map, sorted(by_num, key=_chapter_num_sort_key))
        added = sum(len(v) for v in volume_map.values()) - before
        if added > 0:
            log(f"{added} capítulo(s) extra asignados por rango (no estaban en el índice de la fuente).")

    resolver = await volume_covers.build_resolver(
        manga=manga,
        mangadex_id=mangadex_id,
        language=language,
        map_source=map_source,
        map_ref=map_ref,
        list_index=list_index,
        log=log,
    )

    out_dir = Path(MANGA_OUT_DIR) / _safe_filename(manga["title"])
    out_dir.mkdir(parents=True, exist_ok=True)

    results = []
    used_chapters: set[str] = set()
    for vol in sorted(volume_map.keys(), key=_volume_sort_key):
        wanted = sorted(volume_map[vol], key=_chapter_num_sort_key)
        chs: list[dict] = []
        missing: list[str] = []
        for num in wanted:
            ch = by_num.get(num)
            if ch is None:
                missing.append(num)
            else:
                chs.append(ch)
                used_chapters.add(num)

        if not chs:
            results.append({"volume": vol, "status": "sin_capitulos", "missing": missing})
            log(f"Volumen {vol}: ningún capítulo descargado todavía, se omite.")
            continue

        dest = out_dir / f"{_safe_filename(manga['title'])} Vol. {vol}.cbz"
        log(f"Volumen {vol}: empaquetando {len(chs)} capítulo(s) -> {dest.name}")
        # Una portada por tomo, resuelta aquí dentro: sacarla del bucle era lo
        # que hacía que todos los volúmenes salieran con la misma imagen.
        cover_jpeg, cover_source = await resolver.cover_for(vol)
        log(f"Volumen {vol}: portada {cover_source}")
        page_count = await _write_volume_cbz(
            manga=manga,
            chapters=chs,
            cover_jpeg=cover_jpeg,
            volume=vol,
            language=language,
            mangadex_id=mangadex_id,
            map_source=map_source,
            map_ref=map_ref,
            dest=dest,
            log=log,
        )
        results.append(
            {
                "volume": vol,
                "status": "ok" if not missing else "incompleto",
                "output": str(dest),
                "pages": page_count,
                "missing": missing,
                "cover_source": cover_source,
            }
        )

    leftover = sorted(set(by_num) - used_chapters, key=_chapter_num_sort_key)
    if leftover:
        log(f"Capítulos descargados que no caen en ningún tomo: {', '.join(leftover)}")
    if unmatched:
        log(f"Capítulos sin número reconocible, no empaquetados: {', '.join(unmatched)}")
    return {
        "manga_title": manga["title"],
        "map_source": map_source,
        "map_ref": map_ref,
        "volumes": results,
        "unmatched_chapters": unmatched,
        "chapters_not_in_any_volume": leftover,
    }


# --------------------------------------------------------------------------
# Reemplazo de portadas en volúmenes ya generados
# --------------------------------------------------------------------------

_PAGE_COUNT_TAG = re.compile(rb"<PageCount>\s*\d+\s*</PageCount>")


def _with_page_count(comic_info: bytes, page_count: int) -> bytes:
    """Actualiza `<PageCount>` sin regenerar el XML.

    Reescribirlo entero perdería los campos que tuviera el `.cbz` original y
    que no se puedan reconstruir aquí (p.ej. el `<Notes>` de una fuente de
    mapeo que ya no se conoce), así que se toca solo lo que cambia.
    """
    replacement = f"<PageCount>{page_count}</PageCount>".encode()
    return _PAGE_COUNT_TAG.sub(replacement, comic_info, count=1)


def _replace_cover_in_cbz(path: Path, cover_jpeg: bytes) -> None:
    """Sustituye la portada del `.cbz` conservando el resto tal cual.

    Zip no permite reemplazar una entrada in situ, así que se reescribe a un
    `.tmp` y se hace `replace()` al final -- mismo patrón atómico que
    `_write_volume_cbz`: si algo falla a mitad, el `.cbz` original sigue
    intacto.
    """
    tmp_dest = path.with_suffix(".cbz.tmp")
    try:
        with zipfile.ZipFile(path) as src:
            entries = [i for i in src.infolist() if i.filename != COVER_NAME]
            page_count = 1 + sum(1 for i in entries if i.filename != "ComicInfo.xml")
            with zipfile.ZipFile(tmp_dest, "w", zipfile.ZIP_DEFLATED) as dst:
                dst.writestr(COVER_NAME, cover_jpeg)
                for info in entries:
                    data = src.read(info.filename)
                    if info.filename == "ComicInfo.xml":
                        data = _with_page_count(data, page_count)
                    dst.writestr(info, data)
    except Exception:
        tmp_dest.unlink(missing_ok=True)
        raise
    tmp_dest.replace(path)


async def refresh_volume_covers(
    manga_id: int,
    *,
    mangadex_id: str | None = None,
    language: str = "en",
    map_source: str | None = None,
    map_ref: str | None = None,
    list_index: int | None = None,
    log: Callable[[str], None] = lambda line: None,
) -> dict:
    """Rehace solo la portada de los `.cbz` ya generados.

    Existe porque volver a empaquetar significa redescargar todas las páginas
    de Suwayomi -- horas para una serie larga -- cuando lo único que cambia es
    una imagen por tomo.
    """
    try:
        manga = await suwayomi_client.get_manga(manga_id)
    except suwayomi_client.SuwayomiError as e:
        raise VolumeBundlerError(str(e)) from e

    mangadex_id = mangadex_id or manga.get("mangadex_id")
    title = _safe_filename(manga["title"])
    out_dir = Path(MANGA_OUT_DIR) / title
    if not out_dir.is_dir():
        raise VolumeBundlerError(f"No hay ningún volumen generado en {out_dir}")

    # Estricto a propósito: en el directorio de salida pueden convivir ficheros
    # de otras herramientas o de esquemas de nombre anteriores, y no se tocan.
    pattern = re.compile(rf"^{re.escape(title)} Vol\. (\d+(?:\.\d+)?)\.cbz$")
    found: list[tuple[str, Path]] = []
    skipped: list[str] = []
    for path in sorted(out_dir.iterdir()):
        if not path.is_file():
            continue
        match = pattern.match(path.name)
        if match:
            found.append((_fmt_num(match.group(1)), path))
        elif path.suffix.lower() in (".cbz", ".epub"):
            skipped.append(path.name)

    if not found:
        raise VolumeBundlerError(
            f"No se encontró ningún volumen con el nombre «{title} Vol. N.cbz» en {out_dir}"
        )

    log(f"{manga['title']}: {len(found)} volumen(es) ya generados en {out_dir}.")
    if skipped:
        log(f"Se ignoran {len(skipped)} fichero(s) que no siguen el esquema de nombres: {', '.join(skipped)}")

    resolver = await volume_covers.build_resolver(
        manga=manga,
        mangadex_id=mangadex_id,
        language=language,
        map_source=map_source,
        map_ref=map_ref,
        list_index=list_index,
        log=log,
    )

    results = []
    for vol, path in sorted(found, key=lambda item: _volume_sort_key(item[0])):
        cover_jpeg, cover_source = await resolver.cover_for(vol)
        if cover_jpeg is None:
            log(f"Volumen {vol}: sin portada disponible, se deja el fichero como estaba.")
            results.append({"volume": vol, "status": "sin_portada", "output": str(path)})
            continue
        try:
            await asyncio.to_thread(_replace_cover_in_cbz, path, cover_jpeg)
        except Exception as e:
            # Un cbz corrupto no debe abortar los demás.
            log(f"Volumen {vol}: ERROR al reescribir {path.name} ({e}), se deja como estaba.")
            results.append({"volume": vol, "status": "error", "output": str(path), "error": str(e)})
            continue
        log(f"Volumen {vol}: portada {cover_source} -> {path.name}")
        results.append(
            {"volume": vol, "status": "ok", "output": str(path), "cover_source": cover_source}
        )

    return {
        "manga_title": manga["title"],
        "map_source": map_source,
        "map_ref": map_ref,
        "volumes": results,
        "skipped_files": skipped,
    }
