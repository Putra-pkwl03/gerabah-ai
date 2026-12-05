import { cookies } from "next/headers";
import { NextRequest, NextResponse } from "next/server";
import { backendApiUrl } from "@/lib/backend";

export async function POST(request: NextRequest) {
  const origin = request.headers.get("origin");
  if (origin && new URL(origin).host !== request.headers.get("host")) {
    return NextResponse.json({ message: "Permintaan tidak valid." }, { status: 403 });
  }

  const token = (await cookies()).get("darno_admin_token")?.value;
  if (token) {
    await fetch(`${backendApiUrl}/admin/logout`, {
      method: "POST",
      headers: { Accept: "application/json", Authorization: `Bearer ${token}` },
      cache: "no-store",
    }).catch(() => undefined);
  }

  const response = NextResponse.json({ message: "Sesi berakhir." });
  response.cookies.delete("darno_admin_token");
  return response;
}