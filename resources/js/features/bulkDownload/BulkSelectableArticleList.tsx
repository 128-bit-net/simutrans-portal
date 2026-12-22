import type { ComponentProps } from "react";
import { ArticleCardList } from "../articles/components/ArticleCardList";
import type { ArticleCardSort } from "../articles/components/ArticleCard";
import { BulkSelection } from "./BulkSelection";

type Props = {
  articles: Article.Card[];
  sort?: ArticleCardSort;
} & Pick<ComponentProps<typeof BulkSelection>, "isAuthenticated" | "download">;

/**
 * 一覧のカードを選んでまとめてダウンロード・マイリストに保存する
 */
export const BulkSelectableArticleList = ({
  articles,
  sort = "modified",
  isAuthenticated = false,
  download,
}: Props) => (
  <BulkSelection isAuthenticated={isAuthenticated} download={download}>
    {(renderSelect) => (
      <ArticleCardList
        articles={articles}
        sort={sort}
        isAuthenticated={isAuthenticated}
        renderActions={renderSelect}
      />
    )}
  </BulkSelection>
);
