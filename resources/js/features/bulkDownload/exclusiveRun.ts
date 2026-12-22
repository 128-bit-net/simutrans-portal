/** 同じブラウザの全タブで共有するロックの名前 */
export const BULK_DOWNLOAD_LOCK = "simutrans-portal:bulk-download";

/** https と localhost 以外や古いブラウザには無い */
const lockManager = (): LockManager | undefined =>
  (navigator as { locks?: LockManager }).locks;

/**
 * 別のタブで実行中でなければ実行する。実行中なら何もせず false を返す。
 * 2 つのタブで同じものを取得すると、同じファイルが 2 つ保存され、ダウンロード数も二重に数えられる。
 * ロックは実行中のタブを閉じるとブラウザが外す。ロックが使えないときは、確かめずに実行する
 */
export const runExclusively = async (
  task: () => Promise<void>
): Promise<boolean> => {
  const locks = lockManager();
  if (!locks) {
    await task();
    return true;
  }

  let started = false;
  try {
    return await locks.request(
      BULK_DOWNLOAD_LOCK,
      { ifAvailable: true },
      async (lock) => {
        if (!lock) {
          return false;
        }
        started = true;
        await task();
        return true;
      }
    );
  } catch (error) {
    if (started) {
      throw error;
    }
    await task();
    return true;
  }
};

/** 別のタブの実行が終わる（またはそのタブが閉じられる）まで待つ */
export const waitForOtherRun = async (): Promise<void> => {
  try {
    await lockManager()?.request(BULK_DOWNLOAD_LOCK, () => undefined);
  } catch {
    // 待てないときは、押せば確かめ直せるので待たずに戻る
  }
};
