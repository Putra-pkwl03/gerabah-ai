import type { ReactNode } from "react";
import { Suspense } from "react";
import { cookies } from "next/headers";
import { redirect } from "next/navigation";

async function AdminOnly({ children }: { children: ReactNode }) {
  const token = (await cookies()).get("darno_admin_token")?.value;
  if (!token) redirect("/login");

  return children;
}

export default function DashboardLayout({ children }: { children: ReactNode }) {
  return <Suspense fallback={<main className="dash-loading">Memeriksa akses admin...</main>}><AdminOnly>{children}</AdminOnly></Suspense>;
}