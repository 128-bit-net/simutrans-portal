import { useEffect, useRef, useState, type ReactNode } from "react";
import {
  useArticleEditor,
  useIsArticleUpdated,
} from "@/hooks/useArticleEditor";
import axios from "axios";
import { useAxiosError } from "@/hooks/useAxiosError";
import { ArticlePreview } from "./ArticlePreview";
import { ArticleForm } from "./ArticleForm";
import { handleError, isAxiosError } from "@/lib/errorHandler";
import Button from "@/components/ui/Button";
import { canChoosePublish, StatusText } from "./utils/articleUtil";
import { useFillViewportHeight } from "@/hooks/useFillViewportHeight";

const actions = {
  draft: { label: "下書きを保存", result: "下書きを保存しました。" },
  publish: { label: "公開する", result: "記事を公開しました。" },
  update: { label: "公開内容を更新", result: "公開中の記事を更新しました。" },
  reservation: { label: "公開を予約する", result: "公開を予約しました。" },
  private: { label: "非公開で保存", result: "非公開で保存しました。" },
  trash: { label: "ゴミ箱に移す", result: "記事をゴミ箱に移しました。" },
} as const;

type Operation = keyof typeof actions;

/**
 * 保存後の状態に対応する操作。公開中の記事を公開のまま保存するときだけ「更新」とする。
 */
const operationOf = (
  status: ArticleStatus,
  articleId: number | null | undefined,
  initialStatus: ArticleStatus | undefined
): Operation =>
  articleId && status === "publish" && initialStatus === "publish"
    ? "update"
    : status;

/**
 * 保存後の再読み込みで ?saved=操作 を受け取り、その操作の結果を知らせる。
 * ?updated=1 は使わない。共通レイアウトがそれを見てクエリごと消し、汎用の「更新しました」を出すため。
 */
const savedMessage = () => {
  const operation = new URLSearchParams(window.location.search).get("saved");
  if (operation && Object.hasOwn(actions, operation)) {
    return actions[operation as Operation].result;
  }
};

/** 公開すると一覧に載るのに pak が選ばれていないときの確認。更新のたびには聞かない */
const NO_PAK_MESSAGE =
  "Pakが選ばれていません。\nこのまま公開すると、トップの新着やPak別の一覧に載らず、見つけてもらいにくくなります（「その他のpak」と検索には載ります）。\nこのまま進めますか？";

const isAddon = (article: Article.MypageEdit): boolean =>
  article.post_type === "addon-post" ||
  article.post_type === "addon-introduction";

const isMissingPak = (
  article: Article.MypageEdit,
  categories: Category.Grouping
): boolean =>
  isAddon(article) &&
  !categories.pak.some((pak) => article.categories.includes(pak.id));

/** ログインが切れている（401）か、切れて CSRF トークンが合わない（419） */
const isLoginExpired = (error: unknown): boolean =>
  isAxiosError(error) &&
  (error.response?.status === 401 || error.response?.status === 419);

/** 画面がこれより低いときは、編集欄を縮めずページ全体をスクロールさせる */
const MIN_EDITOR_HEIGHT = 240;

