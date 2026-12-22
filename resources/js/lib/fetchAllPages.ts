import axios from "axios";

/** 公開 API の per_page の上限 */
const PER_PAGE = 100;

/**
 * ページ分割された一覧を、次のページが無くなるまで順に取得して 1 つの配列で返す。
 * 応答が一覧の形でないときは invalidMessage のエラーを投げる。
 */
export const fetchAllPages = async <T>(
  url: string,
  invalidMessage: string
): Promise<T[]> => {
  const all: T[] = [];

  for (let page = 1; ; page++) {
    const { data } = await axios.get(url, {
      params: { page, per_page: PER_PAGE },
    });
    if (!Array.isArray(data.data)) {
      throw new Error(invalidMessage);
    }
    all.push(...data.data);
    if (!data.links?.next || data.data.length === 0) {
      return all;
    }
  }
};
