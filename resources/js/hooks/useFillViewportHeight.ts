import { useLayoutEffect, useState } from "react";

/** ページの下余白（.v2-page の p-6） */
export const PAGE_BOTTOM_GAP = 24;

type Options = {
  /** 画面がこれより低いときは縮めず、ページ全体のスクロールに任せる */
  minHeight?: number;
  /** 要素の下に残す余白 */
  bottomGap?: number;
};

/**
 * 要素のページ上の位置から、画面の下端までの高さを測る。
 * 上にある表示（保存後のメッセージなど）の高さが変わっても測り直す。
 * 要素が後から描画されても測れるよう、コールバック ref と測った高さを返す。
 */
export const useFillViewportHeight = <T extends HTMLElement>({
  minHeight = 0,
  bottomGap = PAGE_BOTTOM_GAP,
}: Options = {}) => {
  const [element, setElement] = useState<T | null>(null);
  const [height, setHeight] = useState<number>();

  useLayoutEffect(() => {
    if (!element) return;

    const update = () => {
      const top = element.getBoundingClientRect().top + window.scrollY;
      setHeight(
        Math.max(minHeight, Math.floor(window.innerHeight - top - bottomGap))
      );
    };

    update();
    window.addEventListener("resize", update);
    // 上にある要素の高さが変わると位置がずれるので、ページ全体の大きさの変化でも測り直す
    const observer =
      typeof ResizeObserver === "undefined"
        ? undefined
        : new ResizeObserver(update);
    observer?.observe(document.body);

    return () => {
      window.removeEventListener("resize", update);
      observer?.disconnect();
    };
  }, [element, minHeight, bottomGap]);

  return [setElement, height] as const;
};