export const ArticleEdit = () => {
  const contentRef = useRef<HTMLDivElement>(null);
  const [editorRef, editorHeight] = useFillViewportHeight<HTMLDivElement>({
    minHeight: MIN_EDITOR_HEIGHT,
  });
  const saveInProgress = useRef(false);
  const saved = useRef(false);
  const article = useArticleEditor((s) => s.article);
  const initialStatus = useArticleEditor((s) => s.initialArticle?.status);
  const shouldNotify = useArticleEditor((s) => s.shouldNotify);
  const withoutUpdateModifiedAt = useArticleEditor(
    (s) => s.withoutUpdateModifiedAt
  );
  const followRedirect = useArticleEditor((s) => s.followRedirect);
  const categories = useArticleEditor((s) => s.categories);
  const uploading = useArticleEditor((s) => s.uploadsInProgress > 0);
  const savedShouldNotify = useArticleEditor(
    (s) => s.initialArticle?.notify_on_publish ?? false
  );
  const isDirty =
    useIsArticleUpdated() ||
    shouldNotify !== savedShouldNotify ||
    withoutUpdateModifiedAt ||
    followRedirect ||
    uploading;
  const [panel, setPanel] = useState<"edit" | "preview">("edit");
  const [savingStatus, setSavingStatus] = useState<ArticleStatus | null>(null);
  const saving = savingStatus !== null;
  const [error, setError] = useState<ReactNode>();
  const user = useArticleEditor((s) => s.user);
  const [success, setSuccess] = useState(savedMessage);
  // 公開した記事への案内。編集中の値ではなく、保存済みの値で作る
  const savedArticle = useArticleEditor((s) => s.initialArticle);
  const publishedUrl =
    savedArticle?.status === "publish" && savedArticle.id && user
      ? `/users/${user.nickname ?? user.id}/${savedArticle.slug}`
      : null;

  const { setValidationErrorFrom, clearError } = useAxiosError();
  const operation = operationOf(
    article?.status ?? "draft",
    article?.id,
    initialStatus
  );
  const showPublishChoice = canChoosePublish(article?.status, initialStatus);
  const buttonLabel = (isSaving: boolean, label: string) =>
    isSaving ? "保存中…" : uploading ? "アップロード中…" : label;

  // 再読み込みでまた知らせないよう、受け取ったクエリを消す
  useEffect(() => {
    if (new URLSearchParams(window.location.search).has("saved")) {
      history.replaceState(history.state, "", window.location.pathname);
    }
  }, []);

  useEffect(() => {
    if (!isDirty) return;
    const warn = (event: BeforeUnloadEvent) => {
      if (saved.current) return;
      event.preventDefault();
      event.returnValue = true;
    };
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [isDirty]);

  /**
   * 記事を保存する。statusを渡すとその状態で保存する（ストアの値は変えない）。
   * 「公開する」はステータス欄で公開を選んで保存したときと同じ内容を送る。
   */
  const save = async (status: ArticleStatus = article.status) => {
    if (saveInProgress.current || saved.current || uploading) return;
    const nextOperation = operationOf(status, article.id, initialStatus);
    if (
      (nextOperation === "publish" || nextOperation === "reservation") &&
      isMissingPak(article, categories) &&
      !window.confirm(NO_PAK_MESSAGE)
    ) {
      return;
    }
    saveInProgress.current = true;
    setSavingStatus(status);
    setError(undefined);
    setSuccess(undefined);
    // 前回のエラーを消す。同じエラーで再度失敗したとき、閉じた折りたたみがまた開くようにする
    clearError();

    try {
      const url = article.id
        ? "/api/v2/articles/" + article.id
        : "/api/v2/articles";
      const res = await axios.post(url, {
        article: status === article.status ? article : { ...article, status },
        should_notify: shouldNotify,
        without_update_modified_at: withoutUpdateModifiedAt,
        follow_redirect: followRedirect,
      });
      saved.current = true;
      window.location.replace(
        "/mypage/articles/edit/" +
          res.data.article_id +
          "?saved=" +
          nextOperation
      );
    } catch (error) {
      if (setValidationErrorFrom(error)) {
        setError("入力内容を確認してください。");
        setPanel("edit");
        requestAnimationFrame(() =>
          contentRef.current?.scrollTo({ top: 0, behavior: "smooth" })
        );
      } else if (isLoginExpired(error)) {
        setError(
          <>
            ログインが切れたため保存できませんでした。入力内容は保持しています。この画面は閉じずに、
            <a
              href="/login"
              target="_blank"
              rel="noopener noreferrer"
              className="v2-link"
            >
              別のタブでログイン
            </a>
            してから、もう一度保存してください。
          </>
        );
      } else {
        setError(
          "保存できませんでした。入力内容を保持しています。もう一度お試しください。"
        );
        handleError(error, {
          component: "ArticleEdit",
          action: "save",
          silent: true,
        });
      }
    } finally {
      saveInProgress.current = false;
      setSavingStatus(null);
    }
  };
  if (!article || !article.post_type) return null;

  return (
    <>
      {success && (
        <p role="status" className="my-3 text-c-primary">
          {success}
          {publishedUrl && (
            <>
              {" "}
              <a
                href={publishedUrl}
                target="_blank"
                rel="noopener noreferrer"
                className="v2-link"
              >
                公開ページを見る
              </a>
              {success === actions.publish.result &&
                isAddon(savedArticle) &&
                !isMissingPak(savedArticle, categories) && (
                  <span className="block text-sm text-c-sub">
                    トップなどの新着に載るまで、10分ほどかかることがあります。
                  </span>
                )}
            </>
          )}
        </p>
      )}
      <label className="mb-3 inline-flex items-center gap-3 rounded-lg border border-c-sub/20 px-3 py-2 lg:hidden">
        <span className="text-sm font-medium">プレビュー表示</span>
        <span className="relative inline-flex">
          <input
            type="checkbox"
            role="switch"
            aria-controls="article-edit-panel article-preview-panel"
            checked={panel === "preview"}
            onChange={(event) =>
              setPanel(event.target.checked ? "preview" : "edit")
            }
            className="peer sr-only"
          />
          <span
            aria-hidden="true"
            className="h-6 w-11 rounded-full bg-slate-500 transition-colors peer-checked:bg-blue-700 peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-blue-700"
          />
          <span
            aria-hidden="true"
            className="pointer-events-none absolute top-1 left-1 size-4 rounded-full bg-white transition-transform peer-checked:translate-x-5"
          />
        </span>
        <span aria-hidden="true" className="text-sm text-c-sub">
          {panel === "preview" ? "表示中" : "オフ（編集中）"}
        </span>
      </label>

      {/* 編集欄とプレビュー欄だけをスクロールさせ、保存操作は画面の下端に置く */}
      <div
        ref={editorRef}
        style={{ height: editorHeight }}
        className="flex flex-col"
      >
        <div className="flex min-h-0 flex-1 flex-col gap-y-0 lg:grid lg:grid-cols-2">
          <div
            ref={contentRef}
            id="article-edit-panel"
            aria-label="編集欄"
            className={
              "min-w-0 overflow-y-auto pr-4 pb-10 " +
              (panel === "edit" ? "" : "hidden lg:block")
            }
          >
            <fieldset disabled={saving} className="min-w-0">
              <ArticleForm />
            </fieldset>
          </div>
          <div
            id="article-preview-panel"
            aria-label="プレビュー欄"
            className={
              "min-w-0 overflow-y-auto lg:pl-4 pb-10 v2-divider pt-4 lg:border-t-0 " +
              (panel === "preview" ? "" : "hidden lg:block")
            }
          >
            <ArticlePreview />
          </div>
        </div>
        <div className="sticky bottom-0 z-10 shrink-0 v2-divider bg-white pt-4 space-y-2">
          {error && (
            <p role="alert" className="text-sm">
              {error}
            </p>
          )}
          <div className="flex flex-wrap items-center gap-3">
            {showPublishChoice ? (
              <>
                <Button
                  onClick={() => save("publish")}
                  size="lg"
                  disabled={saving || uploading}
                >
                  {buttonLabel(
                    savingStatus === "publish",
                    actions.publish.label
                  )}
                </Button>
                <Button
                  variant="subOutline"
                  onClick={() => save("draft")}
                  size="lg"
                  disabled={saving || uploading}
                >
                  {buttonLabel(savingStatus === "draft", actions.draft.label)}
                </Button>
              </>
            ) : (
              <Button
                onClick={() => save()}
                size="lg"
                disabled={saving || uploading}
              >
                {buttonLabel(saving, actions[operation].label)}
              </Button>
            )}
            <p className="text-sm text-c-sub">
              {showPublishChoice
                ? "下書きはタイトルと記事URLだけで保存できます。予約投稿・非公開はステータス欄で選べます。"
                : `保存後の状態は「${StatusText[article.status]}」です。`}
              {isDirty && !saving && " 未保存の変更があります。"}
            </p>
          </div>
        </div>
      </div>
    </>
  );
};
