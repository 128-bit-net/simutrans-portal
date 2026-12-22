import { describe, expect, it } from "vitest";
import { sortRows } from "@/hooks/useSortedPage";

const sort = (values: unknown[], order: "asc" | "desc") =>
  sortRows(values, order, (value) => value);

describe("sortRows", () => {
  it.each([
    ["数値", [10, 9, 100], [9, 10, 100]],
    ["文字列", ["b", "a", "c"], ["a", "b", "c"]],
    [
      "表記の違う日時",
      ["2024-01-01T09:00:00Z", "2024-01-01T10:00:00+09:00"],
      ["2024-01-01T10:00:00+09:00", "2024-01-01T09:00:00Z"],
    ],
    [
      "日付で始まる文字列",
      ["2024-01-02 b.pak", "2024-01-01 a.pak"],
      ["2024-01-01 a.pak", "2024-01-02 b.pak"],
    ],
  ])("%s を並べ替える", (_, values, expected) => {
    expect(sort(values, "asc")).toEqual(expected);
    expect(sort(values, "desc")).toEqual([...expected].reverse());
  });

  it("値の無い行は、どちらの順でも末尾に置く", () => {
    expect(sort([null, 1, 2], "asc")).toEqual([1, 2, null]);
    expect(sort([null, 1, 2], "desc")).toEqual([2, 1, null]);
  });

  it("元の配列を変えない", () => {
    const rows = [2, 1];
    sort(rows, "asc");
    expect(rows).toEqual([2, 1]);
  });
});
