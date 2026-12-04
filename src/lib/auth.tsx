import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useCallback } from "react";
import { api } from "@/lib/apiClient";
import type { AppRole } from "@/lib/roles";

export type AppUser = {
  id: string;
  email: string;
  name: string;
  role: AppRole;
  roles: AppRole[];
};

export async function getCurrentUser(): Promise<AppUser | null> {
  const result = await api<{ user: AppUser | null }>("/api/auth/session");
  return result.user;
}

/** Общая React Query-сессия: после входа/выхода все меню обновляются сразу. */
export function useAuth() {
  const queryClient = useQueryClient();
  const query = useQuery({
    queryKey: ["php-auth"],
    queryFn: getCurrentUser,
    staleTime: 30_000,
    retry: false,
  });

  const setUser = useCallback(
    (user: AppUser | null) => {
      queryClient.setQueryData(["php-auth"], user);
      queryClient.invalidateQueries({ queryKey: ["my-role"] });
    },
    [queryClient],
  );

  return {
    user: query.data ?? null,
    loading: query.isLoading,
    error: query.error,
    setUser,
    refresh: query.refetch,
  };
}
