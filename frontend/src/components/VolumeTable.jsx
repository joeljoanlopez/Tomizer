import { expandRanges } from "../lib/chapters";
import { Button, TextInput } from "./ui";

/**
 * Tabla editable de tomos.
 *
 * Es editable a propósito: ninguna fuente acierta siempre, y corregir un tomo
 * aquí es mucho más rápido que rehacer el mapeo entero. Lo que quede en estos
 * campos es literalmente lo que se empaqueta.
 */
export function VolumeTable({ rows, onChange, loading }) {
  const update = (index, patch) =>
    onChange(rows.map((row, i) => (i === index ? { ...row, ...patch } : row)));

  const total = rows.reduce((sum, row) => sum + expandRanges(row.text).length, 0);

  if (loading) {
    return <p className="text-sm text-[--color-ink-soft]">Calculando tomos…</p>;
  }

  if (rows.length === 0) {
    return (
      <p className="text-sm text-[--color-ink-soft]">
        Todavía no hay tomos. Elige una fuente o añádelos a mano.
      </p>
    );
  }

  return (
    <div className="space-y-3">
      <div className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead>
            <tr className="border-b border-[--color-line] text-left text-xs uppercase tracking-wide text-[--color-ink-soft]">
              <th scope="col" className="w-24 pb-2 pr-3 font-medium">Tomo</th>
              <th scope="col" className="pb-2 pr-3 font-medium">Capítulos</th>
              <th scope="col" className="w-16 pb-2 pr-3 text-right font-medium">Nº</th>
              <th scope="col" className="w-10 pb-2"><span className="sr-only">Quitar</span></th>
            </tr>
          </thead>
          <tbody className="divide-y divide-[--color-line]">
            {rows.map((row, index) => (
              <tr key={index}>
                <td className="py-1.5 pr-3">
                  <TextInput
                    aria-label={`Número del tomo ${index + 1}`}
                    value={row.volume}
                    onChange={(event) => update(index, { volume: event.target.value })}
                    className="font-mono"
                  />
                </td>
                <td className="py-1.5 pr-3">
                  <TextInput
                    aria-label={`Capítulos del tomo ${row.volume || index + 1}`}
                    value={row.text}
                    onChange={(event) => update(index, { text: event.target.value })}
                    className="font-mono"
                  />
                </td>
                <td className="py-1.5 pr-3 text-right tabular-nums text-[--color-ink-soft]">
                  {expandRanges(row.text).length}
                </td>
                <td className="py-1.5">
                  <Button
                    variant="ghost"
                    type="button"
                    aria-label={`Quitar el tomo ${row.volume || index + 1}`}
                    onClick={() => onChange(rows.filter((_, i) => i !== index))}
                  >
                    ✕
                  </Button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <div className="flex items-center justify-between gap-3">
        <Button
          type="button"
          onClick={() => onChange([...rows, { volume: "", text: "" }])}
        >
          Añadir tomo
        </Button>
        <p className="text-sm text-[--color-ink-soft]">
          {rows.length} tomos · {total} capítulos mapeados
        </p>
      </div>
    </div>
  );
}
