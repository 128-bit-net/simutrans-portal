import { createRoot } from "react-dom/client";
import { createPortal } from "react-dom";
import { LatestArticleCardList } from "../../features/articles/components/LatestArticleCardList";
import { BulkSelection } from "../../features/bulkDownload/BulkSelection";
import { AppWrapper } from "../../components/AppWrapper";
import { ErrorBoundary } from "../../components/ErrorBoundary";
import type { ComponentProps } from "react";

type LatestCardsProps = Omit<
  ComponentProps<typeof LatestArticleCardList>,
  "articles"
> & { dataId: string };

/**
 * 埋め込みデータは描画の中で読み、壊れていてもその区画だけをエラー表示にする（他の区画は描画を続ける）
 */
const LatestCards = ({ dataId, ...props }: LatestCardsProps) => {
  const articles: Article.LatestCard[] = JSON.parse(
    document.getElementById(dataId)?.textContent || "[]"
  );

  return <LatestArticleCardList articles={articles} {...props} />;
};

/**
 * トップ・/latest の新着カード。1 ページに複数（/latest は pak ごと）あるので、
 * data-latest-cards の要素ごとに、指定された id の埋め込みデータ（保存データから作ったカード）を描画する。
 * 選択の帯はページに 1 つにするため、全体を #app-latest-cards の 1 つの React で描画し、カードは各要素へ差し込む
 */
const app = document.getElementById("app-latest-cards");

if (app) {
  const containers = Array.from(
    document.querySelectorAll<HTMLElement>("[data-latest-cards]")
  );
  const isAuthenticated =
    JSON.parse(
      document.getElementById("data-is-authenticated")?.textContent || "false"
    ) === true;

  // 差し込みは要素の中身に足されるので、「読み込み中...」を先に消す
  containers.forEach((container) => container.replaceChildren());

  createRoot(app).render(
    <AppWrapper boundaryName="LatestCardsPage">
      {/* 帯が本文全体の下端に貼り付くよう、間の要素は枠を作らない（contents） */}
      <BulkSelection isAuthenticated={isAuthenticated} className="contents">
        {(renderSelect) =>
          containers.map((container) =>
            createPortal(
              <ErrorBoundary name="LatestCards">
                <LatestCards
                  dataId={container.dataset.latestCards ?? ""}
                  isAuthenticated={isAuthenticated}
                  renderActions={renderSelect}
                  mobileLimit={
                    Number(container.dataset.mobileLimit) || undefined
                  }
                />
              </ErrorBoundary>,
              container,
              container.dataset.latestCards
            )
          )
        }
      </BulkSelection>
    </AppWrapper>
  );
}
