import { act, fireEvent, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import axios from "axios";

vi.mock("axios");

describe("公開マイリストの入手の計測", () => {
  afterEach(() => {
    delete window.gtag;
    document.body.innerHTML = "";
  });

  it("入手リンクのクリックを、記事の ID を付けて GA に送る", async () => {
    const gtag = vi.fn();
    window.gtag = gtag;
    axios.get = vi.fn().mockResolvedValue({
      data: {
        data: [
          {
            id: 2,
            note: null,
            position: 1,
            created_at: "2026-01-01 00:00:00",
            article: {
              id: 88,
              title: "公開リストの記事",
              download_url: "/articles/88/download",
              addon_page_url: "/articles/88/conversion",
            },
          },
        ],
      },
    });
    document.body.innerHTML =
      '<div id="app-public-mylist" data-mylist-slug="slug"></div>';

    // このページは読み込むとそのままマウントする
    await act(() => import("@/front/pages/PublicMyListPage"));
    const download = await screen.findByRole("link", { name: "ダウンロード" });
    const page = screen.getByRole("link", { name: "掲載ページ" });
    for (const link of [download, page]) {
      link.addEventListener("click", (event) => event.preventDefault());
      fireEvent.click(link);
    }

    expect(gtag.mock.calls.map((call) => call[2])).toEqual([
      { content_type: "addon_download", content_id: "88" },
      { content_type: "addon_link", content_id: "88" },
    ]);
  });
});
