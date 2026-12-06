"use client";

import Link from "next/link";
import Image from "next/image";
import { useParams } from "next/navigation";
import { Suspense } from "react";
import { useEffect, useState } from "react";
import { ArrowLeft, ArrowUpRight, Banknote, Check, Clock3, Copy, LoaderCircle, MessageCircle, Minus, MoveHorizontal, Package, Plus, RotateCw, Ruler, Shapes, Sparkles, Tag } from "lucide-react";
import PotteryViewer from "@/components/pottery-viewer";
import { showError, showSuccess } from "@/lib/alerts";

type Design = {
  design_code: string;
  title: string;
  prompt_text: string;
  ai_provider?: string | null;
  ai_model?: string | null;
  params_json: { shape_type?: string; height_cm?: number; diameter_cm?: number; color_hex?: string; estimated_price_idr?: number; estimated_minutes_per_unit?: number; craft_notes?: string; finish?: string; motif?: string; motif_density?: number; motif_placement?: "full" | "upper"; surface_texture?: string; rim_style?: string; foot_style?: string; handle_count?: number; handle_protrusion_ratio?: number; handle_thickness_ratio?: number; has_lid?: boolean; lid_style?: string; detail_level?: number; profile_points?: { height_ratio: number; radius_ratio: number }[]; [key: string]: unknown };
  estimated_price: number;
  est_minutes_per_unit: number;
};

const LABELS: Record<string, Record<string, string>> = {
  finish: { matte: "Matte / doff", satin: "Satin", gloss: "Mengkilap", speckled: "Bintik alami" },
  motif: {
    none: "Polos tanpa motif",
    vertical_ribs: "Rusuk vertikal",
    horizontal_grooves: "Garis melingkar",
    spiral_groove: "Alur spiral",
    carved_waves: "Ukiran gelombang",
    floral_carving: "Ukiran bunga",
    leaf_carving: "Ukiran daun",
    batik_kawung: "Batik kawung",
    batik_parang: "Batik parang",
    batik_megamendung: "Batik mega mendung",
  },
  surface_texture: { smooth: "Halus", ribbed: "Berusuk", hammered: "Tempaan", speckled: "Berbintik" },
  rim_style: { plain: "Bibir polos", flared: "Bibir melebar", rolled: "Bibir tebal melingkar", sharp: "Bibir tipis" },
  foot_style: { flat: "Dasar rata", ring: "Dasar bercincin", pedestal: "Dasar bertumpu" },
  shape_type: { vas: "Vas", kendi: "Kendi", mangkuk: "Mangkuk", pot: "Pot", piring: "Piring" },
  lid_style: { flat: "Datar", dome: "Kubah", stepped: "Bertingkat" },
};

