import Link from "@/components/ui/Link";
import { TitleH4 } from "./TitleH4";

type Props = {
  /** この記事から関連付けた記事 */
  articles: Article.Relational[];
  /** この記事を関連付けた記事 */
  relatedArticles: Article.Relational[];
  preview: boolean;
};

const directions = {
  both: { mark: "↔", label: "相互に関連付け" },
  to: { mark: "→", label: "この記事から関連付け" },
  from: { mark: "←", label: "この記事へ関連付け" },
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

  if (relations.length === 0) {
    return null;
  }

  return (
    <div>
      <TitleH4>関連記事</TitleH4>
      <ul>
        {relations.map(({ article, direction }) => (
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
              <Link href={preview ? "#" : `/articles/${article.id}`}>
                {article.title}
              </Link>
            </span>
          </li>
        ))}
      </ul>
    </div>
  );
};
