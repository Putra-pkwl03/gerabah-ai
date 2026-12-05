import { NextRequest, NextResponse } from "next/server";
import { backendApiUrl } from "@/lib/backend";

type RouteContext = { params: Promise<{ path: string[] }> };

async function forward(request: NextRequest, context: RouteContext) {
  const { path } = await context.params;
  const url = `${backendApiUrl}/public/${path.map(encodeURIComponent).join("/")}${request.nextUrl.search}`;

  try {
    const isMultipart = request.headers.get("content-type")?.includes("multipart/form-data") ?? false;
    const body = request.method === "GET"
      ? undefined
      : isMultipart
        ? await request.formData()
        : await request.text();
    const upstream = await fetch(url, {
      method: request.method,
      headers: {
        Accept: "application/json",
        ...(isMultipart ? {} : { "Content-Type": "application/json" }),
      },
      body,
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