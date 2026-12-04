/** Единый клиент PHP REST API: cookie-сессии, CSRF и понятные ошибки. */
const BASE = (
  import.meta.env["VITE_API_URL"] ||
  import.meta.env["VITE_API_BASE_URL"] ||
  "http://localhost/my-api/api-php/public"
).replace(/\/+$/, "");

let csrf: string | null = null;

export type ApiError = Error & {
  status?: number;
  fields?: Record<string, string>;
};

async function getCsrf(): Promise<string | null> {
  if (csrf) return csrf;
  const response = await fetch(`${BASE}/csrf`, {
    credentials: "include",
    headers: { Accept: "application/json" },
  });
  const data = (await response.json().catch(() => ({}))) as { csrfToken?: string; error?: string };
  if (!response.ok) throw new Error(data.error || "Не удалось получить CSRF-токен");
  csrf = data.csrfToken || null;
  return csrf;
}

export function resetCsrf(token: string | null = null) {
  csrf = token;
}

export async function api<T>(path: string, init: RequestInit = {}): Promise<T> {
  const method = (init.method || "GET").toUpperCase();
  const headers = new Headers(init.headers || {});
  headers.set("Accept", "application/json");
  if (init.body !== undefined && !(init.body instanceof FormData) && !headers.has("Content-Type")) {
    headers.set("Content-Type", "application/json");
  }
  if (["POST", "PUT", "PATCH", "DELETE"].includes(method)) {
    const token = await getCsrf();
    if (token) headers.set("X-CSRF-Token", token);
  }

  const response = await fetch(`${BASE}${path.startsWith("/") ? path : `/${path}`}`, {
    ...init,
    method,
    headers,
    credentials: "include",
  });
  const data = (await response.json().catch(() => ({}))) as {
    error?: string;
    fields?: Record<string, string>;
    csrfToken?: string;
  };
  if (!response.ok) {
    if (response.status === 403 && data.error === "CSRF invalid") csrf = null;
    throw Object.assign(new Error(data.error || `Ошибка запроса (${response.status})`), {
      status: response.status,
      fields: data.fields,
    }) as ApiError;
  }
  if (["/api/auth/login", "/api/auth/register"].includes(path)) csrf = null;
  if (path === "/api/auth/logout") csrf = data.csrfToken || null;
  return data as T;
}

export function apiUrl(path: string): string {
  return `${BASE}${path.startsWith("/") ? path : `/${path}`}`;
}

/** Файл из PHP (SQL-копия или CSV) с той же cookie-сессией. */
export async function apiFile(path: string): Promise<{ blob: Blob; filename: string }> {
  const response = await fetch(apiUrl(path), {
    credentials: "include",
    headers: { Accept: "application/sql, text/csv, application/json" },
  });
  if (!response.ok) {
    const data = (await response.json().catch(() => ({}))) as { error?: string };
    throw Object.assign(new Error(data.error || `Ошибка запроса (${response.status})`), {
      status: response.status,
    }) as ApiError;
  }
  const disposition = response.headers.get("Content-Disposition") || "";
  const match = disposition.match(/filename="?([^";]+)"?/i);
  return { blob: await response.blob(), filename: match?.[1] || "sbor-export.sql" };
}

export function saveFile(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = filename;
  link.click();
  window.setTimeout(() => URL.revokeObjectURL(url), 0);
}
