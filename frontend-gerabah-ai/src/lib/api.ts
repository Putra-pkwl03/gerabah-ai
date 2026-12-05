/**
 * Thin fetch wrapper around the Laravel backend API.
 *
 * Set NEXT_PUBLIC_API_URL in .env.local (e.g. http://localhost:8000/api).
 */

export const API_URL =
  process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000/api";

export class ApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly body?: unknown,
  ) {
    super(message);
    this.name = "ApiError";
  }
}

type ApiFetchOptions = RequestInit & {
  /** Query string params appended to the URL. */
  query?: Record<string, string | number | boolean | undefined | null>;
};

export async function apiFetch<T>(
  path: string,
  { query, headers, ...init }: ApiFetchOptions = {},
): Promise<T> {
  const url = new URL(
    `${API_URL.replace(/\/$/, "")}/${path.replace(/^\//, "")}`,
  );

  if (query) {
    for (const [key, value] of Object.entries(query)) {
      if (value !== undefined && value !== null) {
        url.searchParams.set(key, String(value));
      }
    }
  }

  const response = await fetch(url, {
    ...init,
    headers: {
      Accept: "application/json",
      ...(init.body ? { "Content-Type": "application/json" } : {}),
      ...headers,
    },
  });

  const isJson = response.headers
    .get("content-type")
    ?.includes("application/json");

  const payload = isJson ? await response.json() : await response.text();

  if (!response.ok) {
    throw new ApiError(
      `Request to ${url.pathname} failed with ${response.status}`,
      response.status,
      payload,
    );
  }

  return payload as T;
}

/** Typed helpers for the endpoints exposed by the backend. */
export type HealthResponse = {
  status: string;
  service: string;
  app: string;
  environment: string;
  time: string;
};

export type VersionResponse = {
  name: string;
  laravel: string;
  php: string;
};

export const api = {
  health: () => apiFetch<HealthResponse>("health"),
  version: () => apiFetch<VersionResponse>("version"),
};
