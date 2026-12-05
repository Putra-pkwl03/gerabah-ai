import { NextRequest, NextResponse } from "next/server";
import { backendApiUrl } from "@/lib/backend";

export async function POST(request: NextRequest) {
  const origin = request.headers.get("origin");
  if (origin && new URL(origin).host !== request.headers.get("host")) {
    return NextResponse.json({ message: "Permintaan tidak valid." }, { status: 403 });
  }

  try {
    const upstream = await fetch(`${backendApiUrl}/admin/login`, {
      method: "POST",
      headers: { Accept: "application/json", "Content-Type": "application/json" },
      body: await request.text(),
      cache: "no-store",
    });
    const result = await upstream.json();
    if (!upstream.ok) return NextResponse.json(result, { status: upstream.status });

    const response = NextResponse.json({ user: result.user });
    response.cookies.set("darno_admin_token", result.token, {
      httpOnly: true,
      secure: process.env.NODE_ENV === "production",
      sameSite: "lax",
      path: "/",
      maxAge: 60 * 60 * 12,
    });
    return response;
  } catch {
    return NextResponse.json({ message: "Backend belum tersedia." }, { status: 502 });
  }
}