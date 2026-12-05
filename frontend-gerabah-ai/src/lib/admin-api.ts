export async function adminApi<T = unknown>(path: string, init: RequestInit = {}): Promise<T> {
  const response = await fetch(`/api/admin/${path}`, {
    ...init,
    cache: "no-store",
    credentials: "same-origin",
    headers: {
      Accept: "application/json",
      ...(init.body ? { "Content-Type": "application/json" } : {}),
      ...init.headers,
    },
  });

  const result = response.status === 204 ? null : await response.json().catch(() => null);
  if (response.status === 401) {
    window.dispatchEvent(new Event("darno:session-expired"));
    throw new Error("Sesi admin berakhir.");
  }
  if (!response.ok) {
    throw new Error(result?.message ?? "Permintaan tidak berhasil.");
  }

  return result as T;
}