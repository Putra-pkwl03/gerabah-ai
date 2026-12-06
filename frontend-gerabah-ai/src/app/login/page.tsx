"use client";

import type { FormEvent } from "react";
import Link from "next/link";
import Image from "next/image";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { ArrowLeft, ArrowRight, KeyRound } from "lucide-react";
import { showError, showSuccess } from "@/lib/alerts";

export default function LoginPage() {
  const router = useRouter();
  const [email, setEmail] = useState("pakdarno@gerabah.local");
  const [password, setPassword] = useState("");
  const [loading, setLoading] = useState(false);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setLoading(true);
    try {
      const response = await fetch("/api/auth/login", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ email, password }),
      });
      const result = await response.json();
      if (!response.ok) throw new Error(result.message ?? "Tidak bisa masuk.");
      void showSuccess("Berhasil masuk", "Selamat datang di ruang kerja bengkel.");
      router.replace("/dashboard");
      router.refresh();
    } catch (reason) {
      void showError(reason, "Tidak bisa masuk. Periksa kembali email dan kata sandi.");
    } finally {
      setLoading(false);
    }
  }

  return <main className="login-page">
    <div className="login-shell">
      <aside className="login-aside" aria-label="Tentang Gerabah Darno">
        <Image className="login-aside-photo" src="/hero/bengkel-karya.png" alt="" aria-hidden="true" fill priority sizes="(max-width: 760px) 100vw, 54vw" />
        <Link className="login-brand" href="/" aria-label="Gerabah Darno, kembali ke beranda">
          <Image className="login-brand-logo" src="/logo-putih.png" alt="" aria-hidden="true" width={52} height={52} />
          <span className="login-brand-name">GERABAH DARNO<small>KASONGAN, BANTUL</small></span>
        </Link>
        <div className="login-aside-copy">
          <span className="login-aside-kicker"><span /> RUANG KERJA PERAJIN</span>
          <h2>Tradisi yang terus <em>bertumbuh.</em></h2>
          <p>Ruang untuk merawat desain, pesanan, dan cerita di balik setiap karya gerabah.</p>
        </div>
        <div className="login-aside-footer"><span>DIBUAT DENGAN KETELATENAN</span><span>01 — 03</span></div>
      </aside>
      <section className="login-panel">
        <Link className="login-back" href="/"><ArrowLeft size={14} /> Kembali ke beranda</Link>
        <div className="login-content">
          <p className="eyebrow">Ruang kerja bengkel</p>
          <h1>Selamat datang,<br /><em>Pak Darno.</em></h1>
          <p className="login-description">Masuk untuk mengelola desain, katalog, pesanan, dan kapasitas bengkel.</p>
          <form className="login-form" onSubmit={submit}>
            <label htmlFor="admin-email">Email</label>
            <input id="admin-email" type="email" autoComplete="username" required value={email} onChange={(event) => setEmail(event.target.value)} />
            <label htmlFor="admin-password">Password</label>
            <input id="admin-password" type="password" autoComplete="current-password" required value={password} onChange={(event) => setPassword(event.target.value)} />
            <button className="button button-dark" type="submit" disabled={loading}>{loading ? "Memeriksa akses..." : "Masuk ke dashboard"} {loading ? <KeyRound size={15} /> : <ArrowRight size={15} />}</button>
          </form>
          <p className="login-footnote">Akses khusus pemilik bengkel</p>
        </div>
      </section>
    </div>
  </main>;
}