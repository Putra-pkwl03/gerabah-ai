"use client";

import type { FormEvent } from "react";
import Link from "next/link";
import { useState } from "react";
import { ArrowLeft, ArrowRight, ExternalLink, Sparkles } from "lucide-react";
import PotteryViewer from "@/components/pottery-viewer";

type ShapeType = "vas" | "kendi" | "mangkuk" | "pot";
type DesignParameters = {
  shape_type?: ShapeType;
  height_cm?: number;
  diameter_cm?: number;
  neck_ratio?: number;
  belly_ratio?: number;
  base_ratio?: number;
  shoulder_ratio?: number;
  foot_height_ratio?: number;
  rim_flare_ratio?: number;
  wall_thickness_ratio?: number;
  color_hex?: string;
  finish?: string;
  motif?: string;
  surface_texture?: string;
  rim_style?: string;
  foot_style?: string;
  handle_count?: number;
  spout_ratio?: number;
  detail_level?: number;
  profile_points?: { height_ratio: number; radius_ratio: number }[];
  craft_notes?: string;
};
type DesignOverrides = Pick<DesignParameters, "shape_type" | "height_cm" | "diameter_cm" | "color_hex">;
type SavedDesign = {
  design_code: string;
  title: string;
  params_json: DesignParameters;
};
type GenerateResponse = {
  data?: SavedDesign;
  message?: string;
};

function viewerShape(shape?: ShapeType): "vase" | "kendi" | "bowl" {
  if (shape === "kendi" || shape === "pot") return "kendi";
  if (shape === "mangkuk") return "bowl";
  return "vase";
}

