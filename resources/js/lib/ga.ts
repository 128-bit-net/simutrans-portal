/**
 * GA4 に送るクリック計測。
 *
 * GA 管理画面でカスタム定義を登録しなくても集計できるよう、標準のイベントとパラメータだけを使う。
 * どのページで起きたかは、GA が自動で付ける pagePath で分かる。
 * gtag は本番だけで読み込む（views/components/partials/ga.blade.php）ので、無ければ何もしない。
 *
 * - 記事一覧の枠（関連記事・似ているアドオン）: view_item_list（表示）と select_item（クリック）。枠は itemListName で区別する
 * - 入手: select_content。contentType が入手の種類、contentId が記事 ID
 */

declare global {
  interface Window {
    gtag?: (
      command: "event",
      name: string,
      params: Record<string, unknown>
    ) => void;
  }
}

const send = (name: string, params: Record<string, unknown>): void => {
  window.gtag?.("event", name, params);
};

/** 記事を並べる枠の名前（GA の itemListName） */
export type ItemListName = "related_articles" | "similar_addons";

export type ListItem = {
  id: number;
  title: string;
  /** 枠の中の並び順（0 始まり） */
  index: number;
  /** GA の itemVariant。関連記事では関連付けの向き、似ているアドオンでは並べ方の名前 */
  variant: string;
};

const toGaItem = (list: ItemListName, item: ListItem) => ({
  item_id: String(item.id),
  item_name: item.title,
  item_variant: item.variant,
  index: item.index,
  item_list_id: list,
  item_list_name: list,
});

export const trackListView = (list: ItemListName, items: ListItem[]): void => {
  send("view_item_list", {
    item_list_id: list,
    item_list_name: list,
    items: items.map((item) => toGaItem(list, item)),
  });
};

export const trackListClick = (list: ItemListName, item: ListItem): void => {
  send("select_item", {
    item_list_id: list,
    item_list_name: list,
    items: [toGaItem(list, item)],
  });
};

/**
 * addon_download: ファイルのダウンロード / addon_bulk_download: まとめてダウンロードの 1 件 /
 * addon_link: 外部の配布先へ移動
 */
export type AcquisitionType =
  "addon_download" | "addon_bulk_download" | "addon_link";

export const trackAcquisition = (
  type: AcquisitionType,
  articleId: number
): void => {
  send("select_content", {
    content_type: type,
    content_id: String(articleId),
  });
};

/**
 * リンクに展開するハンドラ。左クリック（Ctrl 併用を含む）と中クリックを 1 回ずつ数える。
 * 右クリックでは数えない。遷移は止めない（gtag は離脱時もビーコンで送る）
 */
export const linkTracking = (track: () => void) => ({
  onClick: () => track(),
  onAuxClick: (event: { button: number }) => {
    if (event.button === 1) {
      track();
    }
  },
});

export const acquisitionTracking = (type: AcquisitionType, articleId: number) =>
  linkTracking(() => trackAcquisition(type, articleId));
