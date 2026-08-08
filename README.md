# tomizer

Convierte los capítulos que [Suwayomi](https://github.com/Suwayomi/Suwayomi-Server) ya tiene
descargados en un `.cbz` por **tomo**, con la portada del tankōbon y `ComicInfo.xml`, listo para
Kavita, Komga o Calibre.

Suwayomi descarga por capítulo y su storage no tiene concepto de volumen. Agruparlos a mano es
tedioso y propenso a errores: hay que saber qué capítulos entran en cada tomo, dónde caen los
extras (`15.5`, omakes) y de dónde sacar la portada de cada volumen. tomizer hace las tres
cosas.

No descarga nada nuevo ni toca lo que Suwayomi ya tiene: lee capítulos y páginas por su API,
nunca del disco, así que da igual cómo organice sus carpetas internamente.

## Cómo decide qué capítulos van en cada tomo

Tres fuentes, por orden de fiabilidad:

1. **Wikipedia** — los artículos «List of *serie* chapters» transcluyen la plantilla
   `{{Graphic novel list}}`, cuyo `ChapterListColN` es el índice de contenidos del tankōbon
   publicado, con referencia a la web de la editorial. Es el dato bueno.
2. **MangaDex** — el mapeo de `/manga/{id}/aggregate`, como respaldo. Lo etiqueta cada grupo de
   scanlation al subir el capítulo, así que suele estar incompleto.
3. **Manual** — rangos a mano (`1:1-7;2:8-15,15.5;3:16`) cuando ninguna de las dos tiene el
   título.

El mapeo se muestra en una tabla editable antes de empaquetar, y lo que se ve es exactamente lo
que se aplica. Los capítulos que la fuente no lista (extras tipo `15.5`) se asignan al tomo cuyo
rango los contiene, en vez de quedarse fuera en silencio.

## Cómo elige la portada de cada tomo

Ni MangaDex ni Suwayomi la dan por la vía obvia: `/manga/{id}?includes[]=cover_art` devuelve la
portada primaria de la serie y el thumbnail de Suwayomi es del manga entero. Usar cualquiera de
las dos deja todos los volúmenes con la misma imagen. La cadena, por tomo:

1. **MangaDex `/cover`** — el único endpoint cuyos `cover_art` traen `attributes.volume`. La
   cobertura varía mucho por idioma, así que se prueban varios: primero el original de la serie
   (el set más completo), después el idioma de empaquetado y por último cualquier otro.
2. **ISBN de Wikipedia → OpenLibrary** — la misma plantilla del índice de capítulos publica el
   ISBN de cada tomo (`ISBN` japonés, `LicensedISBN` de la edición traducida). Cubre tomos que
   MangaDex no tiene.
3. **Portada de la serie** — último recurso, y el log dice qué tomos han caído aquí para que los
   huecos sean visibles.

Las imágenes se descargan una cada vez y se normalizan a JPEG con el lado largo ≤ 1600 px.

## Requisitos

- Docker con Compose.
- Una instancia de Suwayomi accesible, **en la misma red Docker** que tomizer.
- Una red externa llamada `media-network`. Si no la tienes:
  `docker network create media-network` (o cambia el nombre en `compose.yaml`).

## Puesta en marcha

```bash
git clone https://github.com/joeljoanlopez/tomizer.git
cd tomizer
cp .env.example .env      # define al menos MANGA_OUT_DIR
docker compose up -d --build
```

La interfaz queda en <http://127.0.0.1:8092> (solo localhost: pon un proxy inverso delante si
quieres exponerla). Los `.cbz` se escriben en `$MANGA_OUT_DIR/<serie>/<serie> Vol. N.cbz`.

### Uso

1. Elige un manga de los que Suwayomi tiene descargados.
2. Elige la fuente del mapeo y revisa la tabla de tomos.
3. **Generar volúmenes** empaqueta; el log va en vivo por WebSocket.
4. **Actualizar portadas** rehace solo la imagen de portada de los volúmenes ya generados, sin
   redescargar páginas — segundos en vez de horas.

## Estructura

```
backend/api/
  main.py               endpoints FastAPI
  worker.py             cola de jobs (uno a la vez, SQLite)
  volume_bundler.py     arma los .cbz y el ComicInfo.xml
  volume_covers.py      cadena de fuentes de portada por tomo
  wikipedia_volumes.py  parseo de {{Graphic novel list}} con mwparserfromhell
  mangadex_search.py    búsqueda, portadas y mapeo de MangaDex
  suwayomi_client.py    GraphQL + REST de Suwayomi
  chapter_numbers.py    normalización de números de capítulo y volumen
frontend/webui/         HTML + Alpine.js servido por nginx, sin paso de build
```

## Licencia

MIT — ver [LICENSE](LICENSE).
