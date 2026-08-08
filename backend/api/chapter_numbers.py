"""Normalización de números de capítulo y volumen.

Vive aparte porque tres módulos necesitan exactamente la misma convención y
si se separan el mapeo deja de encajar en silencio:

- `suwayomi_client` devuelve `chapter_number` como float.
- `wikipedia_volumes` y `mangadex_search` los leen como texto de fuentes
  externas (`"001"`, `"15.5"`, `"7"`).
- `volume_bundler` los usa como claves de diccionario para cruzar ambos.

`fmt_num` es el formato canónico de esas claves: entero sin decimal cuando el
número es entero, y con decimal cuando no ("7" y "15.5", nunca "7.0" ni "007").
"""


def is_num(x: str) -> bool:
    try:
        float(x)
        return True
    except (TypeError, ValueError):
        return False


def fmt_num(n: float | str) -> str:
    f = float(n)
    return str(int(f)) if f == int(f) else str(f)


def chapter_sort_key(x: str) -> float:
    """Los capítulos no numéricos van al final en vez de reventar el sort."""
    return float(x) if is_num(x) else float("inf")


def volume_sort_key(vol: str):
    """Los volúmenes numéricos primero y en orden; el resto, alfabético."""
    return (0, float(vol), "") if is_num(vol) else (1, 0.0, str(vol))
