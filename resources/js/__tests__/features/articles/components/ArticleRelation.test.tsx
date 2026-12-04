import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { ArticleRelation } from "@/features/articles/components/ArticleRelation";

const a = { id: 11, title: "記事A" };
const b = { id: 22, title: "記事B" };
const c = { id: 33, title: "記事C" };

/** 行ごとの「矢印・説明・タイトル」を表示順に返す */
const rows = () =>
  screen.getAllByRole("listitem").map((li) => {
    const [mark, label, title] = Array.from(li.children);

    return [mark?.textContent, label?.textContent, title?.textContent];
  });

describe("記事詳細の関連記事", () => {
  it("相互の関連は1件にまとめ、向きを矢印で示して相互・→・←の順に並べる", () => {
    render(
      <ArticleRelation
        articles={[b, a]}
        relatedArticles={[c, { ...a }]}
        preview={false}
      />
    );

    expect(rows()).toEqual([
      ["↔", "相互に関連付け", "記事A"],
      ["→", "この記事から関連付け", "記事B"],
      ["←", "この記事へ関連付け", "記事C"],
    ]);
    expect(screen.getByRole("link", { name: "記事C" })).toHaveAttribute(
      "href",
      "/articles/33"
    );
  });

  it("関連付けられただけの記事しかなくても表示する", () => {
    render(
      <ArticleRelation articles={[]} relatedArticles={[c]} preview={false} />
    );

    expect(
      screen.getByRole("heading", { name: "関連記事" })
    ).toBeInTheDocument();
    expect(rows()).toEqual([["←", "この記事へ関連付け", "記事C"]]);
  });

  it("どちらも無ければ何も表示しない", () => {
    const { container } = render(
      <ArticleRelation articles={[]} relatedArticles={[]} preview={false} />
    );

    expect(container).toBeEmptyDOMElement();
  });

  it("プレビューではリンクを動かさない", () => {
    render(<ArticleRelation articles={[a]} relatedArticles={[]} preview />);

    expect(screen.getByRole("link", { name: "記事A" })).toHaveAttribute(
      "href",
      "#"
    );
  });
});
