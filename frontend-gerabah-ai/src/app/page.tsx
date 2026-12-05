"use client";

import { useEffect, useState } from "react";

import { api, type HealthResponse } from "@/lib/api";

export default function Home() {
  const [health, setHealth] = useState<HealthResponse | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    let cancelled = false;

    api
      .health()
      .then((data) => {
        if (!cancelled) setHealth(data);
      })
      .catch((e: unknown) => {
        if (!cancelled)
          setError(e instanceof Error ? e.message : "Unknown error");
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });

    return () => {
      cancelled = true;
    };
  }, []);

  return (
    <main className="flex flex-1 flex-col items-center justify-center gap-6 p-8 font-sans">
      <h1 className="text-3xl font-semibold tracking-tight">Gerabah AI</h1>

      <div className="w-full max-w-md rounded-lg border border-zinc-200 p-4 text-sm dark:border-zinc-800">
        <p className="mb-2 font-medium">Backend status</p>
        {loading ? (
          <p className="text-zinc-500">Checking…</p>
        ) : health ? (
          <ul className="space-y-1 text-zinc-600 dark:text-zinc-400">
            <li>status: {health.status}</li>
            <li>app: {health.app}</li>
            <li>environment: {health.environment}</li>
            <li>time: {health.time}</li>
          </ul>
        ) : (
          <p className="text-red-600 dark:text-red-400">
            Backend unreachable — {error}
          </p>
        )}
      </div>
    </main>
  );
}

