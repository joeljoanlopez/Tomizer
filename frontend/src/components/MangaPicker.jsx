import { Panel } from "./ui";

export function MangaPicker({ manga, loading, selectedId, onSelect }) {
  return (
    <Panel
      title="Biblioteca"
      hint="Series con capítulos descargados en Suwayomi."
    >
      {loading && <p className="text-sm text-[--color-ink-soft]">Cargando…</p>}

      {!loading && manga.length === 0 && (
        <p className="text-sm text-[--color-ink-soft]">
          No hay ninguna serie con capítulos descargados.
        </p>
      )}

      <ul className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-6">
        {manga.map((item) => {
          const selected = item.id === selectedId;
          return (
            <li key={item.id}>
              <button
                type="button"
                onClick={() => onSelect(item)}
                aria-pressed={selected}
                className={`group w-full overflow-hidden rounded-lg border text-left transition
                  focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[--color-accent]
                  ${
                    selected
                      ? "border-[--color-accent] ring-2 ring-[--color-accent]/40"
                      : "border-[--color-line] hover:border-[--color-accent]"
                  }`}
              >
                <img
                  src={item.thumbnail_url}
                  alt=""
                  loading="lazy"
                  className="aspect-2/3 w-full bg-[--color-surface] object-cover"
                />
                <span className="block px-2.5 py-2">
                  <span className="line-clamp-2 text-sm font-medium">{item.title}</span>
                  <span className="mt-0.5 block text-xs text-[--color-ink-soft]">
                    {item.downloaded_chapters} capítulos
                  </span>
                </span>
              </button>
            </li>
          );
        })}
      </ul>
    </Panel>
  );
}
