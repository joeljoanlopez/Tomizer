/**
 * Formato compacto de una lista de capítulos:
 * `["1","2","3","7","15.5"]` -> `"1-3, 7, 15.5"`.
 *
 * Es lo que se muestra en el campo editable de cada tomo. `expandRanges` es la
 * vuelta, y ambas tienen que ser inversas la una de la otra porque el texto
 * que queda en el input es literalmente lo que se manda al backend.
 */
export function compactChapters(chapters) {
  const numbers = chapters
    .filter((c) => c !== "" && !Number.isNaN(Number(c)))
    .map(Number)
    .sort((a, b) => a - b);
  const rest = chapters.filter((c) => c !== "" && Number.isNaN(Number(c)));

  const parts = [];
  let i = 0;
  while (i < numbers.length) {
    let j = i;
    // Solo se comprimen tramos de enteros consecutivos; los decimales
    // (capítulos extra tipo 15.5) se listan sueltos para que se vean.
    while (
      j + 1 < numbers.length &&
      Number.isInteger(numbers[j + 1]) &&
      numbers[j + 1] === numbers[j] + 1
    ) {
      j++;
    }
    if (j - i >= 2) {
      parts.push(`${numbers[i]}-${numbers[j]}`);
    } else {
      for (let k = i; k <= j; k++) parts.push(String(numbers[k]));
    }
    i = j + 1;
  }

  return parts.concat(rest).join(", ");
}

export function expandRanges(text) {
  const out = [];
  for (const piece of String(text || "").split(",")) {
    const item = piece.trim();
    if (!item) continue;

    const range = item.match(/^(\d+(?:\.\d+)?)\s*-\s*(\d+(?:\.\d+)?)$/);
    if (range) {
      const a = Number(range[1]);
      const b = Number(range[2]);
      for (let n = Math.min(a, b); n <= Math.max(a, b) + 1e-9; n++) {
        out.push(String(n));
      }
    } else {
      out.push(item);
    }
  }

  return [...new Set(out)];
}

/**
 * Capítulos descargados que no entrarán en ningún tomo con el mapeo actual.
 * Se calcula en el cliente para avisar antes de lanzar un job de horas.
 */
export function orphanChapters(downloadedChapters, volumeRows) {
  const mapped = new Set(volumeRows.flatMap((row) => expandRanges(row.text)));

  return downloadedChapters
    .filter((chapter) => chapter.chapter_number != null && chapter.chapter_number >= 0)
    .map((chapter) => {
      const n = Number(chapter.chapter_number);
      return Number.isInteger(n) ? String(n) : String(n);
    })
    .filter((number) => !mapped.has(number));
}
