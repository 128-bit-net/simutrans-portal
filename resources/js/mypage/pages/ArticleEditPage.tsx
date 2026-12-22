import { createRoot } from "react-dom/client";
import { useEffect } from "react";
import { useArticleEditor } from "../../hooks/useArticleEditor";
import { ArticleEdit } from "../../features/articles/ArticleEdit";
import { AppWrapper } from "../../components/AppWrapper";

const el = (id: string) => document.getElementById(id);
const app = el("app-article-edit");

if (app) {
  const App = () => {
    const init = useArticleEditor((s) => s.init);

    useEffect(() => {
      const article: Article.MypageEdit = JSON.parse(
        el("data-article")!.textContent!
      );
      init({
        user: JSON.parse(el("data-user")!.textContent!),
        article,
        attachments: JSON.parse(el("data-attachments")!.textContent!),
        tags: JSON.parse(el("data-tags")!.textContent!),
        categories: JSON.parse(el("data-categories")!.textContent!),
        relationalArticles: JSON.parse(
          el("data-relational-articles")!.textContent!
        ),
        // 予約中の記事は、保存し直しても前に選んだ希望が消えないようにする
        shouldNotify: article.notify_on_publish ?? false,
        withoutUpdateModifiedAt: false,
        followRedirect: false,
      });
    }, [init]);

    return <ArticleEdit />;
  };

  createRoot(app).render(
    <AppWrapper boundaryName="ArticleEditPage">
      <App />
    </AppWrapper>
  );
}
