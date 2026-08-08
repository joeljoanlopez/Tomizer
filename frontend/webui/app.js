// Formato compacto de una lista de capítulos: ["1","2","3","7","15.5"] -> "1-3, 7, 15.5".
// Es lo que se muestra en el campo editable de cada tomo; `expandRanges` es la
// vuelta. Ambas funciones tienen que ser inversas la una de la otra, porque el
// texto que queda en el input es lo que se manda al backend.
function compactChapters(chapters) {
  const nums = chapters.filter((c) => c !== "" && !isNaN(Number(c))).map(Number).sort((a, b) => a - b);
  const rest = chapters.filter((c) => c !== "" && isNaN(Number(c)));
  const parts = [];
  let i = 0;
  while (i < nums.length) {
    let j = i;
    // Solo se comprimen tramos de enteros consecutivos; los decimales
    // (capítulos extra tipo 15.5) se listan sueltos para que se vean.
    while (j + 1 < nums.length && Number.isInteger(nums[j + 1]) && nums[j + 1] === nums[j] + 1) j++;
    if (j - i >= 2) parts.push(`${nums[i]}-${nums[j]}`);
    else for (let k = i; k <= j; k++) parts.push(String(nums[k]));
    i = j + 1;
  }
  return parts.concat(rest).join(", ");
}

function expandRanges(text) {
  const out = [];
  for (const piece of String(text || "").split(",")) {
    const item = piece.trim();
    if (!item) continue;
    const range = item.match(/^(\d+(?:\.\d+)?)\s*-\s*(\d+(?:\.\d+)?)$/);
    if (range) {
      const a = Number(range[1]);
      const b = Number(range[2]);
      for (let n = Math.min(a, b); n <= Math.max(a, b) + 1e-9; n++) out.push(String(n));
    } else {
      out.push(item);
    }
  }
  return [...new Set(out)];
}

