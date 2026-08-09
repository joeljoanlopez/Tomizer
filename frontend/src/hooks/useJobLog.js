import { useEffect, useRef, useState } from "react";
import { api } from "../lib/api";

const TERMINAL = new Set(["success", "failed", "cancelled"]);

/**
 * Log en vivo de un job por Server-Sent Events.
 *
 * SSE y no WebSocket porque el flujo es de una sola dirección. Un job ya
 * terminado se pide entero por HTTP en vez de abrir un stream que se cerraría
 * de inmediato.
 */
export function useJobLog(jobId, jobStatus) {
  const [lines, setLines] = useState([]);
  const [streaming, setStreaming] = useState(false);
  const sourceRef = useRef(null);

  useEffect(() => {
    setLines([]);
    if (!jobId) return undefined;

    if (TERMINAL.has(jobStatus)) {
      let cancelled = false;
      api
        .jobLog(jobId)
        .then((text) => {
          if (!cancelled) setLines(text ? text.split("\n") : []);
        })
        .catch(() => {});
      return () => {
        cancelled = true;
      };
    }

    const source = new EventSource(`/api/jobs/${jobId}/stream`);
    sourceRef.current = source;
    setStreaming(true);

    source.addEventListener("log", (event) => {
      const { line } = JSON.parse(event.data);
      setLines((previous) => [...previous, line]);
    });
    source.addEventListener("status", () => {
      source.close();
      setStreaming(false);
    });
    // `onerror` salta también cuando el servidor cierra limpiamente al acabar
    // el job; cerrar aquí evita que el navegador reintente en bucle.
    source.onerror = () => {
      source.close();
      setStreaming(false);
    };

    return () => {
      source.close();
      sourceRef.current = null;
      setStreaming(false);
    };
  }, [jobId, jobStatus]);

  return { lines, streaming };
}
