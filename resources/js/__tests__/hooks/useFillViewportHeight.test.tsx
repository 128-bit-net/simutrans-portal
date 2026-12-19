import { act, render } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { useFillViewportHeight } from "@/hooks/useFillViewportHeight";

type Props = Parameters<typeof useFillViewportHeight>[0] & { show?: boolean };

const Target = ({ show = true, ...options }: Props) => {
  const [ref, height] = useFillViewportHeight<HTMLDivElement>(options);
  return show ? (
    <div ref={ref} data-testid="target" style={{ height }} />
  ) : null;
};

let top = 0;
const originalInnerHeight = window.innerHeight;

describe("useFillViewportHeight", () => {
  beforeEach(() => {
    top = 100;
    vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(
      () => ({ top }) as DOMRect
    );
    window.innerHeight = 800;
  });

  afterEach(() => {
    vi.restoreAllMocks();
    window.innerHeight = originalInnerHeight;
  });

  it("要素の位置から画面の下端までの高さにし、ページの下余白を残す", () => {
    const { getByTestId } = render(<Target />);

    expect(getByTestId("target").style.height).toBe("676px");
  });

  it("画面が低くても最小の高さより縮めない", () => {
    window.innerHeight = 300;
    const { getByTestId } = render(<Target minHeight={240} />);

    expect(getByTestId("target").style.height).toBe("240px");
  });

  it("画面の大きさが変わったら測り直す", () => {
    const { getByTestId } = render(<Target />);

    act(() => {
      window.innerHeight = 600;
      top = 150;
      window.dispatchEvent(new Event("resize"));
    });

    expect(getByTestId("target").style.height).toBe("426px");
  });

  it("要素が後から描画されても高さを合わせる", () => {
    const { getByTestId, rerender } = render(<Target show={false} />);
    rerender(<Target show />);

    expect(getByTestId("target").style.height).toBe("676px");
  });
});
