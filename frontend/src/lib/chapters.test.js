import { describe, expect, it } from "vitest";
import { compactChapters, expandRanges, orphanChapters } from "./chapters";

describe("compactChapters", () => {
  it("comprime tramos de enteros consecutivos", () => {
    expect(compactChapters(["1", "2", "3", "7"])).toBe("1-3, 7");
  });

  it("no comprime pares, que ocupan lo mismo escritos enteros", () => {
    expect(compactChapters(["1", "2"])).toBe("1, 2");
  });

  it("deja sueltos los capítulos extra para que se vean", () => {
    expect(compactChapters(["1", "2", "3", "15.5"])).toBe("1-3, 15.5");
  });

  it("manda al final lo que no es un número", () => {
    expect(compactChapters(["2", "1", "Omake"])).toBe("1, 2, Omake");
  });
});

describe("expandRanges", () => {
  it("expande rangos y respeta los sueltos", () => {
    expect(expandRanges("1-3, 7, 15.5")).toEqual(["1", "2", "3", "7", "15.5"]);
  });

  it("elimina duplicados", () => {
    expect(expandRanges("1-3, 2")).toEqual(["1", "2", "3"]);
  });

  it("tolera un rango escrito al revés", () => {
    expect(expandRanges("3-1")).toEqual(["1", "2", "3"]);
  });

  it("devuelve vacío si no hay nada", () => {
    expect(expandRanges("")).toEqual([]);
    expect(expandRanges(null)).toEqual([]);
  });
});

describe("ida y vuelta", () => {
  // Es la propiedad que hace que el campo editable sea fiable: lo que se
  // muestra y lo que se manda al backend tienen que ser lo mismo.
  it("expandRanges deshace compactChapters", () => {
    const chapters = ["1", "2", "3", "4", "9", "15.5", "16"];
    expect(expandRanges(compactChapters(chapters))).toEqual(chapters);
  });
});

describe("orphanChapters", () => {
  it("señala los capítulos descargados que no caen en ningún tomo", () => {
    const downloaded = [{ chapter_number: 1 }, { chapter_number: 2 }, { chapter_number: 3 }];
    expect(orphanChapters(downloaded, [{ volume: "1", text: "1-2" }])).toEqual(["3"]);
  });

  it("ignora los capítulos sin número utilizable", () => {
    const downloaded = [{ chapter_number: null }, { chapter_number: -1 }];
    expect(orphanChapters(downloaded, [])).toEqual([]);
  });
});
