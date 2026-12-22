import type { MyListItemShow } from "@/types/models";
import type { SelectableArticle } from "@/features/bulkDownload/useBulkSelection";

/**
 * まとめてダウンロードで選べる形にする。非公開の記事（url が無い）は null
 */
export const toSelectableArticle = ({
  article,
}: MyListItemShow): SelectableArticle | null =>
  article.url ? { ...article, url: article.url } : null;

export const toSelectableArticles = (
  items: MyListItemShow[]
): SelectableArticle[] =>
  items.map(toSelectableArticle).filter((article) => article !== null);
