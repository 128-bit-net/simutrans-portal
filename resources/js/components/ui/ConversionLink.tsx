import { acquisitionTracking } from "@/lib/ga";

type Props = {
  article: Article.List;
};
export default function ConversionLink({ article }: Props) {
  if (article.download_url) {
    return (
      <a
        className="v2-button v2-button-md v2-button-primary inline-block font-semibold"
        href={article.download_url}
        {...acquisitionTracking("addon_download", article.id as number)}
        target="_blank"
        rel="noopener noreferrer"
      >
        ダウンロードする
      </a>
    );
  }

  if (article.addon_page_url) {
    return (
      <a
        href={article.addon_page_url}
        className="v2-link-external"
        {...acquisitionTracking("addon_link", article.id as number)}
      >
        掲載ページへ
      </a>
    );
  }

  return null;
}
