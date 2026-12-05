import { useEffect, useRef } from "react";
import Link from "@/components/ui/Link";
import { linkTracking, trackListClick, trackListView } from "@/lib/ga";
import { TitleH4 } from "./TitleH4";

type Props = {
  /** この記事から関連付けた記事 */
  articles: Article.Relational[];
  /** この記事を関連付けた記事 */
  relatedArticles: Article.Relational[];
  preview: boolean;
};

const directions = {
  both: { key: "both", mark: "↔", label: "相互に関連付け" },
  to: { key: "to", mark: "→", label: "この記事から関連付け" },
  from: { key: "from", mark: "←", label: "この記事へ関連付け" },
} as const;

/** 相互の関連は1件にまとめ、相互・この記事から・この記事への順に並べる */
const mergeRelations = (
  articles: Article.Relational[],
  relatedArticles: Article.Relational[]
) => {
  const outgoingIds = new Set(articles.map((a) => a.id));
  const incomingIds = new Set(relatedArticles.map((a) => a.id));

  const both = articles.filter((article) => incomingIds.has(article.id));
  const to = articles.filter((article) => !incomingIds.has(article.id));

  return [
    ...both.map((article) => ({ article, direction: directions.both })),
    ...to.map((article) => ({ article, direction: directions.to })),
    ...relatedArticles
      .filter((article) => !outgoingIds.has(article.id))
      .map((article) => ({ article, direction: directions.from })),
  ];
};

export const ArticleRelation = ({
  articles,
  relatedArticles,
  preview,
}: Props) => {
  const relations = mergeRelations(articles, relatedArticles);
  const items = relations.map(({ article, direction }, index) => ({
    id: article.id,
    title: article.title,
    index,
    variant: direction.key,
  }));

  // クリック率の分母。枠を出した記事を開くごとに 1 回だけ送る
  const viewSent = useRef(false);
  useEffect(() => {
    if (preview || viewSent.current || items.length === 0) {
      return;
    }
    viewSent.current = true;
    trackListView("related_articles", items);
  }, [preview, items]);

  if (relations.length === 0) {
    return null;
  }

  return (
    <div>
      <TitleH4>関連記事</TitleH4>
      <ul>
        {relations.map(({ article, direction }, index) => (
          <li key={article.id} className="flex gap-1.5">
            <span
              aria-hidden="true"
              title={direction.label}
              className="w-4 shrink-0 text-center text-c-sub"
            >
              {direction.mark}
            </span>
            <span className="sr-only">{direction.label}</span>
            <span className="min-w-0 wrap-anywhere">
              <Link
                href={preview ? "#" : `/articles/${article.id}`}
                {...(preview
                  ? {}
                  : linkTracking(() =>
                      trackListClick("related_articles", items[index])
                    ))}
              >
                {article.title}
              </Link>
            </span>
          </li>
        ))}
      </ul>
    </div>
  );
};
