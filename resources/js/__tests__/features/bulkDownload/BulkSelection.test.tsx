import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it } from "vitest";
import { BulkSelection } from "@/features/bulkDownload/BulkSelection";
import { toSelectableArticles } from "@/features/mylist/selectableArticles";
import type { MyListItemShow } from "@/types/models";

const item = (article: MyListItemShow["article"]): MyListItemShow => ({
  id: article.id + 1000,
  note: null,
  position: article.id,
  created_at: "2026/01/01 00:00",
  article,
});

const items = [
  item({
    id: 1,
    title: "電車",
    url: "/a",
    download_url: "/articles/1/download",
  }),
  item({
    id: 2,
    title: "駅",
    url: "/b",
    addon_page_url: "/articles/2/conversion",
  }),
  item({ id: 3, title: "解説", url: "/c" }),
  item({ id: 4, title: "非公開記事" }),
];

describe("マイリストの「すべて選ぶ」", () => {
  beforeEach(() => window.sessionStorage.clear());

  it("入手できる記事だけを、選択済みと重複させずにすべて選ぶ", async () => {
    const user = userEvent.setup();
    const articles = toSelectableArticles(items);
    render(
      <BulkSelection selectAllTargets={articles}>
        {(renderSelect) =>
          articles.map((a) => <div key={a.id}>{renderSelect(a)}</div>)
        }
      </BulkSelection>
    );

    await user.click(screen.getByLabelText("駅 を選ぶ"));
    const selectAll = screen.getByRole("button", {
      name: "すべて選ぶ（2 件）",
    });
    await user.click(selectAll);

    expect(screen.getByText("2 件を選択中")).toBeInTheDocument();
    expect(screen.queryByLabelText("解説 を選ぶ")).toBeNull();
    expect(selectAll).toBeDisabled();
  });

  it("入手できる記事が無ければ出さない", () => {
    render(
      <BulkSelection selectAllTargets={toSelectableArticles(items.slice(2))}>
        {() => <p>一覧</p>}
      </BulkSelection>
    );

    expect(screen.getByText("一覧")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /すべて選ぶ/ })).toBeNull();
  });
});
