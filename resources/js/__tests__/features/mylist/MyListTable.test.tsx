import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import userEvent from "@testing-library/user-event";
import axios from "axios";
import { MyListEditModal, MyListTable } from "@/features/mylist/MyListTable";
import { AppWrapper } from "@/components/AppWrapper";
import { ToastProvider } from "@/providers/ToastProvider";
import type { MyListShow } from "@/types/models/MyList";

vi.mock("axios", () => ({ default: vi.fn() }));

describe("MyListTable コンポーネント", () => {
  const mockLists: MyListShow[] = [
    {
      id: 1,
      user_id: 1,
      title: "お気に入りアドオン",
      note: "よく使うアドオンリスト",
      is_public: true,
      slug: "abc-123",
      items_count: 5,
      created_at: "2025-01-01 10:00:00",
      updated_at: "2025-01-02 12:00:00",
    },
    {
      id: 2,
      user_id: 1,
      title: "保存用リスト",
      note: null,
      is_public: false,
      slug: null,
      items_count: 2,
      created_at: "2025-01-03 14:00:00",
      updated_at: "2025-01-03 14:00:00",
    },
  ];

  it("マイリスト一覧が表示される", () => {
    const onEdit = vi.fn();
    const onDelete = vi.fn();

    render(
      <ToastProvider>
        <MyListTable lists={mockLists} onEdit={onEdit} onDelete={onDelete} />
      </ToastProvider>
    );

    expect(screen.getByText("お気に入りアドオン")).toBeInTheDocument();
    expect(screen.getByText("保存用リスト")).toBeInTheDocument();
  });

  it("公開リストに公開バッジが表示される", () => {
    const onEdit = vi.fn();
    const onDelete = vi.fn();

    render(
      <ToastProvider>
        <MyListTable lists={mockLists} onEdit={onEdit} onDelete={onDelete} />
      </ToastProvider>
    );

    expect(screen.getByText("公開")).toBeInTheDocument();
  });

  it("アイテム数が表示される", () => {
    const onEdit = vi.fn();
    const onDelete = vi.fn();

    render(
      <ToastProvider>
        <MyListTable lists={mockLists} onEdit={onEdit} onDelete={onDelete} />
      </ToastProvider>
    );

    expect(screen.getByText("5件")).toBeInTheDocument();
    expect(screen.getByText("2件")).toBeInTheDocument();
  });

  it("編集ボタンクリックでコールバックが呼ばれる", async () => {
    const user = userEvent.setup();
    const onEdit = vi.fn();
    const onDelete = vi.fn();

    render(
      <ToastProvider>
        <MyListTable lists={mockLists} onEdit={onEdit} onDelete={onDelete} />
      </ToastProvider>
    );

    const editButtons = screen.getAllByText("編集");
    await user.click(editButtons[0]);

    expect(onEdit).toHaveBeenCalledWith(mockLists[0]);
  });

  it("削除ボタンクリックでコールバックが呼ばれる", async () => {
    const user = userEvent.setup();
    const onEdit = vi.fn();
    const onDelete = vi.fn();

    render(
      <ToastProvider>
        <MyListTable lists={mockLists} onEdit={onEdit} onDelete={onDelete} />
      </ToastProvider>
    );

    const deleteButtons = screen.getAllByText("削除");
    await user.click(deleteButtons[0]);

    expect(onDelete).toHaveBeenCalledWith(mockLists[0]);
  });

  it("公開URLコピー時に日本語slugがURLエンコードされる", async () => {
    const user = userEvent.setup();
    const onEdit = vi.fn();
    const onDelete = vi.fn();
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, "clipboard", {
      value: { writeText },
      configurable: true,
    });

    const listsWithJapaneseSlug: MyListShow[] = [
      { ...mockLists[0], slug: "日本語スラッグ" },
    ];

    render(
      <ToastProvider>
        <MyListTable
          lists={listsWithJapaneseSlug}
          onEdit={onEdit}
          onDelete={onDelete}
        />
      </ToastProvider>
    );

    await user.click(screen.getByText("URLコピー"));

    expect(writeText).toHaveBeenCalledWith(
      expect.stringContaining(encodeURIComponent("日本語スラッグ"))
    );
    expect(writeText).not.toHaveBeenCalledWith(
      expect.stringContaining("日本語スラッグ")
    );
  });

  it("空のリストでメッセージが表示される", () => {
    const onEdit = vi.fn();
    const onDelete = vi.fn();

    render(
      <ToastProvider>
        <MyListTable lists={[]} onEdit={onEdit} onDelete={onDelete} />
      </ToastProvider>
    );

    expect(
      screen.getByText("マイリストがありません。新しく作成してください。")
    ).toBeInTheDocument();
  });

  it("公開URLをコピーできなかったときは知らせる", async () => {
    const user = userEvent.setup();
    Object.defineProperty(navigator, "clipboard", {
      value: { writeText: vi.fn().mockRejectedValue(new Error()) },
      configurable: true,
    });
    render(
      <AppWrapper>
        <MyListTable lists={mockLists} onEdit={vi.fn()} onDelete={vi.fn()} />
      </AppWrapper>
    );

    await user.click(screen.getByText("URLコピー"));

    expect(
      await screen.findByText("公開URLをコピーできませんでした")
    ).toBeInTheDocument();
  });

  it("保存の成功は1回だけ知らせる", async () => {
    vi.mocked(axios).mockResolvedValueOnce({ data: {} });
    const user = userEvent.setup();
    render(
      <AppWrapper>
        <MyListEditModal
          list={mockLists[0]}
          onClose={vi.fn()}
          onSuccess={vi.fn()}
        />
      </AppWrapper>
    );

    await user.click(screen.getByRole("button", { name: "保存" }));

    expect(await screen.findAllByText("マイリストを更新しました")).toHaveLength(
      1
    );
  });

  it("入力内容の誤りを画面に出す", async () => {
    vi.mocked(axios).mockRejectedValueOnce({
      isAxiosError: true,
      response: {
        status: 422,
        data: { errors: { title: ["タイトルが長すぎます"] } },
      },
    });
    const user = userEvent.setup();
    render(
      <AppWrapper>
        <MyListEditModal list={null} onClose={vi.fn()} onSuccess={vi.fn()} />
      </AppWrapper>
    );

    await user.type(screen.getByRole("textbox", { name: /タイトル/ }), "a");
    await user.click(screen.getByRole("button", { name: "保存" }));

    expect(await screen.findByRole("alert")).toHaveTextContent(
      "タイトルが長すぎます"
    );
  });
});
