import { afterEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { AddonPostFile } from "@/features/articles/postType/AddonPost";
import { useArticleEditor } from "@/hooks/useArticleEditor";

vi.mock("@/features/articles/components/SelectCategories", () => ({
  SelectCategories: () => <div />,
}));

vi.mock("@/features/tags/TagEdit", () => ({
  TagEdit: () => <div />,
}));

const setup = (description: string | null) => {
  useArticleEditor.setState({
    article: {
      id: 1,
      post_type: "addon-post",
      contents: { description, file: 5, author: "" },
      categories: [],
      articles: [],
      tags: [],
    } as unknown as Article.MypageEdit,
    attachments: [
      {
        id: 5,
        original_name: "addon.zip",
        fileInfo: { data: { readmes: { "readme.txt": ["使い方"] } } },
      },
    ] as never,
    tags: [],
    categories: {} as Category.Grouping,
    relationalArticles: [],
  });
  vi.spyOn(window, "confirm").mockReturnValue(true);
  render(<AddonPostFile />);
};

const description = () =>
  (
    useArticleEditor.getState().article
      .contents as unknown as ArticleContent.AddonPost
  ).description;

describe("AddonPost の「ファイルの内容から項目を入力する」", () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it.each([
    ["未入力（null）なら、readme だけを入れる", null, /^\n-+\nreadme\.txt/],
    ["入力済みなら、その後ろに追記する", "説明", /^説明\n-+\nreadme\.txt/],
  ])("%s", async (_name, initial, expected) => {
    setup(initial);

    await userEvent.click(
      screen.getByRole("button", { name: /ファイルの内容から/ })
    );

    expect(description()).toMatch(expected);
    expect(description()).toContain("使い方");
  });
});
