import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import type { BulkItem } from "./bulkDownload";

/**
 * 選択状態はページ送り・別の一覧への移動をまたいで残し、別のタブとも共有する（localStorage）
 */
export const SELECTION_STORAGE_KEY = "simutrans-portal:bulk-selection";

/** 最後の変更からこの時間が過ぎた選択は、忘れたころに出てこないよう捨てる */
export const SELECTION_TTL_MS = 24 * 60 * 60 * 1000;

const isBulkItem = (value: unknown): value is BulkItem => {
  if (!value || typeof value !== "object") {
    return false;
  }
  const item = value as Record<string, unknown>;
  return (
    typeof item.id === "number" &&
    typeof item.title === "string" &&
    typeof item.url === "string"
  );
};

export const loadSelection = (): BulkItem[] => {
  try {
    const parsed: unknown = JSON.parse(
      window.localStorage.getItem(SELECTION_STORAGE_KEY) ?? "null"
    );
    if (!parsed || typeof parsed !== "object") {
      return [];
    }
    const { updatedAt, items } = parsed as Record<string, unknown>;
    // 時計を戻したときに残り続けないよう、未来の時刻も同じ幅までにする
    return typeof updatedAt === "number" &&
      Math.abs(Date.now() - updatedAt) < SELECTION_TTL_MS &&
      Array.isArray(items)
      ? items.filter(isBulkItem)
      : [];
  } catch {
    return [];
  }
};

/** 保存できたら true */
const saveSelection = (items: BulkItem[]): boolean => {
  try {
    if (items.length === 0) {
      window.localStorage.removeItem(SELECTION_STORAGE_KEY);
    } else {
      window.localStorage.setItem(
        SELECTION_STORAGE_KEY,
        JSON.stringify({ updatedAt: Date.now(), items })
      );
    }
    return true;
  } catch {
    // 保存できなくても、このページの中では選択を使える
    return false;
  }
};

export type SelectableArticle = Pick<
  Article.Card,
  "id" | "title" | "url" | "download_url" | "addon_page_url"
>;

/**
 * 選択対象になるのはアドオン投稿（download_url）とアドオン紹介（addon_page_url）だけ
 */
export const isSelectable = (article: SelectableArticle): boolean =>
  Boolean(article.download_url || article.addon_page_url);

export const toBulkItem = (article: SelectableArticle): BulkItem => ({
  id: article.id,
  title: article.title,
  url: article.url,
  ...(article.download_url ? { download_url: article.download_url } : {}),
  ...(article.addon_page_url ? { addon_page_url: article.addon_page_url } : {}),
});

export const useBulkSelection = () => {
  const [items, setItems] = useState<BulkItem[]>(loadSelection);
  /** 保存できなかったときの、このページの中だけの選択。保存できている間は null */
  const unsaved = useRef<BulkItem[] | null>(null);

  /** 今の選択。別のタブの変更がまだ画面に出ていなくても、保存済みの最新を返す */
  const latest = useCallback(
    (): BulkItem[] => unsaved.current ?? loadSelection(),
    []
  );

  /** 画面に出ている選択ではなく最新の選択に変更を加え、別のタブで選んだものを消さない */
  const update = useCallback(
    (change: (current: BulkItem[]) => BulkItem[]) => {
      const next = change(latest());
      unsaved.current = saveSelection(next) ? null : next;
      setItems(next);
    },
    [latest]
  );

  /** 表示を最新の選択に合わせる */
  const sync = useCallback(() => setItems(latest()), [latest]);

  useEffect(() => {
    const onStorage = (event: StorageEvent) => {
      // key が null なのは、保存領域がまるごと消されたとき
      if (event.key === SELECTION_STORAGE_KEY || event.key === null) {
        sync();
      }
    };
    // 「戻る」で復元されたページや止められていたタブには storage が届かないことがある。期限切れもここで反映する
    const onVisible = () => {
      if (document.visibilityState === "visible") {
        sync();
      }
    };
    window.addEventListener("storage", onStorage);
    window.addEventListener("pageshow", onVisible);
    document.addEventListener("visibilitychange", onVisible);
    return () => {
      window.removeEventListener("storage", onStorage);
      window.removeEventListener("pageshow", onVisible);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, [sync]);

  const selectedIds = useMemo(
    () => new Set(items.map((item) => item.id)),
    [items]
  );
  const isSelected = useCallback(
    (id: number) => selectedIds.has(id),
    [selectedIds]
  );

  /** まだ選んでいないものを、渡された順に後ろへ足す */
  const addAll = useCallback(
    (articles: SelectableArticle[]) =>
      update((current) => [
        ...current,
        ...articles
          .filter(
            (article) =>
              isSelectable(article) &&
              !current.some((item) => item.id === article.id)
          )
          .map(toBulkItem),
      ]),
    [update]
  );

  const remove = useCallback(
    (ids: number[]) =>
      update((current) => current.filter((item) => !ids.includes(item.id))),
    [update]
  );

  /** 選ぶか外すかは、押した人が見ている表示で決める */
  const toggle = useCallback(
    (article: SelectableArticle) =>
      isSelected(article.id) ? remove([article.id]) : addAll([article]),
    [isSelected, remove, addAll]
  );

  const clear = useCallback(() => update(() => []), [update]);

  return { items, isSelected, toggle, addAll, remove, clear, latest, sync };
};
