import { format } from "date-fns";

export const articleFilter = (
  articles: Article.MypageShow[],
  criteria: string
) => {
  const q = criteria.trim().toLowerCase();
  if (!q) return articles;

  return articles.filter((t) => t.title.toLowerCase().includes(q));
};

export const PostTypeText: Record<ArticlePostType, string> = {
  "addon-post": "アドオン投稿",
  "addon-introduction": "アドオン紹介",
  page: "記事",
  markdown: "記事（マークダウン）",
};

/**
 * 「公開する」と「下書きを保存」を並べて出すか。
 * 下書きとして始まった記事（新規を含む）で、ステータスが下書きか公開のときだけ出す。
 * 公開中・予約・非公開の記事は、うっかり状態が変わらないよう従来どおりステータスに従う1つの操作にする。
 */
export const canChoosePublish = (
  status: ArticleStatus | undefined,
  initialStatus: ArticleStatus | undefined
) =>
  (status === "draft" || status === "publish") &&
  (initialStatus ?? "draft") === "draft";

export const StatusText: Record<ArticleStatus, string> = {
  publish: "公開中",
  reservation: "予約中",
  draft: "下書き",
  trash: "ゴミ箱",
  private: "非公開",
};

export const StatusClass: Record<ArticleStatus, string> = {
  publish: "bg-white hover:bg-c-sub/10",
  reservation: "bg-green-100 hover:bg-green-200",
  draft: "bg-orange-100 hover:bg-orange-200",
  trash: "bg-c-sub/20 hover:bg-c-sub/40",
  private: "bg-c-sub/20 hover:bg-c-sub/40",
};

export const deepCopy = <T>(obj: T): T => {
  return JSON.parse(JSON.stringify(obj));
};

export const createContents = (postType: ArticlePostType) => {
  switch (postType) {
    case "page":
      return {
        type: "page",
        thumbnail: null,
        sections: [],
      } as ArticleContent.Page;
    case "addon-post":
      return {
        type: "addon-post",
        thumbnail: null,
        description: null,
        file: null,
        author: null,
        license: null,
        thanks: null,
      } as ArticleContent.AddonPost;
    case "addon-introduction":
      return {
        type: "addon-introduction",
        thumbnail: null,
        description: null,
        link: null,
        author: null,
        license: null,
        thanks: null,
        agreement: false,
        exclude_link_check: false,
      } as ArticleContent.AddonIntroduction;
    case "markdown":
      return {
        type: "markdown",
        thumbnail: null,
        markdown: null,
      } as ArticleContent.Markdown;
    default:
      throw new Error("invalid post type");
  }
};
export const createArticle = (
  postType: ArticlePostType,
  user: User.MypageShow
) => {
  return {
    id: null,
    user_id: user.id,
    title: "",
    slug: "",
    post_type: postType,
    status: "draft",
    contents: createContents(postType),
    categories: [],
    tags: [],
    articles: [],
    attachments: [],
    published_at: null,
    modified_at: null,
    created_at: null,
    updated_at: null,
  } as Article.MypageEdit;
};

export const typedKeys = <T extends object>(obj: T): (keyof T)[] => {
  return Object.keys(obj) as (keyof T)[];
};

export const formatArticleDate = (dateStr: string | null) => {
  if (!dateStr) return "-";
  const date = new Date(dateStr);
  return format(date, "yyyy/MM/dd HH:mm");
};
