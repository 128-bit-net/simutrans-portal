import { useLayoutEffect, useRef } from "react";

/**
 * 通信の後など、時間がたってから呼ばれる処理で最新の値を読むための ref。
 * 処理を始めたときの値を使うと、待っている間の入力を巻き戻してしまう。
 */
export const useLatest = <T>(value: T) => {
  const ref = useRef(value);
  useLayoutEffect(() => {
    ref.current = value;
  });
  return ref;
};
