import { useState, useEffect, useCallback } from "react";
import {
  extractErrorMessage,
  isEmailUnverifiedError,
} from "@/lib/errorHandler";
import { fetchAllPages } from "@/lib/fetchAllPages";
import type { MyListShow } from "@/types/models";

/**
 * 自分のマイリスト一覧を取得・管理するフック。
 * AddToMyListModal と MyListIndexPage で共有される。
 */
export const useMyLists = () => {
  const [lists, setLists] = useState<MyListShow[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [isEmailUnverified, setIsEmailUnverified] = useState(false);

  const fetchLists = useCallback(async () => {
    try {
      setIsLoading(true);
      setError(null);
      setLists(
        await fetchAllPages<MyListShow>(
          "/api/v1/mylist",
          "リストの取得に失敗しました"
        )
      );
    } catch (err) {
      setError(extractErrorMessage(err));
      setIsEmailUnverified(isEmailUnverifiedError(err));
    } finally {
      setIsLoading(false);
    }
  }, []);

  useEffect(() => {
    fetchLists();
  }, [fetchLists]);

  return {
    lists,
    setLists,
    isLoading,
    error,
    setError,
    isEmailUnverified,
    refetch: fetchLists,
  };
};
