import { useEffect, useRef, useState } from "react";
import { api } from "../lib/api";
import { Note, TextInput } from "./ui";

/**
 * Orden de las pestañas = orden de fiabilidad de las fuentes. Wikipedia es el
 * índice del tomo publicado; MangaDex lo etiquetan los grupos de scanlation y
 * suele estar incompleto; manual es el último recurso.
 */
const MODES = [
  { id: "wikipedia", label: "Wikipedia", hint: "Índice oficial del tomo publicado" },
  { id: "mangadex", label: "MangaDex", hint: "Etiquetas de los grupos de scanlation" },
  { id: "manual", label: "Manual", hint: "Rangos escritos a mano" },
];

/** Evita disparar una búsqueda por cada tecla. */
function useDebounced(value, delay = 350) {
  const [debounced, setDebounced] = useState(value);

  useEffect(() => {
    const timer = setTimeout(() => setDebounced(value), delay);
    return () => clearTimeout(timer);
  }, [value, delay]);

  return debounced;
}

function SearchResults({ results, onPick, renderItem }) {
  if (results.length === 0) return null;

  return (
    <ul className="mt-2 max-h-64 divide-y divide-[--color-line] overflow-y-auto rounded-lg border border-[--color-line]">
      {results.map((result, index) => (
        <li key={result.id || result.page || index}>
          <button
            type="button"
            onClick={() => onPick(result)}
            className="w-full px-3 py-2 text-left text-sm transition hover:bg-[--color-accent-soft]"
          >
            {renderItem(result)}
          </button>
        </li>
      ))}
    </ul>
  );
}

export function SourcePicker({
  mode,
  onModeChange,
  mapRef,
  onMapRefChange,
  language,
  onLanguageChange,
  mangadexId,
  onMangadexIdChange,
  manualRanges,
  onManualRangesChange,
  onLoadMap,
}) {
  const [wikiQuery, setWikiQuery] = useState("");
  const [wikiResults, setWikiResults] = useState([]);
  const [mdQuery, setMdQuery] = useState("");
  const [mdResults, setMdResults] = useState([]);

  const debouncedWiki = useDebounced(wikiQuery);
  const debouncedMd = useDebounced(mdQuery);
  const lastAutoRef = useRef(null);

  useEffect(() => {
    if (debouncedWiki.trim().length < 2) return setWikiResults([]);
    let cancelled = false;
    api
      .searchWikipedia(debouncedWiki)
      .then((data) => !cancelled && setWikiResults(data.results))
      .catch(() => !cancelled && setWikiResults([]));
    return () => {
      cancelled = true;
    };
  }, [debouncedWiki]);

  useEffect(() => {
    if (debouncedMd.trim().length < 2) return setMdResults([]);
    let cancelled = false;
    api
      .searchMangaDex(debouncedMd)
      .then((data) => !cancelled && setMdResults(data.results))
      .catch(() => !cancelled && setMdResults([]));
    return () => {
      cancelled = true;
    };
  }, [debouncedMd]);

  // Al elegir un artículo o un título se carga el mapeo solo: es lo que el
  // usuario quiere en el 100% de los casos y ahorra un clic.
  useEffect(() => {
    const key = `${mode}:${mapRef}`;
    if (mode !== "manual" && mapRef && lastAutoRef.current !== key) {
      lastAutoRef.current = key;
      onLoadMap();
    }
  }, [mode, mapRef, onLoadMap]);

  return (
    <div className="space-y-4">
      <div role="tablist" className="flex flex-wrap gap-2">
        {MODES.map((item) => (
          <button
            key={item.id}
            type="button"
            role="tab"
            aria-selected={mode === item.id}
            title={item.hint}
            onClick={() => onModeChange(item.id)}
            className={`rounded-lg px-3.5 py-2 text-sm font-medium transition
              ${
                mode === item.id
                  ? "bg-[--color-accent] text-white"
                  : "border border-[--color-line] hover:bg-[--color-accent-soft]"
              }`}
          >
            {item.label}
          </button>
        ))}
      </div>

      <p className="text-sm text-[--color-ink-soft]">
        {MODES.find((item) => item.id === mode)?.hint}
      </p>

      {mode === "wikipedia" && (
        <div>
          <label className="mb-1.5 block text-sm font-medium" htmlFor="wiki-search">
            Artículo de Wikipedia
          </label>
          <TextInput
            id="wiki-search"
            value={wikiQuery}
            onChange={(event) => setWikiQuery(event.target.value)}
            placeholder="Chainsaw Man"
          />
          {mapRef && (
            <Note>
              Usando <strong>{mapRef}</strong>
            </Note>
          )}
          <SearchResults
            results={wikiResults}
            onPick={(result) => {
              onMapRefChange(result.page);
              setWikiResults([]);
              setWikiQuery("");
            }}
            renderItem={(result) => (
              <>
                <span className="font-medium">{result.page}</span>
                <span className="mt-0.5 block text-xs text-[--color-ink-soft]">
                  {result.snippet}
                </span>
              </>
            )}
          />
        </div>
      )}

      {mode === "mangadex" && (
        <div>
          <label className="mb-1.5 block text-sm font-medium" htmlFor="md-search">
            Título en MangaDex
          </label>
          <TextInput
            id="md-search"
            value={mdQuery}
            onChange={(event) => setMdQuery(event.target.value)}
            placeholder="Chainsaw Man"
          />
          {mapRef && (
            <Note>
              Usando el id <code className="font-mono text-xs">{mapRef}</code>
            </Note>
          )}
          <SearchResults
            results={mdResults}
            onPick={(result) => {
              onMangadexIdChange(result.id);
              onMapRefChange(result.id);
              setMdResults([]);
              setMdQuery("");
            }}
            renderItem={(result) => (
              <span className="flex items-center gap-3">
                {result.cover_url && (
                  <img src={result.cover_url} alt="" className="h-12 w-8 rounded object-cover" />
                )}
                <span>
                  <span className="font-medium">{result.title}</span>
                  <span className="mt-0.5 block text-xs text-[--color-ink-soft]">
                    {[result.year, result.status].filter(Boolean).join(" · ")}
                  </span>
                </span>
              </span>
            )}
          />
        </div>
      )}

      {mode === "manual" && (
        <div>
          <label className="mb-1.5 block text-sm font-medium" htmlFor="manual-ranges">
            Rangos
          </label>
          <TextInput
            id="manual-ranges"
            value={manualRanges}
            onChange={(event) => onManualRangesChange(event.target.value)}
            placeholder="1:1-7;2:8-15,15.5;3:16"
            className="font-mono"
          />
          <p className="mt-1.5 text-xs text-[--color-ink-soft]">
            <code>volumen:rango</code> separados por <code>;</code>. Los capítulos sueltos van
            con coma.
          </p>
        </div>
      )}

      <div className="grid gap-4 sm:grid-cols-2">
        <div>
          <label className="mb-1.5 block text-sm font-medium" htmlFor="language">
            Idioma
          </label>
          <TextInput
            id="language"
            value={language}
            onChange={(event) => onLanguageChange(event.target.value)}
            placeholder="en"
            className="font-mono"
          />
        </div>
        <div>
          <label className="mb-1.5 block text-sm font-medium" htmlFor="mangadex-id">
            Id de MangaDex <span className="font-normal text-[--color-ink-soft]">(portadas)</span>
          </label>
          <TextInput
            id="mangadex-id"
            value={mangadexId}
            onChange={(event) => onMangadexIdChange(event.target.value)}
            placeholder="se deduce si la fuente es MangaDex"
            className="font-mono text-xs"
          />
        </div>
      </div>
    </div>
  );
}
