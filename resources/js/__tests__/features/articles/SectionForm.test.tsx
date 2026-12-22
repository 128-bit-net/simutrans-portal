import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, render } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import axios from "axios";
import { SectionForm } from "@/features/articles/forms/SectionForm";
import { useArticleEditor } from "@/hooks/useArticleEditor";

vi.mock("axios", () => ({ default: { post: vi.fn() } }));

const sections = () =>
  (useArticleEditor.getState().article.contents as ArticleContent.Page)
    .sections;

describe("SectionForm の画像アップロード", () => {
  let finish: (value: unknown) => void;

  beforeEach(() => {
    vi.mocked(axios.post).mockReturnValue(
      new Promise((resolve) => (finish = resolve))
    );
    useArticleEditor.setState({
      article: {
        id: 1,
        contents: {
          type: "page",
          thumbnail: null,
          sections: [
            { type: "image", id: null },
            { type: "image", id: 5 },
          ],
        },
      } as unknown as Article.MypageEdit,
      attachments: [],
    });
  });

  const uploadToFirst = async () => {
    const { container } = render(<SectionForm />);
    await userEvent.upload(
      container.querySelectorAll<HTMLInputElement>('input[type="file"]')[0],
      new File(["x"], "a.png", { type: "image/png" })
    );
  };
  const complete = () =>
    act(async () =>
      finish({ status: 201, data: { data: { id: 42, type: "image" } } })
    );

  it("待つ間に並べ替えても、始めた項目に画像を入れる", async () => {
    await uploadToFirst();
    act(() =>
      useArticleEditor
        .getState()
        .updateContents<ArticleContent.Page>((draft) => {
          draft.sections = [...sections()].reverse();
        })
    );
    await complete();

    expect(sections()).toEqual([
      { type: "image", id: 5 },
      { type: "image", id: 42 },
    ]);
  });

  it("待つ間に項目を消したら、ほかの項目の画像は変えない", async () => {
    await uploadToFirst();
    act(() =>
      useArticleEditor
        .getState()
        .updateContents<ArticleContent.Page>((draft) => {
          draft.sections = [sections()[1]];
        })
    );
    await complete();

    expect(sections()).toEqual([{ type: "image", id: 5 }]);
    expect(useArticleEditor.getState().attachments).toHaveLength(1);
  });
});
