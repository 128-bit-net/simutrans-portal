import React from "react";
import { describe, expect, it, beforeEach, vi } from "vitest";
import { act, fireEvent, screen, waitFor } from "@testing-library/react";

let rendered: Array<{ titles: string[]; isAuthenticated?: boolean }> = [];

vi.mock("../../../features/articles/components/LatestArticleCardList", () => ({
  LatestArticleCardList: ({
    articles,
    isAuthenticated,
    renderActions,
  }: {
    articles: Array<{ title: string }>;
    isAuthenticated: boolean;
    renderActions: (article: { title: string }) => React.ReactNode;
  }) => {
    rendered.push({ titles: articles.map((a) => a.title), isAuthenticated });
    return (
      <ul data-testid="cards">
        {articles.map((a) => (
          <li key={a.title}>
            {a.title}
            {renderActions(a)}
          </li>
        ))}
      </ul>
    );
  },
}));

vi.mock("../../../components/ErrorBoundary", () => ({
  // 本物と同じく、描画中のエラーをその区画で止める
  ErrorBoundary: class extends React.Component<
    { children: React.ReactNode },
    { failed: boolean }
  > {
    state = { failed: false };
    static getDerivedStateFromError() {
      return { failed: true };
    }
    render() {
      return this.state.failed ? "表示できませんでした" : this.props.children;
    }
  },
}));

describe("LatestCardsPage", () => {
  beforeEach(() => {
    rendered = [];
    vi.resetModules();
  });

  it("/latest のように新着が複数あれば、それぞれ指定された埋め込みデータで描画する", async () => {
    document.body.innerHTML = `
      <script id="data-latest-cards-pak128" type="application/json">[{"title":"a1"},{"title":"a2"}]</script>
      <div id="first" data-latest-cards="data-latest-cards-pak128">読み込み中...</div>
      <script id="data-latest-cards-pak64" type="application/json">[{"title":"b1"}]</script>
      <div id="second" data-latest-cards="data-latest-cards-pak64">読み込み中...</div>
      <div id="app-latest-cards"></div>
      <script id="data-is-authenticated" type="application/json"> true </script>
    `;

    await act(async () => {
      await import("../../../front/pages/LatestCardsPage");
    });

    await waitFor(() => {
      expect(document.getElementById("first")?.textContent).toBe("a1a2");
      expect(document.getElementById("second")?.textContent).toBe("b1");
    });
    expect(rendered).toEqual([
      { titles: ["a1", "a2"], isAuthenticated: true },
      { titles: ["b1"], isAuthenticated: true },
    ]);
  });

  it("埋め込みデータが壊れた区画があっても、ほかの区画は描画する", async () => {
    vi.spyOn(console, "error").mockImplementation(() => {});
    document.body.innerHTML = `
      <script id="data-latest-cards-pak128" type="application/json">{broken</script>
      <div id="first" data-latest-cards="data-latest-cards-pak128">読み込み中...</div>
      <script id="data-latest-cards-pak64" type="application/json">[{"title":"b1"}]</script>
      <div id="second" data-latest-cards="data-latest-cards-pak64">読み込み中...</div>
      <div id="app-latest-cards"></div>
    `;

    await act(async () => {
      await import("../../../front/pages/LatestCardsPage");
    });

    await waitFor(() => {
      expect(document.getElementById("second")?.textContent).toBe("b1");
    });
    expect(document.getElementById("first")?.textContent).toBe(
      "表示できませんでした"
    );
    // エラーが起きると React が全体を描き直すことがあるので、回数は問わない
    expect(rendered).toContainEqual({ titles: ["b1"], isAuthenticated: false });
  });

  it("ログイン状態が無ければ未ログインとして扱う", async () => {
    document.body.innerHTML = `
      <script id="data-latest-cards-top" type="application/json">[{"title":"c1"}]</script>
      <div data-latest-cards="data-latest-cards-top"></div>
      <div id="app-latest-cards"></div>
    `;

    await act(async () => {
      await import("../../../front/pages/LatestCardsPage");
    });

    await waitFor(() => {
      expect(rendered).toEqual([{ titles: ["c1"], isAuthenticated: false }]);
    });
  });

  it("どの区画で選んでも、ページに 1 つの選択の帯にまとまる", async () => {
    window.sessionStorage.clear();
    const card = (id: number) =>
      JSON.stringify([
        {
          id,
          title: `記事${id}`,
          url: "/a",
          download_url: `/articles/${id}/download`,
        },
      ]);
    document.body.innerHTML = `
      <script id="data-latest-cards-pak128" type="application/json">${card(1)}</script>
      <div id="first" data-latest-cards="data-latest-cards-pak128"></div>
      <script id="data-latest-cards-pak64" type="application/json">${card(2)}</script>
      <div id="second" data-latest-cards="data-latest-cards-pak64"></div>
      <div id="app-latest-cards"></div>
    `;
    await act(async () => {
      await import("../../../front/pages/LatestCardsPage");
    });

    fireEvent.click(await screen.findByLabelText("記事1 を選ぶ"));
    fireEvent.click(screen.getByLabelText("記事2 を選ぶ"));

    const bands = screen.getAllByRole("region", { name: "選択中のアドオン" });
    expect(bands).toHaveLength(1);
    expect(bands[0]).toHaveTextContent("2 件を選択中");
  });
});
