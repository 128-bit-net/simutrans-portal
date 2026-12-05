import { useEffect, useRef } from "react";
import Link from "@/components/ui/Link";
import { linkTracking, trackListClick, trackListView } from "@/lib/ga";
import { TitleH4 } from "./TitleH4";

type Props = {
  addons: Article.SimilarAddon[];
  preview: boolean;
};

/**
 * ほかの作者の、種類と pak が同じでタイトルの近いアドオン（サーバーの SimilarAddonFinder）。
 * 関連記事（投稿者が手で選ぶ）とは別の枠。
 * variant は並べ方の名前。並べ方を替えたときに比べられるよう計測に付ける
 */
export const SimilarAddons = ({ addons, preview }: Props) => {
  const items = addons.map((addon, index) => ({
    id: addon.id,
    title: addon.title,
    index,
    variant: "title",
  }));

  // クリック率の分母。枠を出した記事を開くごとに 1 回だけ送る
  const viewSent = useRef(false);
  useEffect(() => {
    if (preview || viewSent.current || items.length === 0) {
      return;
    }
    viewSent.current = true;
    trackListView("similar_addons", items);
  }, [preview, items]);

  if (preview || addons.length === 0) {
    return null;
  }

  return (
    <div>
      <TitleH4>似ているアドオン</TitleH4>
      <ul>
        {addons.map((addon, index) => (
          <li key={addon.id} className="min-w-0 wrap-anywhere">
            <Link
              href={addon.url}
              {...linkTracking(() =>
                trackListClick("similar_addons", items[index])
              )}
            >
              {addon.title}
            </Link>{" "}
            <span className="text-note text-c-sub">{addon.user.name}</span>
          </li>
        ))}
      </ul>
    </div>
  );
};
