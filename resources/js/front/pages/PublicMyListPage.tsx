import { useEffect, useState } from "react";
import ReactDOM from "react-dom/client";
import type { MyListItemShow } from "@/types/models";
import { acquisitionTracking } from "@/lib/ga";
import { BulkSelection } from "@/features/bulkDownload/BulkSelection";
import {
  toSelectableArticle,
  toSelectableArticles,
} from "@/features/mylist/selectableArticles";
import { fetchAllPages } from "@/lib/fetchAllPages";

/**
 * 公開マイリスト表示ページ
 */
const PublicMyListPage = ({
  mylistSlug,
  isAuthenticated,
}: {
  mylistSlug: string;
  isAuthenticated: boolean;
}) => {
  const [items, setItems] = useState<MyListItemShow[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const fetchItems = async () => {
      try {
        setItems(
          await fetchAllPages<MyListItemShow>(
            `/api/v1/mylist/public/${mylistSlug}`,
            "アイテムの取得に失敗しました"
          )
        );
      } catch (err) {
        setError(err instanceof Error ? err.message : "エラーが発生しました");
      } finally {
        setIsLoading(false);
      }
    };

    fetchItems();
  }, [mylistSlug]);

  return (
    <BulkSelection
      isAuthenticated={isAuthenticated}
      selectAllTargets={toSelectableArticles(items)}
    >
      {(renderSelect) => (
        <div>
          {/* エラー表示 */}
          {error && (
            <div className="v2-card v2-card-danger mb-6" role="alert">
              <p className="v2-text-body">{error}</p>
            </div>
          )}

          {/* アイテム一覧 */}
          {isLoading ? (
            <div className="v2-card v2-card-main">
              <p className="v2-text-body v2-text-sub">読み込み中...</p>
            </div>
          ) : items.length === 0 ? (
            <div className="v2-card v2-card-main">
              <p className="v2-text-body v2-text-sub">アイテムがありません</p>
            </div>
          ) : (
            <div className="space-y-4">
              <p className="text-sm v2-text-sub">全 {items.length} 件</p>
              {items.map((item) => {
                const selectable = toSelectableArticle(item);
                return (
                  <div key={item.id} className="v2-card v2-card-main">
                    <div className="flex gap-4">
                      {/* サムネイル */}
                      <div className="shrink-0 w-24 h-24">
                        {item.article &&
                        "thumbnail" in item.article &&
                        item.article.thumbnail ? (
                          <img
                            src={item.article.thumbnail}
                            alt={item.article.title}
                            className="w-full h-full object-cover rounded"
                          />
                        ) : (
                          <div className="w-full h-full v2-card v2-card-sub p-0 flex items-center justify-center">
                            <span className="v2-text-sub text-sm">
                              No Image
                            </span>
                          </div>
                        )}
                      </div>

                      {/* 記事情報 */}
                      <div className="flex-1 min-w-0">
                        <h3 className="v2-text-h4 mb-2 truncate">
                          {item.article &&
                          "url" in item.article &&
                          item.article.url ? (
                            <a
                              href={item.article.url}
                              target="_blank"
                              rel="noopener noreferrer"
                              className="v2-link"
                            >
                              {item.article.title}
                            </a>
                          ) : (
                            <span>{item.article?.title}</span>
                          )}
                        </h3>

                        {/* 投稿者情報 */}
                        {item.article && "user" in item.article && (
                          <p className="text-sm v2-text-sub mb-2">
                            投稿者: {item.article.user?.name || "不明"}
                          </p>
                        )}

                        {/* 追加日 */}
                        <p className="text-sm v2-text-sub mb-2">
                          追加日:{" "}
                          {new Date(item.created_at).toLocaleDateString(
                            "ja-JP"
                          )}
                        </p>

                        {/* リンク */}
                        {item.article.download_url && (
                          <p className="text-sm v2-text-sub mb-2">
                            <a
                              className="v2-button v2-button-md v2-button-primary inline-block"
                              href={item.article.download_url}
                              {...acquisitionTracking(
                                "addon_download",
                                item.article.id
                              )}
                              target="_blank"
                              rel="noopener noreferrer"
                            >
                              ダウンロード
                            </a>
                          </p>
                        )}
                        {item.article.addon_page_url && (
                          <p className="text-sm v2-text-sub mb-2">
                            <a
                              href={item.article.addon_page_url}
                              {...acquisitionTracking(
                                "addon_link",
                                item.article.id
                              )}
                              className="v2-button v2-button-md v2-button-primary inline-block"
                            >
                              掲載ページ
                            </a>
                          </p>
                        )}

                        {selectable && renderSelect(selectable)}

                        {/* メモ */}
                        {item.note && (
                          <div className="bg-yellow-50 border border-yellow-200 rounded p-2 mt-2">
                            <p className="text-sm text-gray-700 wrap-break-word">
                              {item.note}
                            </p>
                          </div>
                        )}
                      </div>
                    </div>
                  </div>
                );
              })}
            </div>
          )}
        </div>
      )}
    </BulkSelection>
  );
};

// Reactマウント
import { AppWrapper } from "../../components/AppWrapper";

const container = document.getElementById("app-public-mylist");
if (container) {
  const mylistSlug = container.getAttribute("data-mylist-slug");
  if (!mylistSlug) {
    throw new Error("MyList slug is not provided");
  }
  const isAuthenticated = JSON.parse(
    document.getElementById("data-is-authenticated")?.textContent || "false"
  );
  const root = ReactDOM.createRoot(container);
  root.render(
    <AppWrapper boundaryName="PublicMyListPage">
      <PublicMyListPage
        mylistSlug={mylistSlug}
        isAuthenticated={isAuthenticated}
      />
    </AppWrapper>
  );
}
