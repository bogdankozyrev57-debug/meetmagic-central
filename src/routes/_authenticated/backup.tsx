/**
 * Резервные копии MySQL (/backup).
 * PHP создаёт SQL-файлы в закрытой серверной папке api-php/storage/backups.
 * Список, просмотр, скачивание, создание и удаление доступны только admin.
 */
import { createFileRoute, Link, redirect } from "@tanstack/react-router";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { DatabaseBackup, Download, Eye, RefreshCw, Trash2 } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";

import { PageShell } from "@/components/PageShell";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { api, apiFile, saveFile } from "@/lib/apiClient";
import { getCurrentUser } from "@/lib/auth";
import { formatDateTime } from "@/lib/format";

export const Route = createFileRoute("/_authenticated/backup")({
  head: () => ({
    meta: [
      { title: "Резервные копии базы — Сбор" },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
      {
        name: "description",
        content: "Хранение и открытие резервных копий базы данных прямо в аккаунте проекта.",
      },
      { property: "og:title", content: "Резервные копии базы — Сбор" },
      {
        property: "og:description",
        content: "Хранение и открытие резервных копий базы данных прямо в аккаунте проекта.",
      },
      { name: "robots", content: "noindex" },
    ],
  }),
  loader: async () => {
    const user = await getCurrentUser();
    if (!user?.roles.includes("admin")) throw redirect({ to: "/access" });
    return { user };
  },
  component: BackupPage,
});

type BackupFile = {
  name: string;
  created_at: string;
  size: number;
};

function formatSize(bytes: number) {
  if (bytes < 1024) return `${bytes} Б`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} КБ`;
  return `${(bytes / 1024 / 1024).toFixed(2)} МБ`;
}

function backupPath(name: string) {
  return `/api/admin/backups/${encodeURIComponent(name)}`;
}

function BackupPage() {
  const queryClient = useQueryClient();
  const [busy, setBusy] = useState(false);
  const [preview, setPreview] = useState<{ name: string; text: string } | null>(null);

  const files = useQuery({
    queryKey: ["backups"],
    queryFn: async () => {
      const result = await api<{ items: BackupFile[] }>("/api/admin/backups");
      return result.items;
    },
  });

  async function handleCreate() {
    setBusy(true);
    try {
      const result = await api<{ item: BackupFile }>("/api/admin/backups", { method: "POST" });
      toast.success(`Копия ${result.item.name} сохранена (${formatSize(result.item.size)})`);
      await queryClient.invalidateQueries({ queryKey: ["backups"] });
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "Не удалось создать копию");
    } finally {
      setBusy(false);
    }
  }

  async function handleDownload(name: string) {
    setBusy(true);
    try {
      const file = await apiFile(backupPath(name));
      saveFile(file.blob, file.filename);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "Не удалось скачать копию");
    } finally {
      setBusy(false);
    }
  }

  async function handlePreview(name: string) {
    setBusy(true);
    try {
      const file = await apiFile(backupPath(name));
      setPreview({ name, text: (await file.blob.text()).slice(0, 6000) });
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "Не удалось открыть копию");
    } finally {
      setBusy(false);
    }
  }

  async function handleDelete(name: string) {
    if (!window.confirm(`Удалить резервную копию ${name}?`)) return;
    setBusy(true);
    try {
      await api(backupPath(name), { method: "DELETE" });
      toast.success("Копия удалена");
      if (preview?.name === name) setPreview(null);
      await queryClient.invalidateQueries({ queryKey: ["backups"] });
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "Не удалось удалить копию");
    } finally {
      setBusy(false);
    }
  }

  return (
    <PageShell>
      <div className="mx-auto w-full max-w-4xl px-4 py-12">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h1 className="font-display text-3xl font-bold">Резервные копии базы</h1>
            <p className="mt-2 max-w-xl text-sm text-muted-foreground">
              PHP сохраняет файлы в закрытой серверной папке. Каждый файл можно скачать и
              импортировать в phpMyAdmin без правок.
            </p>
          </div>
          <Button onClick={handleCreate} disabled={busy}>
            <DatabaseBackup className="size-4" />
            {busy ? "Подождите…" : "Создать копию"}
          </Button>
        </div>

        <div className="mt-8 card-surface space-y-2 p-5 text-sm">
          <h2 className="font-display text-lg font-semibold">Связь с phpMyAdmin</h2>
          <p className="text-muted-foreground">
            Сайт и PHP API используют одну базу «sbor» в MySQL. Новые пользователи, события,
            билеты и отзывы сразу видны в phpMyAdmin — отдельная синхронизация не нужна.
          </p>
        </div>

        <div className="mt-8 card-surface px-4 py-2">
          {files.isLoading ? (
            <p className="px-2 py-4 text-sm text-muted-foreground">Загружаем список файлов…</p>
          ) : files.isError ? (
            <p className="px-2 py-4 text-sm text-destructive">
              {files.error instanceof Error ? files.error.message : "Не удалось получить список файлов."}
            </p>
          ) : !files.data?.length ? (
            <p className="px-2 py-4 text-sm text-muted-foreground">
              Копий пока нет. Нажмите «Создать копию» — файл появится здесь.
            </p>
          ) : (
            <ul>
              {files.data.map((file) => (
                <li
                  key={file.name}
                  className="flex flex-wrap items-center gap-3 border-b border-border/60 py-3 last:border-0"
                >
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-medium">{file.name}</p>
                    <p className="mt-1 text-xs text-muted-foreground">
                      {formatDateTime(file.created_at)} · {formatSize(file.size)}
                    </p>
                  </div>
                  <Badge variant="outline">MySQL</Badge>
                  <div className="flex gap-1">
                    <Button
                      variant="ghost"
                      size="icon"
                      aria-label={`Открыть ${file.name}`}
                      onClick={() => handlePreview(file.name)}
                      disabled={busy}
                    >
                      <Eye className="size-4" />
                    </Button>
                    <Button
                      variant="ghost"
                      size="icon"
                      aria-label={`Скачать ${file.name}`}
                      onClick={() => handleDownload(file.name)}
                      disabled={busy}
                    >
                      <Download className="size-4" />
                    </Button>
                    <Button
                      variant="ghost"
                      size="icon"
                      aria-label={`Удалить ${file.name}`}
                      onClick={() => handleDelete(file.name)}
                      disabled={busy}
                    >
                      <Trash2 className="size-4" />
                    </Button>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </div>

        {preview && (
          <div className="mt-6 card-surface px-4 py-4">
            <div className="flex items-center justify-between gap-3">
              <p className="truncate text-sm font-medium">{preview.name}</p>
              <Button variant="ghost" size="sm" onClick={() => setPreview(null)}>
                <RefreshCw className="size-4" />
                Закрыть
              </Button>
            </div>
            <pre className="mt-3 max-h-96 overflow-auto rounded-lg bg-secondary/60 p-3 text-xs leading-relaxed">
              {preview.text}
            </pre>
            <p className="mt-2 text-xs text-muted-foreground">
              Показаны первые 6000 символов. Полный файл — кнопка скачивания.
            </p>
          </div>
        )}

        <p className="mt-6 text-sm text-muted-foreground">
          <Link to="/access" className="hover:underline">
            Как устроены права доступа к разделу
          </Link>
        </p>
      </div>
    </PageShell>
  );
}
