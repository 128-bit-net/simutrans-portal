import { act, render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { BulkSelection } from "@/features/bulkDownload/BulkSelection";
import {
  SELECTION_STORAGE_KEY,
  SELECTION_TTL_MS,
  loadSelection,
} from "@/features/bulkDownload/useBulkSelection";
import type {
  BulkItem,
  BulkResult,
  downloadSequentially,
} from "@/features/bulkDownload/bulkDownload";

type Download = typeof downloadSequentially;

const article = (id: number, title: string): BulkItem => ({
  id,
  title,
  url: `/articles/${id}`,
  download_url: `/articles/${id}/download`,
});
const train = article(1, "電車");
const station = article(2, "駅");
const bridge = article(3, "橋");
const articles = [train, station, bridge];

const store = (items: BulkItem[], updatedAt = Date.now()) =>
  window.localStorage.setItem(
    SELECTION_STORAGE_KEY,
    JSON.stringify({ updatedAt, items })
  );

/** 別のタブが保存した（この画面にはまだ届いていない） */
const storeInOtherTab = store;

/** 別のタブの変更がこの画面に届いた */
const notifyStorage = (key: string | null = SELECTION_STORAGE_KEY) =>
  act(() => {
    window.dispatchEvent(new StorageEvent("storage", { key }));
  });

const storedIds = () => loadSelection().map((item) => item.id);

const renderTab = (download?: Download) =>
  render(
    <BulkSelection download={download}>
      {(renderSelect) =>
        articles.map((a) => <div key={a.id}>{renderSelect(a)}</div>)
      }
    </BulkSelection>
  );

/** 終わらせ方をテストが決めるダウンロード */
const pendingDownload = () => {
  let finish: (result: BulkResult) => void = () => {};
  const download = vi.fn<Download>(
    () =>
      new Promise<BulkResult>((resolve) => {
        finish = resolve;
      })
  );
  return {
    download,
    finish: (result: Partial<BulkResult>) =>
      act(async () =>
        finish({ succeeded: [], failed: [], skipped: [], ...result })
      ),
  };
};

/** 1 つのロックだけを扱う、Web Locks API の代わり */
const fakeLocks = () => {
  let held = false;
  let waiting: (() => void)[] = [];
  const release = () => {
    held = false;
    const next = waiting;
    waiting = [];
    next.forEach((resume) => resume());
  };
  return {
    hold: () => {
      held = true;
    },
    release,
    request: async (
      _name: string,
      ...rest:
        | [LockGrantedCallback<unknown>]
        | [LockOptions, LockGrantedCallback<unknown>]
    ) => {
      const callback = rest[rest.length - 1] as (
        lock: object | null
      ) => unknown;
      const ifAvailable =
        rest.length === 2 && (rest[0] as LockOptions).ifAvailable;
      if (held) {
        if (ifAvailable) {
          return callback(null);
        }
        await new Promise<void>((resolve) => waiting.push(resolve));
      }
      held = true;
      try {
        return await callback({});
      } finally {
        release();
      }
    },
  };
};

const startButton = () =>
  screen.getByRole("button", { name: "まとめてダウンロード" });

describe("選択のタブ間の共有", () => {
  beforeEach(() => window.localStorage.clear());
  afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  it("別のタブで選んだもの・外したもの・すべて消したことを、開いたままの画面に出す", () => {
    renderTab();
    expect(screen.queryByText(/件を選択中/)).toBeNull();

    storeInOtherTab([train, station]);
    notifyStorage();
    expect(screen.getByText("2 件を選択中")).toBeInTheDocument();

    storeInOtherTab([station]);
    notifyStorage();
    expect(screen.getByLabelText("電車 を選ぶ")).toBeInTheDocument();
    expect(screen.getByLabelText("駅 を選択から外す")).toBeInTheDocument();

    window.localStorage.clear();
    notifyStorage(null);
    expect(screen.queryByText(/件を選択中/)).toBeNull();
  });

  it("関係のない保存では選択を変えない", () => {
    renderTab();
    storeInOtherTab([train]);
    notifyStorage("other-key");

    expect(screen.queryByText(/件を選択中/)).toBeNull();
  });

  it("別のタブの変更が届く前に選んでも、別のタブの選択を消さない", async () => {
    const user = userEvent.setup();
    renderTab();
    storeInOtherTab([train]);

    await user.click(screen.getByLabelText("駅 を選ぶ"));

    expect(storedIds()).toEqual([1, 2]);
    expect(screen.getByText("2 件を選択中")).toBeInTheDocument();
  });

  it("別のタブで選択済みのものを選んでも、外したり重複させたりしない", async () => {
    const user = userEvent.setup();
    renderTab();
    storeInOtherTab([train]);

    await user.click(screen.getByLabelText("電車 を選ぶ"));

    expect(storedIds()).toEqual([1]);
  });

  it("storage が届かなくても、画面に戻ったときに最新の選択を出す", () => {
    renderTab();
    storeInOtherTab([train]);
    act(() => {
      document.dispatchEvent(new Event("visibilitychange"));
    });

    expect(screen.getByText("1 件を選択中")).toBeInTheDocument();
  });

  it("保存できないときは、画面に戻ってもこのページの選択を残す", async () => {
    vi.spyOn(Storage.prototype, "setItem").mockImplementation(() => {
      throw new Error("quota");
    });
    const user = userEvent.setup();
    renderTab();

    await user.click(screen.getByLabelText("電車 を選ぶ"));
    await user.click(screen.getByLabelText("駅 を選ぶ"));
    act(() => {
      document.dispatchEvent(new Event("visibilitychange"));
    });

    expect(screen.getByText("2 件を選択中")).toBeInTheDocument();
  });

  it.each([
    ["期限の直前", -SELECTION_TTL_MS + 60_000, [1]],
    ["期限切れ", -SELECTION_TTL_MS - 1, []],
    ["遠い未来（時計を戻した）", SELECTION_TTL_MS + 60_000, []],
  ])("%s の選択を読む", (_label, offset, expected) => {
    store([train], Date.now() + offset);
    expect(storedIds()).toEqual(expected);
  });

  it.each(["{", "null", "[]", '{"items":[]}', '{"updatedAt":1,"items":{}}'])(
    "壊れた保存データ %s は空として扱う",
    (raw) => {
      window.localStorage.setItem(SELECTION_STORAGE_KEY, raw);
      expect(loadSelection()).toEqual([]);
    }
  );
});

describe("ダウンロード中の別のタブとの関係", () => {
  beforeEach(() => window.localStorage.clear());
  afterEach(() => vi.unstubAllGlobals());

  it("実行中に別のタブで足したものは、終わっても選択に残す", async () => {
    const user = userEvent.setup();
    const { download, finish } = pendingDownload();
    store([train, station]);
    renderTab(download);
    await user.click(startButton());

    storeInOtherTab([train, station, bridge]);
    notifyStorage();
    expect(screen.getByRole("button", { name: "中止" })).toBeInTheDocument();
    await finish({ succeeded: [train], failed: [station] });

    expect(download.mock.calls[0][0].map((i) => i.id)).toEqual([1, 2]);
    expect(storedIds()).toEqual([2, 3]);
    const result = screen.getByRole("status", {
      name: "まとめてダウンロードの結果",
    });
    expect(
      within(result).getByText("1 件をダウンロードしました")
    ).toBeInTheDocument();
  });

  it("画面に出ている選択が期限切れなら、0 件の結果を出さずに表示を合わせる", async () => {
    const user = userEvent.setup();
    const { download } = pendingDownload();
    store([train]);
    renderTab(download);
    store([train], Date.now() - SELECTION_TTL_MS - 1);

    await user.click(startButton());

    expect(download).not.toHaveBeenCalled();
    expect(screen.queryByText(/件をダウンロードしました/)).toBeNull();
    expect(screen.queryByText(/件を選択中/)).toBeNull();
  });

  it("1 件保存するごとに選択から外し、途中でタブを閉じても取り直さない", async () => {
    const user = userEvent.setup();
    const { download } = pendingDownload();
    store([train, station]);
    const { unmount } = renderTab(download);
    await user.click(startButton());

    act(() => download.mock.calls[0][1]?.onSaved?.(train));
    unmount();

    expect(storedIds()).toEqual([2]);
  });

  it("別のタブが実行中なら始めず、終わったら始められるようにする", async () => {
    const locks = fakeLocks();
    vi.stubGlobal("navigator", { ...navigator, locks });
    const user = userEvent.setup();
    const { download, finish } = pendingDownload();
    store([train]);
    renderTab(download);

    locks.hold();
    await user.click(startButton());
    expect(
      await screen.findByText(/別のタブでダウンロード中です/)
    ).toBeVisible();
    expect(startButton()).toBeDisabled();
    expect(download).not.toHaveBeenCalled();

    await act(async () => locks.release());
    expect(screen.queryByText(/別のタブでダウンロード中です/)).toBeNull();
    await user.click(startButton());
    expect(download).toHaveBeenCalledTimes(1);

    await finish({ succeeded: [train] });
    expect(storedIds()).toEqual([]);
  });

  it("ロックを使えない環境では、確かめずに実行する", async () => {
    vi.stubGlobal("navigator", {
      ...navigator,
      locks: { request: () => Promise.reject(new Error("denied")) },
    });
    const user = userEvent.setup();
    const { download } = pendingDownload();
    store([train]);
    renderTab(download);

    await user.click(startButton());

    expect(download).toHaveBeenCalledTimes(1);
  });
});
