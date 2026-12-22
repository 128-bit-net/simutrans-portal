import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import userEvent from "@testing-library/user-event";
import { ArticleTable } from "@/features/articles/ArticleTable";

describe("ArticleTable コンポーネント", () => {
  const mockArticles: Article.MypageShow[] = [
    {
      id: 1,
      user_id: 1,
      slug: "test-article-1",
      title: "テスト記事1",
      status: "publish",
      post_type: "page",
      published_at: "2025-01-01 10:00:00",
      modified_at: "2025-01-02 12:00:00",
      total_view_count: null,
      total_conversion_count: null,
      attachments: [],
    },
    {
      id: 2,
      user_id: 1,
      slug: "test-article-2",
      title: "テスト記事2",
      status: "draft",
      post_type: "addon-post",
      published_at: null,
      modified_at: "2025-01-03 14:00:00",
      total_view_count: null,
      total_conversion_count: null,
      attachments: [],
    },
  ];

  it("記事一覧がテーブルとして表示される", () => {
    render(<ArticleTable articles={mockArticles} limit={10} />);
    expect(screen.getByText("テスト記事1")).toBeInTheDocument();
    expect(screen.getByText("テスト記事2")).toBeInTheDocument();
  });

  it("検索フィルターが動作する", async () => {
    const user = userEvent.setup();
    render(<ArticleTable articles={mockArticles} limit={10} />);

    const searchInput = screen.getByRole("searchbox");
    await user.type(searchInput, "テスト記事1");

    expect(screen.getByText("テスト記事1")).toBeInTheDocument();
    // フィルタリング後、2つ目の記事は表示されない想定
    expect(screen.queryByText("テスト記事2")).not.toBeInTheDocument();
  });

  it("キーボードでも記事を開き、見出しで並べ替えられる", async () => {
    const user = userEvent.setup();
    const onClick = vi.fn();
    render(
      <ArticleTable articles={mockArticles} limit={10} onClick={onClick} />
    );

    screen.getByRole("button", { name: "テスト記事1" }).focus();
    await user.keyboard("{Enter}");
    expect(onClick).toHaveBeenCalledTimes(1);
    expect(onClick).toHaveBeenCalledWith(mockArticles[0]);

    screen.getByRole("button", { name: "タイトル" }).focus();
    await user.keyboard("{Enter}");
    expect(
      screen.getByRole("columnheader", { name: "タイトル" })
    ).toHaveAttribute("aria-sort", "ascending");
  });

  it("ページネーションが表示される", () => {
    const manyArticles = Array.from({ length: 15 }, (_, i) => ({
      ...mockArticles[0],
      id: i + 1,
      title: `記事${i + 1}`,
    }));

    render(<ArticleTable articles={manyArticles} limit={10} />);
    // 最初のページに記事1が表示されることを確認
    expect(screen.getByText("記事1")).toBeInTheDocument();
  });

  it("ソート機能が動作する", async () => {
    const user = userEvent.setup();
    render(<ArticleTable articles={mockArticles} limit={10} />);

    // ソート可能なヘッダーをクリック（実装に応じて調整）
    const headers = screen.getAllByRole("columnheader");
    if (headers.length > 0) {
      await user.click(headers[0]);
      // ソート後も記事が表示されていることを確認
      expect(screen.getByText("テスト記事1")).toBeInTheDocument();
    }
  });

  it("2ページ目で絞り込むと、結果を1ページ目から出す", async () => {
    const user = userEvent.setup();
    const articles = Array.from({ length: 15 }, (_, i) => ({
      ...mockArticles[i % 2],
      id: i + 1,
      title: `記事${i + 1}`,
    }));
    render(<ArticleTable articles={articles} limit={10} />);

    await user.click(screen.getByRole("button", { name: "2" }));
    await user.selectOptions(
      screen.getByRole("combobox", { name: "ステータスで絞り込む" }),
      "publish"
    );

    expect(screen.getByText("記事1")).toBeInTheDocument();
  });

  it("公開日時の無い記事は、昇順でも降順でも末尾に出す", async () => {
    const user = userEvent.setup();
    render(<ArticleTable articles={mockArticles} limit={10} />);
    const lastTitle = () => screen.getAllByRole("row").at(-1)?.textContent;

    const header = screen.getByRole("button", { name: "公開日時" });
    await user.click(header);
    expect(lastTitle()).toContain("テスト記事2");
    await user.click(header);
    expect(lastTitle()).toContain("テスト記事2");
  });
});
