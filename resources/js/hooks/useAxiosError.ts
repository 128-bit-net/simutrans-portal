import { create } from "zustand";
import { isValidationError } from "@/lib/errorHandler";

type ValidationErrorState = {
  errors: Record<string, string[]>;
  message: string | null;
  setError: (data: {
    errors: Record<string, string[]>;
    message: string | null;
  }) => void;
  /**
   * バリデーションエラー（422）の場合にストアへセットし true を返す。
   * それ以外のエラーは無視して false を返す。
   * catch ブロックで isValidationError + setError を置き換えるために使う。
   */
  setValidationErrorFrom: (error: unknown) => boolean;
  clearError: () => void;
  hasError: (key: string) => boolean;
  getError: (key: string) => string | null;
  /** key そのものと、配下のキー（key.0 など）にエラーがあるか */
  hasErrorTree: (key: string) => boolean;
  /** key そのものと、配下のキー（key.0 など）のメッセージをまとめて返す */
  getErrorTree: (key: string) => string | null;
};

const isInTree = (errorKey: string, key: string) =>
  errorKey === key || errorKey.startsWith(key + ".");

type ErrorReaders = Pick<
  ValidationErrorState,
  "hasError" | "getError" | "hasErrorTree" | "getErrorTree"
>;

/**
 * エラーを読む関数を、エラーが変わるたびに作り直す。
 * React Compiler は関数の参照が同じなら前回の呼び出し結果を使い回すため、
 * 参照を固定したまま get() で読むと、エラーが変わっても表示に反映されない。
 */
const createReaders = (errors: Record<string, string[]>): ErrorReaders => ({
  hasError: (key) => key in errors,
  getError: (key) => errors[key]?.join("、") ?? null,
  hasErrorTree: (key) => Object.keys(errors).some((k) => isInTree(k, key)),
  getErrorTree: (key) => {
    const messages = Object.entries(errors)
      .filter(([k]) => isInTree(k, key))
      .flatMap(([, v]) => v);
    return messages.length ? [...new Set(messages)].join("、") : null;
  },
});

const createErrorState = (
  errors: Record<string, string[]>,
  message: string | null
) => ({ errors, message, ...createReaders(errors) });

export const useAxiosError = create<ValidationErrorState>((set) => ({
  ...createErrorState({}, null),
  setError: ({ errors, message }) => set(createErrorState(errors, message)),
  setValidationErrorFrom: (error: unknown): boolean => {
    if (isValidationError(error)) {
      set(
        createErrorState(
          error.response.data.errors,
          error.response.data.message
        )
      );
      return true;
    }
    return false;
  },
  clearError: () => set(createErrorState({}, null)),
}));