export default function CustomDesignPage() {
  const [provider, setProvider] = useState("gemini");
  const [prompt, setPrompt] = useState("");
  const [shape, setShape] = useState<ShapeType>("vas");
  const [height, setHeight] = useState(42);
  const [diameter, setDiameter] = useState(22);
  const [color, setColor] = useState("#ad563f");
  const [overrides, setOverrides] = useState<DesignOverrides>({});
  const [design, setDesign] = useState<SavedDesign | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");

  const previewParameters: DesignParameters = {
    ...(design?.params_json ?? {}),
    ...overrides,
    shape_type: overrides.shape_type ?? design?.params_json.shape_type ?? shape,
    height_cm: overrides.height_cm ?? design?.params_json.height_cm ?? height,
    diameter_cm: overrides.diameter_cm ?? design?.params_json.diameter_cm ?? diameter,
    color_hex: overrides.color_hex ?? design?.params_json.color_hex ?? color,
  };

  async function generate(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setLoading(true);
    setError("");

    try {
      const response = await fetch("/api/public/designs/generate", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          provider,
          prompt_text: prompt,
          ...(design ? { base_design_code: design.design_code } : {}),
          ...overrides,
        }),
      });
      const result: GenerateResponse = await response.json();
      if (!response.ok) throw new Error(result.message ?? "Desain belum bisa dibuat.");
      if (!result.data) throw new Error("Backend tidak mengembalikan desain.");

      const nextDesign = result.data;
      setDesign(nextDesign);
      setShape(nextDesign.params_json.shape_type ?? "vas");
      setHeight(nextDesign.params_json.height_cm ?? 42);
      setDiameter(nextDesign.params_json.diameter_cm ?? 22);
      setColor(nextDesign.params_json.color_hex ?? "#ad563f");
      setOverrides({});
      setPrompt("");
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Desain belum bisa dibuat.");
    } finally {
      setLoading(false);
    }
  }

  return <main className="custom-page">
    <header className="custom-page-header"><Link className="wordmark" href="/"><span className="wordmark-mark">D</span><span className="wordmark-name">DARNO<span>GERABAH KASONGAN</span></span></Link><Link className="text-link" href="/"><ArrowLeft size={14} /> Kembali ke katalog</Link></header>
    <section className="custom-editor">
      <div className="custom-editor-copy"><p className="eyebrow">Studio desain terbuka</p><h1>Bayangkan bentuknya.<br /><em>Kami putarkan.</em></h1><p>Tulis desain awal, lalu lanjutkan dengan instruksi perubahan. AI akan memakai rancangan terakhir sebagai konteks dan menjaga detail yang tidak kamu minta untuk diubah.</p>
        <form className="custom-form" onSubmit={generate}>
          <label htmlFor="custom-prompt">{design ? "Apa yang ingin diubah dari desain ini?" : "Ceritakan desain yang kamu bayangkan"}</label>
          <textarea id="custom-prompt" required minLength={8} maxLength={1200} value={prompt} onChange={(event) => setPrompt(event.target.value)} placeholder={design ? "Contoh: ubah bentuk menjadi mangkuk lebar dan ganti warna menjadi hijau, pertahankan motifnya..." : "Contoh: vas tinggi warna tanah merah, badan membulat, leher kecil dengan garis melingkar..."} />
          <div className="form-field"><label htmlFor="custom-provider">Mesin desain AI</label><select id="custom-provider" value={provider} onChange={(event) => setProvider(event.target.value)}><option value="groq">Groq · Qwen 3.8 27B</option><option value="gemini">Gemini · Flash Lite</option></select></div>
          <div className="form-split">
            <div className="form-field"><label htmlFor="custom-shape">Bentuk dasar</label><select id="custom-shape" value={shape} onChange={(event) => { const value = event.target.value as ShapeType; setShape(value); setOverrides((current) => ({ ...current, shape_type: value })); }}><option value="vas">Vas</option><option value="kendi">Kendi</option><option value="mangkuk">Mangkuk</option><option value="pot">Pot tanaman</option></select></div>
            <div className="form-field"><label htmlFor="custom-color">Warna tanah</label><div className="color-control"><input id="custom-color" type="color" value={color} onChange={(event) => { setColor(event.target.value); setOverrides((current) => ({ ...current, color_hex: event.target.value })); }} /><span>{color.toUpperCase()}</span></div></div>
          </div>
          <div className="dimension-controls">
            <label htmlFor="custom-height">Tinggi <strong>{height} cm</strong></label><input id="custom-height" type="range" min="5" max="200" step="1" value={height} onChange={(event) => { const value = Number(event.target.value); setHeight(value); setOverrides((current) => ({ ...current, height_cm: value })); }} />
            <label htmlFor="custom-diameter">Diameter <strong>{diameter} cm</strong></label><input id="custom-diameter" type="range" min="4" max="150" step="1" value={diameter} onChange={(event) => { const value = Number(event.target.value); setDiameter(value); setOverrides((current) => ({ ...current, diameter_cm: value })); }} />
          </div>
          {error && <p className="login-error" role="alert">{error}</p>}
          <button className="button button-dark" type="submit" disabled={loading}><Sparkles size={15} /> {loading ? "AI sedang membentuk..." : design ? "Kirim revisi ke AI" : "Generate desain 3D"} <ArrowRight size={15} /></button>
        </form>
      </div>
      <div className="custom-preview"><div className="custom-preview-head"><span>{design ? `DESAIN ${design.design_code}` : "PRATINJAU AWAL"}</span><span>PUTAR UNTUK MELIHAT</span></div><PotteryViewer className="custom-preview-canvas" shape={viewerShape(previewParameters.shape_type)} color={previewParameters.color_hex} parameters={previewParameters} /><div className="custom-preview-foot"><span>{design ? design.title : "Pratinjau akan mengikuti desain dan revisi AI"}</span><span>3D · LIVE</span></div>
        {design && <div className="preview-actions"><Link className="button button-outline" href={`/preview/${design.design_code}`}>Buka dan bagikan desain <ExternalLink size={14} /></Link><p>{design.params_json.craft_notes}</p></div>}
      </div>
    </section>
    <footer className="custom-page-footer"><span>Setiap revisi menyimpan tautan desain terbaru.</span><span>Gerabah Darno · Kasongan</span></footer>
  </main>;
}
