import { StrictMode } from "react";
import { fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { SimilarAddons } from "@/features/articles/components/SimilarAddons";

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

const calls = (name: string) =>
  gtag.mock.calls.filter((call) => call[1] === name).map((call) => call[2]);

const addons = [
  {
    id: 11,
    title: "似たアドオンA",
    url: "https://example.test/articles/11",
    user: { name: "作者A" },
  },
  {
    id: 22,
    title: "似たアドオンB",
    url: "https://example.test/articles/22",
    user: { name: "作者B" },
  },
  {
    id: 33,
    title: "似たアドオンC",
    url: "https://example.test/articles/33",
    user: { name: "作者C" },
  },
];

const item = (id: number, title: string, index: number) => ({
  item_id: String(id),
  item_name: title,
  item_variant: "title",
  index,
  item_list_id: "similar_addons",
  item_list_name: "similar_addons",
});

describe("記事詳細の似ているアドオン", () => {
  it("見出し・リンク・作者名を、渡した順に表示する", () => {
    render(<SimilarAddons addons={addons} preview={false} />);

    expect(
      screen.getByRole("heading", { name: "似ているアドオン" })
    ).toBeInTheDocument();
    expect(screen.getAllByRole("listitem").map((li) => li.textContent)).toEqual(
      ["似たアドオンA 作者A", "似たアドオンB 作者B", "似たアドオンC 作者C"]
    );
    expect(screen.getByRole("link", { name: "似たアドオンB" })).toHaveAttribute(
      "href",
      "https://example.test/articles/22"
    );
  });

  it("0 件なら何も表示しない", () => {
    const { container } = render(<SimilarAddons addons={[]} preview={false} />);

    expect(container).toBeEmptyDOMElement();
  });

  it("プレビューでは何も表示せず、何も送らない", () => {
    const { container } = render(<SimilarAddons addons={addons} preview />);

    expect(container).toBeEmptyDOMElement();
    expect(gtag).not.toHaveBeenCalled();
  });

  it("表示を並べ方の名前を付けて 1 回だけ送る（再描画しても増えない）", () => {
    const tree = (
      <StrictMode>
        <SimilarAddons addons={addons} preview={false} />
      </StrictMode>
    );
    const { rerender } = render(tree);
    rerender(tree);

    expect(calls("view_item_list")).toEqual([
      {
        item_list_id: "similar_addons",
        item_list_name: "similar_addons",
        items: [
          item(11, "似たアドオンA", 0),
          item(22, "似たアドオンB", 1),
          item(33, "似たアドオンC", 2),
        ],
      },
    ]);
  });

  it("0 件なら表示を送らない", () => {
    render(<SimilarAddons addons={[]} preview={false} />);

    expect(gtag).not.toHaveBeenCalled();
  });

  it("クリックで押したアドオンの位置を送る", () => {
    render(<SimilarAddons addons={addons} preview={false} />);

    fireEvent.click(screen.getByRole("link", { name: "似たアドオンC" }));

    expect(calls("select_item")).toEqual([
      {
        item_list_id: "similar_addons",
        item_list_name: "similar_addons",
        items: [item(33, "似たアドオンC", 2)],
      },
    ]);
  });
});
