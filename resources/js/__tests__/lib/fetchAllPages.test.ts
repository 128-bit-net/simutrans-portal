import axios from "axios";
import { afterEach, describe, expect, it, vi } from "vitest";
import { fetchAllPages } from "@/lib/fetchAllPages";

describe("fetchAllPages", () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it("次のページが無くなるまで取得し、順番どおりにつなげる", async () => {
    const get = vi
      .spyOn(axios, "get")
      .mockResolvedValueOnce({
        data: { data: [1, 2], links: { next: "/list?page=2" } },
      })
      .mockResolvedValueOnce({ data: { data: [3], links: { next: null } } });

    await expect(fetchAllPages<number>("/list", "失敗")).resolves.toEqual([
      1, 2, 3,
    ]);
    expect(get.mock.calls).toEqual([
      ["/list", { params: { page: 1, per_page: 100 } }],
      ["/list", { params: { page: 2, per_page: 100 } }],
    ]);
  });

  it("一覧の形でない応答は、指定した文言のエラーにする", async () => {
    vi.spyOn(axios, "get").mockResolvedValue({ data: {} });

    await expect(fetchAllPages("/list", "取得に失敗しました")).rejects.toThrow(
      "取得に失敗しました"
    );
  });

  it("途中のページで失敗したら、一部だけを返さず失敗にする", async () => {
    vi.spyOn(axios, "get")
      .mockResolvedValueOnce({
        data: { data: [1], links: { next: "/list?page=2" } },
      })
      .mockRejectedValueOnce(new Error("通信エラー"));

    await expect(fetchAllPages("/list", "失敗")).rejects.toThrow("通信エラー");
  });
});
