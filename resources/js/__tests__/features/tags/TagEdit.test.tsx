import { useState } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import axios from "axios";
import { TagEdit } from "@/features/tags/TagEdit";
import { AppWrapper } from "@/components/AppWrapper";

vi.mock("axios", () => ({ default: { post: vi.fn() } }));

const makeTag = (id: number, name: string) =>
  ({
    id,
    name,
    description: null,
    editable: true,
    articles_count: 0,
    created_by: null,
    last_modified_by: null,
    last_modified_at: "2025-01-01T00:00:00Z",
  }) as unknown as Tag.MypageEdit;

const Page = () => {
  const [tags, setTags] = useState([makeTag(101, "既存タグ")]);
  return (
    <AppWrapper>
      <TagEdit tags={tags} onChangeTags={setTags} />
    </AppWrapper>
  );
};

describe("TagEdit", () => {
  beforeEach(() => {
    vi.mocked(axios.post).mockReset();
  });

  it("検索語を名前の初期値にして作成し、一覧に加える", async () => {
    vi.mocked(axios.post).mockResolvedValue({
      data: { data: makeTag(202, "新しいタグ") },
    });
    const user = userEvent.setup();
    render(<Page />);

    await user.type(screen.getByRole("searchbox"), "新しいタグ");
    await user.click(screen.getByRole("button", { name: "作成" }));
    expect(screen.getByRole("textbox", { name: "名前" })).toHaveValue(
      "新しいタグ"
    );
    await user.click(screen.getByRole("button", { name: "保存" }));

    expect(
      await screen.findByRole("cell", { name: "新しいタグ" })
    ).toBeInTheDocument();
  });

  it("入力内容の誤りを欄の上に出す", async () => {
    vi.mocked(axios.post).mockRejectedValue({
      isAxiosError: true,
      response: {
        status: 422,
        data: { errors: { name: ["同じ名前のタグがあります"] } },
      },
    });
    const user = userEvent.setup();
    render(<Page />);

    await user.click(screen.getByRole("button", { name: "作成" }));
    await user.click(screen.getByRole("button", { name: "保存" }));

    expect(
      await screen.findByText("同じ名前のタグがあります")
    ).toBeInTheDocument();
  });

  it("失敗したときは、ダイアログでは知らせない", async () => {
    const alert = vi.spyOn(window, "alert").mockImplementation(() => {});
    vi.mocked(axios.post).mockRejectedValue(new Error("通信に失敗しました"));
    const user = userEvent.setup();
    render(<Page />);

    await user.click(screen.getByRole("button", { name: "作成" }));
    await user.click(screen.getByRole("button", { name: "保存" }));

    expect(await screen.findByText("通信に失敗しました")).toBeInTheDocument();
    expect(alert).not.toHaveBeenCalled();
  });
});
