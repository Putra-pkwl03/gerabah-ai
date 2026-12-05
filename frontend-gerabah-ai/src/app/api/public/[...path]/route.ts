import { NextRequest, NextResponse } from "next/server";
import { backendApiUrl } from "@/lib/backend";

type RouteContext = { params: Promise<{ path: string[] }> };

async function forward(request: NextRequest, context: RouteContext) {
  const { path } = await context.params;
  const url = `${backendApiUrl}/public/${path.map(encodeURIComponent).join("/")}${request.nextUrl.search}`;

  try {
    const upstream = await fetch(url, {
      method: request.method,
      headers: { Accept: "application/json", "Content-Type": "application/json" },
      body: request.method === "GET" ? undefined : await request.text(),
      cache: "no-store",
    });
    return new NextResponse(await upstream.arrayBuffer(), {
      status: upstream.status,
      headers: { "Content-Type": upstream.headers.get("content-type") ?? "application/json" },
    });
  } catch {
    return NextResponse.json({ message: "Backend belum tersedia." }, { status: 502 });
  }
}

export const GET = forward;
export const POST = forward;