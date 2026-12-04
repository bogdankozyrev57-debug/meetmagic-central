/** Роли приходят из PHP вместе с сессией; сервер повторно проверяет их в MySQL. */
import { useAuth } from "@/lib/auth";

export type AppRole = "admin" | "organizer" | "user";

export const ROLE_NAME: Record<AppRole, string> = {
  admin: "Администратор",
  organizer: "Организатор",
  user: "Пользователь",
};

const RANK: AppRole[] = ["admin", "organizer", "user"];

export function useRole() {
  const { user, loading } = useAuth();
  const owned = new Set<AppRole>(user?.roles ?? []);
  if (user && owned.size === 0) owned.add("user");
  const roles = RANK.filter((role) => owned.has(role));
  return {
    roles,
    role: roles[0] ?? "user",
    isAdmin: roles.includes("admin"),
    isOrganizer: roles.includes("organizer"),
    loading,
  };
}
