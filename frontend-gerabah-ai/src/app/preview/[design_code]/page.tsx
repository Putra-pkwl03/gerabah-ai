"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { Suspense } from "react";
import { useEffect, useState } from "react";
import { ArrowLeft, ArrowUpRight, Check, Copy, LoaderCircle } from "lucide-react";
import PotteryViewer from "@/components/pottery-viewer";

type Design = {
  design_code: string;
  title: string;
  prompt_text: string;
  ai_provider?: string | null;
  ai_model?: string | null;
  params_json: { shape_type?: string; height_cm?: number; diameter_cm?: number; color_hex?: string; estimated_price_idr?: number; estimated_minutes_per_unit?: number; craft_notes?: string; finish?: string; motif?: string; surface_texture?: string; rim_style?: string; foot_style?: string; handle_count?: number; detail_level?: number; profile_points?: { height_ratio: number; radius_ratio: number }[]; [key: string]: unknown };
  estimated_price: number;
  est_minutes_per_unit: number;
};

function PreviewContent() {
  const { design_code } = useParams<{ design_code: string }>();
  const [design, setDesign] = useState<Design | null>(null);
  const [error, setError] = useState("");
  const [copied, setCopied] = useState(false);

  useEffect(() => {
    fetch(`/api/public/designs/${encodeURIComponent(design_code)}`, { cache: "no-store" })
      .then(async (response) => {
        const result = await response.json();
        if (!response.ok) throw new Error(result.message ?? "Desain tidak ditemukan.");
        setDesign(result.data);
      })
      .catch((reason: unknown) => setError(reason instanceof Error ? reason.message : "Desain tidak ditemukan."));
  }, [design_code]);

  async function copyLink() {
    await navigator.clipboard.writeText(window.location.href);
    setCopied(true);
    window.setTimeout(() => setCopied(false), 1800);
  }

  if (error) return <main className="preview-state"><p className="eyebrow">Tautan desain</p><h1>Desain belum ditemukan.</h1><Link className="button button-dark" href="/custom">Buat desain baru</Link></main>;
  if (!design) return <main className="preview-state"><LoaderCircle className="spin" size={24} /><p>Memuat desain...</p></main>;

  const params = design.params_json;
  const whatsappNumber = process.env.NEXT_PUBLIC_WHATSAPP_NUMBER ?? "";
  const message = `Halo Pak Darno, saya ingin bertanya tentang desain ${design.title} (${design.design_code}): ${window.location.origin}/preview/${design.design_code}`;
  const whatsappUrl = `https://wa.me/${whatsappNumber}?text=${encodeURIComponent(message)}`;

  return <main className="preview-page">
    <header className="custom-page-header"><Link className="wordmark" href="/"><span className="wordmark-mark">D</span><span className="wordmark-name">DARNO<span>GERABAH KASONGAN</span></span></Link><Link className="text-link" href="/"><ArrowLeft size={14} /> Kembali ke katalog</Link></header>
    <section className="preview-layout">
      <div className="preview-model"><div className="custom-preview-head"><span>DESAIN {design.design_code}</span><span>PUTAR UNTUK MELIHAT</span></div><PotteryViewer className="preview-canvas" parameters={params} /><div className="custom-preview-foot"><span>Pratinjau 3D interaktif</span><span>GERABAH DARNO</span></div></div>
      <article className="preview-details"><p className="eyebrow">Rancangan gerabah · {design.ai_provider === "groq" ? "Groq Qwen 3.8" : design.ai_provider === "gemini" ? "Gemini Flash Lite" : "Studio"}</p><h1>{design.title}</h1><p className="preview-prompt">{design.prompt_text}</p><dl className="preview-specs"><div><dt>Tinggi</dt><dd>{params.height_cm ?? "—"} cm</dd></div><div><dt>Diameter</dt><dd>{params.diameter_cm ?? "—"} cm</dd></div><div><dt>Estimasi waktu</dt><dd>{design.est_minutes_per_unit} menit</dd></div><div><dt>Estimasi harga</dt><dd>Rp {Number(design.estimated_price).toLocaleString("id-ID")}</dd></div></dl><div className="preview-parameter-list">{[["Finishing", params.finish], ["Motif", params.motif], ["Tekstur", params.surface_texture], ["Bibir", params.rim_style], ["Kaki", params.foot_style], ["Detail", params.detail_level ? `${params.detail_level}/5` : null], ["Pegangan", params.handle_count ? `${params.handle_count} buah` : "Tanpa pegangan"], ["Profil", params.profile_points?.length ? `${params.profile_points.length} titik geometri` : null]].filter((entry) => entry[1]).map(([label, value]) => <span className="parameter-chip" key={label}><small>{label}</small>{value}</span>)}</div><p className="preview-craft-note">{params.craft_notes}</p><div className="preview-actions"><a className="button button-dark" href={whatsappUrl} target="_blank" rel="noreferrer">Pesan via WhatsApp <ArrowUpRight size={15} /></a><button className="button button-outline" type="button" onClick={copyLink}>{copied ? <Check size={15} /> : <Copy size={15} />} {copied ? "Tautan tersalin" : "Salin tautan"}</button></div><p className="preview-code">Kode desain · {design.design_code} · {design.ai_model ?? ""}</p></article>
    </section>
  </main>;
}

export default function DesignPreviewPage() {
  return <Suspense fallback={<main className="preview-state"><LoaderCircle className="spin" size={24} /><p>Memuat desain...</p></main>}><PreviewContent /></Suspense>;
}