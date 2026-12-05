"use client";

import type { FormEvent } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { ArrowLeft, ArrowRight, KeyRound } from "lucide-react";

export default function LoginPage() {
  const router = useRouter();
  const [email, setEmail] = useState("pakdarno@gerabah.local");
  const [password, setPassword] = useState("");
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setLoading(true);
    setError("");
    try {
      const response = await fetch("/api/auth/login", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ email, password }),
      });
      const result = await response.json();
      if (!response.ok) throw new Error(result.message ?? "Tidak bisa masuk.");
      router.replace("/dashboard");
      router.refresh();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Tidak bisa masuk.");
    } finally {
      setLoading(false);
    }
  }

  return <main className="login-page">
    <Link className="login-back" href="/"><ArrowLeft size={14} /> Kembali ke beranda</Link>
    <section className="login-panel">
      <div className="login-mark">D</div>
      <p className="eyebrow">Ruang kerja bengkel</p>
      <h1>Selamat datang,<br /><em>Pak Darno.</em></h1>
      <p className="login-description">Masuk untuk mengelola desain, katalog, pesanan, dan kapasitas bengkel.</p>
      <form className="login-form" onSubmit={submit}>
        <label htmlFor="admin-email">Email</label>
        <input id="admin-email" type="email" autoComplete="username" required value={email} onChange={(event) => setEmail(event.target.value)} />
        <label htmlFor="admin-password">Password</label>
        <input id="admin-password" type="password" autoComplete="current-password" required value={password} onChange={(event) => setPassword(event.target.value)} />
        {error && <p className="login-error" role="alert">{error}</p>}
        <button className="button button-dark" type="submit" disabled={loading}>{loading ? "Memeriksa akses..." : "Masuk ke dashboard"} {loading ? <KeyRound size={15} /> : <ArrowRight size={15} />}</button>
      </form>
      <p className="login-footnote">Akses khusus pemilik bengkel</p>
    </section>
  </main>;
}