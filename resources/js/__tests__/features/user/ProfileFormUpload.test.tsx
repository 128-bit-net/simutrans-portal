import { useState } from "react";
import { describe, expect, it, vi } from "vitest";
import { act, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import axios from "axios";
import { ProfileForm } from "@/features/user/ProfileForm";

vi.mock("axios", () => ({ default: { post: vi.fn() } }));

const initial = {
  id: 1,
  name: "前の名前",
  email: "user@example.com",
  nickname: null,
  profile: { id: 10, data: { avatar: null, description: "", website: [] } },
} as unknown as User.MypageEdit;

describe("ProfileForm のアップロード", () => {
  it("アップロードを待つ間の入力を、完了時に巻き戻さない", async () => {
    let finish: (value: unknown) => void = () => {};
    vi.mocked(axios.post).mockReturnValue(
      new Promise((resolve) => (finish = resolve))
    );
    let latest = initial;
    const Page = () => {
      const [user, setUser] = useState(initial);
      latest = user;
      return (
        <ProfileForm
          user={user}
          onChangeUser={setUser}
          attachments={[]}
          onChangeAttachments={() => {}}
        />
      );
    };
    const user = userEvent.setup();
    const { container } = render(<Page />);

    await user.upload(
      container.querySelector<HTMLInputElement>('input[type="file"]')!,
      new File(["x"], "a.png", { type: "image/png" })
    );
    const name = screen.getByRole("textbox", { name: "表示名" });
    await user.clear(name);
    await user.type(name, "新しい名前");
    await act(async () =>
      finish({ status: 201, data: { data: { id: 42, type: "image" } } })
    );

    expect(latest.name).toBe("新しい名前");
    expect(latest.profile.data.avatar).toBe(42);
  });

  it("保存中は、もう一度保存できない", async () => {
    vi.mocked(axios.post).mockReturnValue(new Promise(() => {}));
    const user = userEvent.setup();
    render(
      <ProfileForm
        user={initial}
        onChangeUser={() => {}}
        attachments={[]}
        onChangeAttachments={() => {}}
      />
    );

    await user.click(screen.getByRole("button", { name: "保存" }));

    expect(screen.getByRole("button", { name: "保存中..." })).toBeDisabled();
  });
});
