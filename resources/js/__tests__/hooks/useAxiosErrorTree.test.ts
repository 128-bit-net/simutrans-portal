import { beforeEach, describe, expect, it } from "vitest";
import { useAxiosError } from "@/hooks/useAxiosError";

describe("useAxiosError のツリー検索", () => {
  beforeEach(() => {
    useAxiosError.getState().setError({
      errors: {
        "article.articles": ["多すぎます。"],
        "article.articles.0": ["存在しません。"],
        "article.articles_extra": ["別のキー。"],
        "article.tags.1": ["存在しません。"],
      },
      message: null,
    });
  });

  it("キー自身と配下のキーを見つける。前方一致だけの別キーは含めない", () => {
    const { hasErrorTree } = useAxiosError.getState();
    expect(hasErrorTree("article.articles")).toBe(true);
    expect(hasErrorTree("article.tags")).toBe(true);
    expect(hasErrorTree("article.contents")).toBe(false);
    expect(hasErrorTree("article.art")).toBe(false);
  });

  it("配下のメッセージを重複なしでまとめる", () => {
    const { getErrorTree } = useAxiosError.getState();
    expect(getErrorTree("article.articles")).toBe(
      "多すぎます。、存在しません。"
    );
    expect(getErrorTree("article.tags")).toBe("存在しません。");
    expect(getErrorTree("article.contents")).toBeNull();
  });
});

describe("useAxiosError の読み取り関数", () => {
  // React Compiler は参照が同じ関数の呼び出し結果を使い回す。
  // Vitest では Compiler を使わないため、参照が変わることを直接確かめる
  it("エラーが変わると参照も変わり、新しい内容を返す", () => {
    const { setError, clearError } = useAxiosError.getState();
    clearError();
    const before = useAxiosError.getState();
    expect(before.getError("user.name")).toBeNull();

    setError({ errors: { "user.name": ["必須です。"] }, message: null });

    const after = useAxiosError.getState();
    expect(after.getError).not.toBe(before.getError);
    expect(after.hasError).not.toBe(before.hasError);
    expect(after.getErrorTree).not.toBe(before.getErrorTree);
    expect(after.hasErrorTree).not.toBe(before.hasErrorTree);
    expect(after.getError("user.name")).toBe("必須です。");

    clearError();
    expect(useAxiosError.getState().getError("user.name")).toBeNull();
  });
});