function label(kind: string, value?: unknown): string | null {
  if (typeof value !== "string" || value === "") return null;
  return LABELS[kind]?.[value] ?? value;
}
function PreviewContent() {
  const { design_code } = useParams<{ design_code: string }>();
  const [design, setDesign] = useState<Design | null>(null);
  const [error, setError] = useState("");
  const [copied, setCopied] = useState("");
  const [quantity, setQuantity] = useState(1);

  useEffect(() => {
    fetch(`/api/public/designs/${encodeURIComponent(design_code)}`, { cache: "no-store" })
      .then(async (response) => {
        const result = await response.json();
        if (!response.ok) throw new Error(result.message ?? "Desain tidak ditemukan.");
        setDesign(result.data);
      })
      .catch((reason: unknown) => setError(reason instanceof Error ? reason.message : "Desain tidak ditemukan."));
  }, [design_code]);

  async function copyText(text: string, key: string) {
    try {
      await navigator.clipboard.writeText(text);
      setCopied(key);
      window.setTimeout(() => setCopied(""), 1800);
      void showSuccess(key === "link" ? "Tautan berhasil disalin" : "Contoh pesan berhasil disalin.");
    } catch (reason) {
      void showError(reason, "Clipboard tidak dapat diakses di browser ini.");
    }
  }

  if (error) return <main className="preview-state"><p className="eyebrow">Tautan desain</p><h1>Desain belum ditemukan.</h1><Link className="button button-dark" href="/custom">Buat desain baru</Link></main>;
  if (!design) return <main className="preview-state"><LoaderCircle className="spin" size={24} /><p>Memuat desain...</p></main>;

  const params = design.params_json;
  const whatsappNumber = process.env.NEXT_PUBLIC_WHATSAPP_NUMBER ?? "";
  const previewUrl = `${window.location.origin}/preview/${design.design_code}`;
  const quantityLine = quantity > 1 ? `\nJumlah: ${quantity}` : "";
  const orderMessage = `Halo Pak Darno, saya ingin memesan desain ${design.title} (${design.design_code}).${quantityLine}\nTautan desain: ${previewUrl}`;
  const askMessage = `Halo Pak Darno, saya ingin bertanya tentang desain ${design.title} (${design.design_code}): ${previewUrl}`;
  const orderUrl = `https://wa.me/${whatsappNumber}?text=${encodeURIComponent(orderMessage)}`;
  const askUrl = `https://wa.me/${whatsappNumber}?text=${encodeURIComponent(askMessage)}`;
  const providerName = design.ai_provider === "groq" ? "Groq Qwen 3.8" : design.ai_provider === "gemini" ? "Gemini Flash Lite" : "Studio";

  return <main className="preview-page">
    <header className="custom-page-header"><Link className="wordmark" href="/"><Image className="wordmark-logo" src="/logo.png" alt="" aria-hidden="true" width={42} height={42} /><span className="wordmark-name">DARNO<span>GERABAH KASONGAN</span></span></Link><Link className="text-link" href="/"><ArrowLeft size={14} /> Kembali ke katalog</Link></header>
    <section className="preview-layout">
      <div className="preview-model">
        <div className="custom-preview-head">
          <span><Tag size={13} aria-hidden="true" /> DESAIN {design.design_code}</span>
          <span><RotateCw size={13} aria-hidden="true" /> PUTAR UNTUK MELIHAT</span>
        </div>
        <PotteryViewer className="preview-canvas" parameters={params} />
        <div className="custom-preview-foot"><span>Pratinjau 3D interaktif</span><span>GERABAH DARNO</span></div>
      </div>
      <article className="preview-details">
        <p className="eyebrow"><Sparkles size={14} aria-hidden="true" /> Rancangan gerabah · {providerName}</p>
        <h1>{design.title}</h1>
        <p className="preview-prompt">{design.prompt_text}</p>
        <dl className="preview-specs">
          <div><dt><Shapes size={15} aria-hidden="true" /> Bentuk</dt><dd>{label("shape_type", params.shape_type) ?? "—"}</dd></div>
          <div><dt><Ruler size={15} aria-hidden="true" /> Tinggi</dt><dd>{params.height_cm ?? "—"} cm</dd></div>
          <div><dt><MoveHorizontal size={15} aria-hidden="true" /> Diameter</dt><dd>{params.diameter_cm ?? "—"} cm</dd></div>
          <div><dt><Clock3 size={15} aria-hidden="true" /> Estimasi waktu</dt><dd>{design.est_minutes_per_unit} menit</dd></div>
          <div><dt><Banknote size={15} aria-hidden="true" /> Estimasi harga</dt><dd>Rp {Number(design.estimated_price).toLocaleString("id-ID")}</dd></div>
        </dl>
        <div className="preview-parameter-list">{[["Motif", label("motif", params.motif)], ["Kerapatan motif", params.motif_density ? `${params.motif_density}/5` : null], ["Sebaran motif", params.motif ? params.motif_placement === "upper" ? "Bagian atas saja" : "Seluruh badan" : null], ["Finishing", label("finish", params.finish)], ["Tekstur", label("surface_texture", params.surface_texture)], ["Bibir", label("rim_style", params.rim_style)], ["Kaki", label("foot_style", params.foot_style)], ["Tutup", params.has_lid ? label("lid_style", params.lid_style) ?? "Dengan tutup" : null], ["Detail", params.detail_level ? `${params.detail_level}/5` : null], ["Pegangan", params.handle_count ? `${params.handle_count} buah · ukuran ${Math.round((params.handle_protrusion_ratio ?? 0.18) * 100)}%` : "Tanpa pegangan"], ["Profil", params.profile_points?.length ? `${params.profile_points.length} titik geometri` : null]].filter((entry) => entry[1]).map(([label, value]) => <span className="parameter-chip" key={String(label)}><small>{label}</small>{value}</span>)}</div>
        <p className="preview-craft-note">{params.craft_notes}</p>
        <div className="preview-quantity">
          <span><Package size={15} aria-hidden="true" /> Jumlah unit</span>
          <div className="quantity-control">
            <button type="button" onClick={() => setQuantity((value) => Math.max(1, value - 1))} disabled={quantity <= 1} aria-label="Kurangi jumlah unit"><Minus size={13} /></button>
            <strong aria-live="polite">{quantity}</strong>
            <button type="button" onClick={() => setQuantity((value) => Math.min(200, value + 1))} aria-label="Tambah jumlah unit"><Plus size={13} /></button>
          </div>
          <small>{quantity > 1 ? `Total estimasi Rp ${(Number(design.estimated_price) * quantity).toLocaleString("id-ID")} · bot membagi jadwal tim inti dan perajin tetangga` : `Estimasi total Rp ${Number(design.estimated_price).toLocaleString("id-ID")}`}</small>
        </div>
        <div className="preview-actions">
          <a className="button button-dark" href={orderUrl} target="_blank" rel="noreferrer"><MessageCircle size={15} aria-hidden="true" /> Pesan {quantity > 1 ? `${quantity} unit ` : ""}via WhatsApp <ArrowUpRight size={15} aria-hidden="true" /></a>
          <a className="button button-outline" href={askUrl} target="_blank" rel="noreferrer">Tanya dulu <ArrowUpRight size={14} aria-hidden="true" /></a>
          <button className="button button-outline" type="button" onClick={() => void copyText(previewUrl, "link")}>{copied === "link" ? <Check size={15} /> : <Copy size={15} />} {copied === "link" ? "Tautan tersalin" : "Salin tautan"}</button>
        </div>
        <div className="preview-chat-preview">
          <p><MessageCircle size={13} aria-hidden="true" /> Contoh pesan yang akan dikirim ke bot</p>
          <code>{orderMessage}</code>
          <button type="button" onClick={() => void copyText(orderMessage, "chat")}>{copied === "chat" ? <Check size={13} /> : <Copy size={13} />} {copied === "chat" ? "Tersalin" : "Salin pesan"}</button>
        </div>
        <p className="preview-code">Kode desain · {design.design_code} · {design.ai_model ?? ""}</p>
      </article>
    </section>
  </main>;
}

export default function DesignPreviewPage() {
  return <Suspense fallback={<main className="preview-state"><LoaderCircle className="spin" size={24} /><p>Memuat desain...</p></main>}><PreviewContent /></Suspense>;
}