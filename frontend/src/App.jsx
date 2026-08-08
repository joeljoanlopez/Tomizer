import { useCallback, useEffect, useMemo, useState } from "react";
import { api } from "./lib/api";
import { compactChapters, expandRanges, orphanChapters } from "./lib/chapters";
import { JobPanel } from "./components/JobPanel";
import { MangaPicker } from "./components/MangaPicker";
import { SourcePicker } from "./components/SourcePicker";
import { VolumeTable } from "./components/VolumeTable";
import { Button, Note, Panel } from "./components/ui";

const JOBS_POLL_MS = 4000;

export default function App() {
  const [manga, setManga] = useState([]);
  const [loadingManga, setLoadingManga] = useState(true);
  const [selected, setSelected] = useState(null);
  const [chapters, setChapters] = useState([]);

  const [mode, setMode] = useState("wikipedia");
  const [mapRef, setMapRef] = useState("");
  const [language, setLanguage] = useState("en");
  const [mangadexId, setMangadexId] = useState("");
  const [manualRanges, setManualRanges] = useState("");
  const [exactMatch, setExactMatch] = useState(false);

  const [mapInfo, setMapInfo] = useState(null);
  const [rows, setRows] = useState([]);
  const [loadingMap, setLoadingMap] = useState(false);
  const [mapError, setMapError] = useState("");

  const [submitting, setSubmitting] = useState(false);
  const [refreshingCovers, setRefreshingCovers] = useState(false);
  const [submitError, setSubmitError] = useState("");

  const [jobs, setJobs] = useState([]);
  const [activeJobId, setActiveJobId] = useState(null);

  useEffect(() => {
    api
      .listManga()
      .then((data) => setManga(data.manga))
      .catch((error) => setSubmitError(error.message))
      .finally(() => setLoadingManga(false));
  }, []);

  const refreshJobs = useCallback(
    () => api.jobs().then(setJobs).catch(() => {}),
    [],
  );

  useEffect(() => {
    refreshJobs();
    const timer = setInterval(refreshJobs, JOBS_POLL_MS);
    return () => clearInterval(timer);
  }, [refreshJobs]);

  async function selectManga(item) {
    setSelected(item);
    setRows([]);
    setMapInfo(null);
    setMapError("");
    setSubmitError("");

    const [detail, chapterList] = await Promise.all([
      api.mangaDetail(item.id),
      api.mangaChapters(item.id),
    ]);
    setChapters(chapterList.chapters);
    setMangadexId(detail.mangadex_id || "");

    // El título de la serie es la mejor conjetura para el artículo de
    // Wikipedia; si acierta, el usuario no tiene que buscar nada.
    if (mode === "wikipedia" && !mapRef) {
      try {
        const { results } = await api.searchWikipedia(item.title);
        if (results.length > 0) setMapRef(results[0].page);
      } catch {
        /* la búsqueda automática es una comodidad, no un requisito */
      }
    }
  }

  const loadMap = useCallback(
    async (listIndex = null) => {
      const ref = mode === "manual" ? manualRanges : mapRef;
      if (!ref) {
        setMapInfo(null);
        setRows([]);
        return;
      }

      setLoadingMap(true);
      setMapError("");
      try {
        const data = await api.volumeMap({ source: mode, ref, language, listIndex });
        setMapInfo(data);
        setRows(
          data.volumes.map((volume) => ({
            volume: volume.volume,
            text: compactChapters(volume.chapters),
          })),
        );
      } catch (error) {
        setMapError(error.message);
        setMapInfo(null);
        setRows([]);
      } finally {
        setLoadingMap(false);
      }
    },
    [mode, mapRef, manualRanges, language],
  );

  const orphans = useMemo(() => orphanChapters(chapters, rows), [chapters, rows]);

  /** Identifica serie y fuente. Lo comparten empaquetar y refrescar portadas. */
  function basePayload() {
    return {
      manga_id: selected.id,
      language: language || "en",
      mangadex_id: mangadexId || null,
      map_source: mode,
      map_ref: mode === "manual" ? null : mapRef,
      list_index: mapInfo ? mapInfo.list_index : null,
    };
  }

  async function submit(action, setBusy) {
    setSubmitError("");
    if (!selected) return setSubmitError("Elige una serie");

    setBusy(true);
    try {
      const job = await action();
      await refreshJobs();
      setActiveJobId(job.id);
    } catch (error) {
      setSubmitError(error.message);
    } finally {
      setBusy(false);
    }
  }

  function bundle() {
    const volumeMap = {};
    for (const row of rows) {
      const volume = String(row.volume).trim();
      const list = expandRanges(row.text);
      if (volume && list.length > 0) volumeMap[volume] = list;
    }

    if (Object.keys(volumeMap).length === 0) {
      setSubmitError(
        mode === "manual"
          ? "Introduce el rango manual y pulsa «Calcular tomos»"
          : "No hay ningún tomo con capítulos. Elige otra fuente o añade los tomos a mano.",
      );
      return;
    }

    submit(
      () => api.bundle({ ...basePayload(), exact_match: exactMatch, volume_map: volumeMap }),
      setSubmitting,
    );
  }

  return (
    <div className="mx-auto max-w-6xl space-y-6 px-4 py-8">
      <header>
        <h1 className="text-2xl font-semibold tracking-tight">tomizer</h1>
        <p className="mt-1 text-sm text-[--color-ink-soft]">
          Agrupa los capítulos descargados en un <code>.cbz</code> por tomo, con portada y
          metadatos.
        </p>
      </header>

      <MangaPicker
        manga={manga}
        loading={loadingManga}
        selectedId={selected?.id}
        onSelect={selectManga}
      />

      {selected && (
        <>
          <Panel
            title="Reparto capítulo → tomo"
            hint={`${selected.title} · ${chapters.length} capítulos descargados`}
            actions={
              mode === "manual" && (
                <Button type="button" onClick={() => loadMap()}>
                  Calcular tomos
                </Button>
              )
            }
          >
            <SourcePicker
              mode={mode}
              onModeChange={(next) => {
                setMode(next);
                setMapRef("");
                setRows([]);
                setMapInfo(null);
                setMapError("");
              }}
              mapRef={mapRef}
              onMapRefChange={setMapRef}
              language={language}
              onLanguageChange={setLanguage}
              mangadexId={mangadexId}
              onMangadexIdChange={setMangadexId}
              manualRanges={manualRanges}
              onManualRangesChange={setManualRanges}
              onLoadMap={loadMap}
            />
          </Panel>

          <Panel
            title="Tomos"
            hint="Puedes corregir cualquier fila: lo que quede aquí es lo que se empaqueta."
          >
            <div className="space-y-4">
              {mapError && <Note tone="error">{mapError}</Note>}

              {mapInfo?.warnings?.map((warning, index) => (
                <Note key={index} tone="warn">
                  {warning}
                </Note>
              ))}

              {mapInfo?.available_lists?.length > 1 && (
                <div className="flex flex-wrap items-center gap-2 text-sm">
                  <span className="text-[--color-ink-soft]">
                    El artículo tiene varias tablas:
                  </span>
                  {mapInfo.available_lists.map((list) => (
                    <Button
                      key={list.index}
                      type="button"
                      variant={list.index === mapInfo.list_index ? "primary" : "secondary"}
                      onClick={() => loadMap(list.index)}
                    >
                      {list.title || `Tabla ${list.index + 1}`} ({list.volumes} tomos)
                    </Button>
                  ))}
                </div>
              )}

              <VolumeTable rows={rows} onChange={setRows} loading={loadingMap} />

              {orphans.length > 0 && (
                <Note tone="warn">
                  Capítulos descargados que no entrarán en ningún tomo: {orphans.join(", ")}
                </Note>
              )}

              <label className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  checked={exactMatch}
                  onChange={(event) => setExactMatch(event.target.checked)}
                  className="size-4 rounded border-[--color-line] accent-[--color-accent]"
                />
                Solo los capítulos listados (no asignar extras por rango)
              </label>

              {submitError && <Note tone="error">{submitError}</Note>}

              <div className="flex flex-wrap gap-3">
                <Button variant="primary" type="button" disabled={submitting} onClick={bundle}>
                  {submitting ? "Generando…" : "Generar volúmenes"}
                </Button>
                <Button
                  type="button"
                  disabled={refreshingCovers}
                  onClick={() =>
                    submit(() => api.refreshCovers(basePayload()), setRefreshingCovers)
                  }
                >
                  {refreshingCovers ? "Actualizando…" : "Actualizar portadas"}
                </Button>
              </div>

              <p className="text-xs text-[--color-ink-soft]">
                «Actualizar portadas» rehace solo la imagen de portada de los volúmenes ya
                generados, sin volver a descargar las páginas.
              </p>
            </div>
          </Panel>
        </>
      )}

      <JobPanel jobs={jobs} activeJobId={activeJobId} onSelect={setActiveJobId} />
    </div>
  );
}
