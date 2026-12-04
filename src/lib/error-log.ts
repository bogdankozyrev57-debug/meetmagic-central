/** Ошибки браузера записываются в MySQL через PHP; сбой журнала не ломает сайт. */
import { api } from "@/lib/apiClient";

export function reportAppError(error: unknown, source: string) {
  try {
    const err = error instanceof Error
      ? error
      : new Error(typeof error === "string" ? error : JSON.stringify(error));
    void api("/api/logs", {
      method: "POST",
      body: JSON.stringify({
        source: source.slice(0, 64),
        message: err.message.slice(0, 1000),
        stack: err.stack ? err.stack.slice(0, 4000) : null,
        url: window.location.href.slice(0, 500),
        user_agent: navigator.userAgent.slice(0, 300),
      }),
    }).catch(() => undefined);
  } catch {
    // Журнал не должен создавать новую ошибку.
  }
}
