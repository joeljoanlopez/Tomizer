import { useEffect, useRef } from "react";
import { useJobLog } from "../hooks/useJobLog";
import { Panel, StatusBadge } from "./ui";

function LiveLog({ jobId, status }) {
  const { lines, streaming } = useJobLog(jobId, status);
  const boxRef = useRef(null);
  const pinnedRef = useRef(true);

  // Autoscroll solo si el usuario ya estaba abajo: si ha subido a leer algo,
  // arrastrarle de vuelta en cada línea nueva hace el log inservible.
  useEffect(() => {
    const box = boxRef.current;
    if (box && pinnedRef.current) box.scrollTop = box.scrollHeight;
  }, [lines]);

  return (
    <div
      ref={boxRef}
      onScroll={(event) => {
        const { scrollTop, scrollHeight, clientHeight } = event.currentTarget;
        pinnedRef.current = scrollHeight - scrollTop - clientHeight < 40;
      }}
      className="max-h-96 overflow-y-auto rounded-lg bg-[--color-surface] p-3
        font-mono text-xs leading-relaxed whitespace-pre-wrap"
      aria-live={streaming ? "polite" : "off"}
    >
      {lines.length === 0 ? (
        <span className="text-[--color-ink-soft]">Esperando salida…</span>
      ) : (
        lines.map((line, index) => <div key={index}>{line}</div>)
      )}
    </div>
  );
}

export function JobPanel({ jobs, activeJobId, onSelect }) {
  const active = jobs.find((job) => job.id === activeJobId);

  return (
    <div className="space-y-4">
      {active && (
        <Panel
          title="Log en vivo"
          hint={`${active.title} · ${active.kind === "covers" ? "portadas" : "empaquetado"}`}
          actions={<StatusBadge status={active.status} />}
        >
          <LiveLog jobId={active.id} status={active.status} />
          {active.error_message && (
            <p className="mt-3 rounded-lg border border-red-500/40 bg-red-500/10 px-3 py-2 text-sm">
              {active.error_message}
            </p>
          )}
        </Panel>
      )}

      <Panel title="Trabajos">
        {jobs.length === 0 ? (
          <p className="text-sm text-[--color-ink-soft]">Todavía no hay ninguno.</p>
        ) : (
          <ul className="divide-y divide-[--color-line]">
            {jobs.map((job) => (
              <li key={job.id}>
                <button
                  type="button"
                  onClick={() => onSelect(job.id)}
                  className={`flex w-full items-center justify-between gap-3 px-1 py-2.5 text-left
                    text-sm transition hover:bg-[--color-accent-soft]
                    ${job.id === activeJobId ? "bg-[--color-accent-soft]" : ""}`}
                >
                  <span className="min-w-0">
                    <span className="block truncate font-medium">{job.title}</span>
                    <span className="text-xs text-[--color-ink-soft]">
                      {job.kind === "covers" ? "portadas" : "empaquetado"} ·{" "}
                      {new Date(job.created_at).toLocaleString()}
                    </span>
                  </span>
                  <StatusBadge status={job.status} />
                </button>
              </li>
            ))}
          </ul>
        )}
      </Panel>
    </div>
  );
}
