/**
 * Cliente de la API.
 *
 * Todo pasa por aquí para que el manejo de errores sea uno solo: el backend
 * responde `{detail}` en cualquier fallo, y la UI solo tiene que pintar
 * `error.message`.
 */
class ApiError extends Error {
  constructor(message, status) {
    super(message);
    this.name = "ApiError";
    this.status = status;
  }
}

async function request(path, options = {}) {
  const response = await fetch(path, {
    ...options,
    headers: { "Content-Type": "application/json", ...(options.headers || {}) },
  });

  const isJson = (response.headers.get("content-type") || "").includes("application/json");
  const payload = isJson ? await response.json() : await response.text();

  if (!response.ok) {
    const detail = isJson ? payload?.detail : payload;
    throw new ApiError(detail || `Error ${response.status}`, response.status);
  }

  return payload;
}

export const api = {
  listManga: () => request("/api/library/manga"),
  mangaDetail: (id) => request(`/api/library/manga/${id}`),
  mangaChapters: (id) => request(`/api/library/manga/${id}/chapters`),

  searchMangaDex: (q) => request(`/api/search?q=${encodeURIComponent(q)}`),
  searchWikipedia: (q) => request(`/api/wikipedia/search?q=${encodeURIComponent(q)}`),

  volumeMap: ({ source, ref, language, listIndex }) => {
    const params = new URLSearchParams({ source, ref, language: language || "en" });
    if (listIndex != null) params.set("list_index", String(listIndex));
    return request(`/api/volumes/map?${params}`);
  },

  bundle: (payload) =>
    request("/api/volumes/bundle", { method: "POST", body: JSON.stringify(payload) }),

  refreshCovers: (payload) =>
    request("/api/volumes/covers/refresh", { method: "POST", body: JSON.stringify(payload) }),

  jobs: () => request("/api/jobs"),
  job: (id) => request(`/api/jobs/${id}`),
  jobLog: (id) => request(`/api/jobs/${id}/log`),
};

export { ApiError };
