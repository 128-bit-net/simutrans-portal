import { useState } from "react";
import { compareAsc, isValid, parseISO } from "date-fns";

export type Sort<K> = {
  column: K;
  order: "asc" | "desc";
};

type Options<T> = {
  limit: number;
  initialSort: Sort<keyof T>;
  /** 並べ替えに使う値。省略時は列の値そのもの */
  getValue?: (row: T, column: keyof T) => unknown;
};

const compare = (a: unknown, b: unknown): number => {
  if (typeof a === "number" && typeof b === "number") {
    return a - b;
  }

  if (typeof a === "string" && typeof b === "string") {
    if (/^\d{4}-\d{2}-\d{2}/.test(a) && /^\d{4}-\d{2}-\d{2}/.test(b)) {
      const [dateA, dateB] = [parseISO(a), parseISO(b)];
      if (isValid(dateA) && isValid(dateB)) {
        return compareAsc(dateA, dateB);
      }
    }
    return a.localeCompare(b);
  }

  return 0;
};

/**
 * 並べ替えた新しい配列を返す。値が無い行は、昇順・降順のどちらでも末尾に置く
 */
export const sortRows = <T>(
  rows: T[],
  order: "asc" | "desc",
  getValue: (row: T) => unknown
): T[] =>
  [...rows].sort((rowA, rowB) => {
    const [a, b] = [getValue(rowA), getValue(rowB)];
    if (a == null || b == null) {
      return Number(a == null) - Number(b == null);
    }
    return order === "asc" ? compare(a, b) : compare(b, a);
  });

/**
 * 絞り込み済みの行を並べ替え、ページに分ける
 */
export const useSortedPage = <T>(
  rows: T[],
  { limit, initialSort, getValue = (row, column) => row[column] }: Options<T>
) => {
  const [sort, setSort] = useState(initialSort);
  const [current, setCurrent] = useState(1);

  const totalPages = Math.ceil(rows.length / limit);
  // 削除などで件数が減り、総ページ数が今のページより小さくなっても空の表にしない（下限は1）
  const page = Math.min(Math.max(current, 1), Math.max(totalPages, 1));
  // state も丸めた値にそろえる。古いページ番号が残ると、件数が戻ったときに勝手にそのページへ移ってしまう
  if (page !== current) {
    setCurrent(page);
  }

  const onSort = (column: keyof T) => {
    setSort((prev) =>
      prev.column === column
        ? { column, order: prev.order === "asc" ? "desc" : "asc" }
        : { column, order: "asc" }
    );
    // 並べ替えると今のページに出る行は見ていたものと無関係になるので、新しい並びの先頭から見せる
    setCurrent(1);
  };

  return {
    sorted: sortRows(rows, sort.order, (row) => getValue(row, sort.column)),
    sort,
    onSort,
    page,
    totalPages,
    setPage: setCurrent,
    /** 絞り込みを変えたときに呼ぶ（2ページ目以降のままだと結果が空に見える） */
    toFirstPage: () => setCurrent(1),
  };
};