document.addEventListener("alpine:init", () => {
  Alpine.data("app", () => ({
    mangaList: [],
    loadingMangaList: false,
    selectedManga: null,
    mangaDetail: null,
    downloadedChapters: [],

    // wikipedia (índice oficial de tomos) -> mangadex (etiquetas de scanlation)
    // -> manual. Wikipedia es la única fuente fiable, así que es la primera.
    mode: "wikipedia",
    language: "en",
    exactMatch: false,

    wikiQuery: "",
    wikiResults: [],
    wikiSearching: false,
    wikiPage: "",
    _wikiDebounce: null,

    mangadexId: "",
    searchQuery: "",
    searchResults: [],
    searching: false,
    _searchDebounce: null,

    manualRanges: "",

    mapInfo: null,
    volumeRows: [],
    loadingMap: false,
    mapError: "",
    sourceNote: "",

    submitting: false,
    refreshingCovers: false,
    submitError: "",

    jobsList: [],
    activeJobId: null,
    logText: "",
    socket: null,

    async init() {
      await Promise.all([this.loadMangaList(), this.refreshJobs()]);
      setInterval(() => this.refreshJobs(), 4000);
    },

    async loadMangaList() {
      this.loadingMangaList = true;
      try {
        const res = await fetch("/api/suwayomi/manga");
        const data = await res.json();
        this.mangaList = res.ok ? data.manga : [];
      } catch (e) {
        console.warn("no se pudo listar la biblioteca de Suwayomi", e);
        this.mangaList = [];
      } finally {
        this.loadingMangaList = false;
      }
    },

    resetMapping() {
      this.mapInfo = null;
      this.volumeRows = [];
      this.mapError = "";
      this.sourceNote = "";
      this.wikiQuery = "";
      this.wikiResults = [];
      this.wikiPage = "";
      this.searchQuery = "";
      this.searchResults = [];
      this.manualRanges = "";
    },

    async selectManga(m) {
      this.selectedManga = m;
      this.mangaDetail = null;
      this.downloadedChapters = [];
      this.resetMapping();
      this.submitError = "";

      const [detailRes, chaptersRes] = await Promise.all([
        fetch(`/api/suwayomi/manga/${m.id}`),
        fetch(`/api/suwayomi/manga/${m.id}/chapters`),
      ]);
      this.mangaDetail = await detailRes.json();
      const chaptersData = await chaptersRes.json();
      this.downloadedChapters = chaptersData.chapters || [];
      this.language = this.mangaDetail.language || "en";
      this.mangadexId = this.mangaDetail.mangadex_id || "";

      await this.autoResolve(m.title);
    },

    // Cadena wikipedia -> mangadex -> manual. Se deja constancia en
    // `sourceNote` de por qué se cayó a la siguiente: si el mapeo sale raro,
    // lo primero que hay que saber es de dónde salió.
    async autoResolve(title) {
      this.wikiQuery = title;
      const candidates = await this.searchWikipedia(title);
      if (candidates.length > 0) {
        this.mode = "wikipedia";
        this.wikiPage = candidates[0].page;
        await this.loadMap();
        if (this.volumeRows.length > 0) {
          this.sourceNote =
            candidates.length > 1
              ? "Artículo elegido automáticamente. Comprueba que es el manga correcto; abajo tienes los demás candidatos."
              : "Índice oficial de tomos encontrado en Wikipedia.";
          return;
        }
      }

      if (this.mangadexId) {
        this.mode = "mangadex";
        await this.loadMap();
        if (this.volumeRows.length > 0) {
          this.sourceNote =
            "Wikipedia no documenta los tomos de esta serie, así que se usan los volúmenes " +
            "etiquetados en MangaDex. Suelen estar incompletos: revisa la tabla.";
          return;
        }
      }

      this.mode = "manual";
      this.sourceNote =
        "Ni Wikipedia ni MangaDex tienen el reparto de tomos de esta serie. Escribe el rango a mano.";
    },

    onWikiInput() {
      clearTimeout(this._wikiDebounce);
      const q = this.wikiQuery.trim();
      if (q.length < 2) {
        this.wikiResults = [];
        return;
      }
      this._wikiDebounce = setTimeout(() => this.searchWikipedia(q), 450);
    },

    async searchWikipedia(q) {
      this.wikiSearching = true;
      try {
        const res = await fetch(`/api/wikipedia/search?q=${encodeURIComponent(q)}`);
        const data = await res.json();
        this.wikiResults = res.ok ? data.results : [];
      } catch (e) {
        console.warn("búsqueda en Wikipedia fallida", e);
        this.wikiResults = [];
      } finally {
        this.wikiSearching = false;
      }
      return this.wikiResults;
    },

    selectWikiResult(r) {
      this.wikiPage = r.page;
      this.wikiResults = [];
      this.sourceNote = "";
      this.loadMap();
    },

    onSearchInput() {
      clearTimeout(this._searchDebounce);
      const q = this.searchQuery.trim();
      if (q.length < 2) {
        this.searchResults = [];
        return;
      }
      this._searchDebounce = setTimeout(() => this.doSearch(q), 450);
    },

    async doSearch(q) {
      this.searching = true;
      try {
        const res = await fetch(`/api/search?q=${encodeURIComponent(q)}`);
        const data = await res.json();
        this.searchResults = res.ok ? data.results : [];
      } catch (e) {
        console.warn("search failed", e);
        this.searchResults = [];
      } finally {
        this.searching = false;
      }
    },

    selectSearchResult(r) {
      this.mangadexId = r.id;
      this.searchQuery = r.title;
      this.searchResults = [];
      this.loadMap();
    },

    get mapRef() {
      if (this.mode === "wikipedia") return this.wikiPage;
      if (this.mode === "mangadex") return this.mangadexId;
      return this.manualRanges.trim();
    },

    // Un único endpoint para las tres fuentes, el mismo que usa el job al
    // empaquetar: así la tabla que se ve es exactamente el mapeo que se aplica.
    async loadMap(listIndex = null) {
      const ref = this.mapRef;
      if (!ref) {
        this.mapInfo = null;
        this.volumeRows = [];
        return;
      }
      this.loadingMap = true;
      this.mapError = "";
      try {
        const params = new URLSearchParams({ source: this.mode, ref, language: this.language || "en" });
        if (listIndex !== null) params.set("list_index", listIndex);
        const res = await fetch(`/api/volumes/map?${params}`);
        const data = await res.json();
        if (!res.ok) {
          this.mapError = data.detail || "No se pudo obtener el mapeo";
          this.mapInfo = null;
          this.volumeRows = [];
          return;
        }
        this.mapInfo = data;
        this.volumeRows = data.volumes.map((v) => ({
          volume: v.volume,
          text: compactChapters(v.chapters),
        }));
      } catch (e) {
        this.mapError = String(e);
        this.mapInfo = null;
        this.volumeRows = [];
      } finally {
        this.loadingMap = false;
      }
    },

    onModeChange() {
      this.mapInfo = null;
      this.volumeRows = [];
      this.mapError = "";
      this.sourceNote = "";
      if (this.mode !== "manual") this.loadMap();
    },

    addVolumeRow() {
      this.volumeRows.push({ volume: "", text: "" });
    },

    removeVolumeRow(index) {
      this.volumeRows.splice(index, 1);
    },

    get mappedChapters() {
      const set = new Set();
      for (const row of this.volumeRows) {
        for (const c of expandRanges(row.text)) set.add(c);
      }
      return set;
    },

    // Capítulos descargados que no caen en ningún tomo de la tabla. Con la
    // asignación por rango activada, los que estén dentro del rango de algún
    // tomo se colocan solos, así que aquí solo se avisa de los que quedarían
    // fuera de verdad.
    get orphanChapters() {
      const mapped = this.mappedChapters;
      const numbers = this.volumeRows
        .flatMap((r) => expandRanges(r.text))
        .map(Number)
        .filter((n) => !isNaN(n));
      const lo = Math.min(...numbers);
      const hi = Math.max(...numbers);
      return this.downloadedChapters
        .map((c) => c.chapter_number)
        .filter((n) => n !== null && n >= 0)
        // String(1.0) === "1" y String(15.5) === "15.5": misma convención que
        // `chapter_numbers.fmt_num` en el backend, que es la que usan las claves.
        .map(String)
        .filter((n) => {
          if (mapped.has(n)) return false;
          if (this.exactMatch) return true;
          if (!numbers.length) return true;
          return Number(n) < lo || Number(n) > hi;
        });
    },

    get totalMapped() {
      return this.mappedChapters.size;
    },

    // Identifica manga y fuente del mapeo. Lo comparten empaquetar y
    // actualizar portadas: el `list_index` hace falta en los dos porque es lo
    // que decide qué tabla del artículo de Wikipedia se lee (una serie con
    // spin-off tiene varias).
    basePayload() {
      return {
        suwayomi_manga_id: this.selectedManga.id,
        language: this.language || "en",
        mangadex_id: this.mangadexId || null,
        map_source: this.mode,
        map_ref: this.mode === "manual" ? null : this.mapRef,
        list_index: this.mapInfo ? this.mapInfo.list_index : null,
      };
    },

    async submitCoverRefresh() {
      this.submitError = "";
      if (!this.selectedManga) {
        this.submitError = "Elige un manga";
        return;
      }
      this.refreshingCovers = true;
      try {
        const res = await fetch("/api/volumes/covers/refresh", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(this.basePayload()),
        });
        const data = await res.json();
        if (!res.ok) {
          this.submitError = data.detail || "No se pudieron actualizar las portadas";
          return;
        }
        await this.refreshJobs();
        this.openLog(data.id);
      } catch (e) {
        this.submitError = String(e);
      } finally {
        this.refreshingCovers = false;
      }
    },

    async submitBundle() {
      this.submitError = "";
      if (!this.selectedManga) {
        this.submitError = "Elige un manga";
        return;
      }
      const volumeMap = {};
      for (const row of this.volumeRows) {
        const vol = String(row.volume).trim();
        const chapters = expandRanges(row.text);
        if (vol && chapters.length) volumeMap[vol] = chapters;
      }
      if (Object.keys(volumeMap).length === 0) {
        this.submitError =
          this.mode === "manual"
            ? "Introduce el rango manual y pulsa «Calcular tomos»"
            : "No hay ningún tomo con capítulos. Elige otra fuente o añade los tomos a mano.";
        return;
      }

      this.submitting = true;
      try {
        const payload = {
          ...this.basePayload(),
          exact_match: this.exactMatch,
          volume_map: volumeMap,
        };
        const res = await fetch("/api/volumes/bundle", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(payload),
        });
        const data = await res.json();
        if (!res.ok) {
          this.submitError = data.detail || "Error al generar los volúmenes";
          return;
        }
        await this.refreshJobs();
        this.openLog(data.id);
      } catch (e) {
        this.submitError = String(e);
      } finally {
        this.submitting = false;
      }
    },

    async refreshJobs() {
      const res = await fetch("/api/jobs");
      this.jobsList = await res.json();
    },

    openLog(jobId) {
      if (this.socket) {
        this.socket.close();
        this.socket = null;
      }
      this.activeJobId = jobId;
      this.logText = "";

      const job = this.jobsList.find((j) => j.id === jobId);
      if (job && ["success", "failed", "cancelled"].includes(job.status)) {
        fetch(`/api/jobs/${jobId}/log`)
          .then((r) => r.text())
          .then((text) => (this.logText = text));
        return;
      }

      const proto = location.protocol === "https:" ? "wss:" : "ws:";
      const sock = new WebSocket(`${proto}//${location.host}/ws/jobs/${jobId}`);
      sock.onmessage = (ev) => {
        const msg = JSON.parse(ev.data);
        if (msg.type === "backlog") {
          this.logText = msg.text;
        } else if (msg.type === "log") {
          this.logText += (this.logText ? "\n" : "") + msg.line;
        } else if (msg.type === "status") {
          this.refreshJobs();
        }
      };
      sock.onclose = () => {
        if (this.socket === sock) this.socket = null;
      };
      this.socket = sock;
    },

    statusClass(status) {
      return `status-badge ${status}`;
    },
  }));
});
