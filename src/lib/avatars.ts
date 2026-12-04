import { api, apiUrl } from "@/lib/apiClient";

export const MAX_AVATAR_BYTES = 2 * 1024 * 1024;

/** Cookie-сессия отправляется браузером при загрузке изображения. */
export function getAvatarUrl(version: string | null): string | null {
  return version ? apiUrl(`/api/me/avatar?v=${encodeURIComponent(version)}`) : null;
}

export async function uploadAvatar(_userId: string, file: File): Promise<string> {
  if (!file.type.startsWith("image/")) throw new Error("Нужен файл изображения");
  if (file.size > MAX_AVATAR_BYTES) throw new Error("Файл больше 2 МБ");
  const body = new FormData();
  body.append("file", file);
  await api<{ ok: boolean }>("/api/me/avatar", { method: "POST", body });
  return String(Date.now());
}

export async function deleteAvatar(_stored: string | null): Promise<void> {
  await api<{ ok: boolean }>("/api/me/avatar", { method: "DELETE" });
}
