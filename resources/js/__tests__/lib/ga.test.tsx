import { StrictMode } from "react";
import { fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ArticleRelation } from "@/features/articles/components/ArticleRelation";
import { ArticleCard } from "@/features/articles/components/ArticleCard";
import ConversionLink from "@/components/ui/ConversionLink";
import { MyListItemsTable } from "@/features/mylist/MyListItemsTable";
import { ToastProvider } from "@/providers/ToastProvider";
import { trackListView } from "@/lib/ga";

const gtag = vi.fn();

beforeEach(() => {
  gtag.mockReset();
  window.gtag = gtag;
});

afterEach(() => {
  delete window.gtag;
});

/** jsdom は遷移できないので、クリックの既定動作だけ止める */
const stopNavigation = (event: Event) => event.preventDefault();
beforeEach(() => document.addEventListener("click", stopNavigation));
afterEach(() => document.removeEventListener("click", stopNavigation));

const middleClick = (element: Element, button = 1) =>
  fireEvent(element, new MouseEvent("auxclick", { bubbles: true, button }));

const calls = (name: string) =>
  gtag.mock.calls.filter((call) => call[1] === name).map((call) => call[2]);

const both = { id: 11, title: "相互の記事" };
const to = { id: 22, title: "この記事からの記事" };
const from = { id: 33, title: "この記事への記事" };

const item = (id: number, title: string, variant: string, index: number) => ({
  item_id: String(id),
  item_name: title,
  item_variant: variant,
  index,
  item_list_id: "related_articles",
  item_list_name: "related_articles",
});

describe("関連記事の計測", () => {
  const relation = (preview = false) => (
    <StrictMode>
      <ArticleRelation
        articles={[to, both]}
        relatedArticles={[from, both]}
        preview={preview}
      />
    </StrictMode>
  );

  it("表示を、並び順と向きを付けて 1 回だけ送る", () => {
    const { rerender } = render(relation());
    rerender(relation());

    expect(calls("view_item_list")).toEqual([
      {
        item_list_id: "related_articles",
        item_list_name: "related_articles",
        items: [
          item(11, "相互の記事", "both", 0),
          item(22, "この記事からの記事", "to", 1),
          item(33, "この記事への記事", "from", 2),
        ],
      },
    ]);
    expect(calls("select_item")).toEqual([]);
  });

  it("左クリックと中クリックで押した記事を送り、右クリックは数えない", () => {
    render(relation());
    const link = screen.getByRole("link", { name: "この記事への記事" });

    fireEvent.click(link);
    middleClick(link);
    middleClick(link, 2);

    const clicked = {
      item_list_id: "related_articles",
      item_list_name: "related_articles",
      items: [item(33, "この記事への記事", "from", 2)],
    };
    expect(calls("select_item")).toEqual([clicked, clicked]);
  });

  it("プレビューでは何も送らない", () => {
    render(relation(true));

    fireEvent.click(screen.getByRole("link", { name: "相互の記事" }));

    expect(gtag).not.toHaveBeenCalled();
  });

  it("関連記事が無ければ表示を送らない", () => {
    render(
      <ArticleRelation articles={[]} relatedArticles={[]} preview={false} />
    );

    expect(gtag).not.toHaveBeenCalled();
  });

  it("gtag が無い環境でもエラーにならない", () => {
    delete window.gtag;
    render(relation());

    expect(() =>
      fireEvent.click(screen.getByRole("link", { name: "相互の記事" }))
    ).not.toThrow();
  });
});

describe("似ているアドオンの計測", () => {
  it("枠の名前 similar_addons で表示を送れる", () => {
    trackListView("similar_addons", [
      { id: 5, title: "似たアドオン", index: 0, variant: "title" },
    ]);

    expect(calls("view_item_list")).toEqual([
      {
        item_list_id: "similar_addons",
        item_list_name: "similar_addons",
        items: [
          {
            item_id: "5",
            item_name: "似たアドオン",
            item_variant: "title",
            index: 0,
            item_list_id: "similar_addons",
            item_list_name: "similar_addons",
          },
        ],
      },
    ]);
  });
});

const acquired = (type: string, id: number) => ({
  content_type: type,
  content_id: String(id),
});

describe("入手の計測", () => {
  const card = (overrides: Partial<Article.Card>): Article.Card => ({
    id: 44,
    title: "カード",
    url: "/users/x/y",
    post_type: "addon-post",
    thumbnail: "/thumb.png",
    categories: [],
    user: { id: 9, name: "作者", url: "/users/x" },
    published_at: "2026/01/01 00:00",
    modified_at: null,
    ...overrides,
  });

  it("カードのダウンロードと掲載先を種類を分けて送る", () => {
    render(
      <>
        <ArticleCard
          article={card({ download_url: "/articles/44/download" })}
        />
        <ArticleCard
          article={card({
            id: 55,
            title: "紹介",
            addon_page_url: "/articles/55/conversion",
          })}
        />
      </>
    );

    fireEvent.click(
      screen.getByRole("link", { name: "カード をダウンロード" })
    );
    middleClick(screen.getByRole("link", { name: "紹介 の掲載先へ" }));

    expect(calls("select_content")).toEqual([
      acquired("addon_download", 44),
      acquired("addon_link", 55),
    ]);
  });

  it.each([
    [{ download_url: "/d" }, "ダウンロードする", "addon_download"],
    [{ addon_page_url: "/c" }, "掲載ページへ", "addon_link"],
  ])("ConversionLink %o のクリックを送る", (url, name, type) => {
    render(
      <ConversionLink article={{ id: 66, ...url } as unknown as Article.List} />
    );

    fireEvent.click(screen.getByRole("link", { name }));

    expect(calls("select_content")).toEqual([acquired(type, 66)]);
  });

  it("マイリストの表は、リストの項目ではなく記事の ID を送る", () => {
    render(
      <ToastProvider>
        <MyListItemsTable
          listId={1}
          onUpdate={vi.fn()}
          items={[
            {
              id: 2,
              note: null,
              position: 1,
              created_at: "2026-01-01 00:00:00",
              article: {
                id: 77,
                title: "保存した記事",
                download_url: "/articles/77/download",
                addon_page_url: "/articles/77/conversion",
              },
            },
          ]}
        />
      </ToastProvider>
    );

    fireEvent.click(screen.getByRole("link", { name: "ダウンロード" }));
    fireEvent.click(screen.getByRole("link", { name: "掲載ページ" }));

    expect(calls("select_content")).toEqual([
      acquired("addon_download", 77),
      acquired("addon_link", 77),
    ]);
  });
});
