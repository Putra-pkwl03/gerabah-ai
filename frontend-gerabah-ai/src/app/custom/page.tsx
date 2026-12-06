"use client";

import type { FormEvent } from "react";
import Link from "next/link";
import Image from "next/image";
import { useEffect, useRef, useState } from "react";
import { ArrowRight, ExternalLink, ImagePlus, Sparkles, X } from "lucide-react";
import { showError, showSuccess } from "@/lib/alerts";
import PotteryViewer from "@/components/pottery-viewer";
import StorefrontHeader from "@/components/storefront-header";
import StorefrontFooter from "@/components/storefront-footer";

type ShapeType = "vas" | "kendi" | "mangkuk" | "pot" | "piring";
type MotifType = "none" | "vertical_ribs" | "horizontal_grooves" | "spiral_groove" | "carved_waves" | "floral_carving" | "batik_kawung" | "batik_parang" | "batik_megamendung" | "leaf_carving";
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
  motif?: MotifType;
  motif_density?: number;
  surface_texture?: string;
  rim_style?: string;
  foot_style?: string;
  handle_count?: number;
  spout_ratio?: number;
  detail_level?: number;
  profile_points?: { height_ratio: number; radius_ratio: number }[];
  craft_notes?: string;
};
type DesignOverrides = Pick<DesignParameters, "shape_type" | "height_cm" | "diameter_cm" | "color_hex" | "profile_points">;
type SavedDesign = {
  design_code: string;
  title: string;
  params_json: DesignParameters;
};
type GenerateResponse = {
  data?: SavedDesign;
  message?: string;
};

function viewerShape(shape?: ShapeType): "vase" | "kendi" | "bowl" | "plate" {
  if (shape === "kendi" || shape === "pot") return "kendi";
  if (shape === "mangkuk") return "bowl";
  if (shape === "piring") return "plate";
  return "vase";
}

export default function CustomDesignPage() {
  const [prompt, setPrompt] = useState("");
  const [shape, setShape] = useState<ShapeType>("vas");
  const [height, setHeight] = useState(42);
  const [diameter, setDiameter] = useState(22);
  const [color, setColor] = useState("#ad563f");
  const [overrides, setOverrides] = useState<DesignOverrides>({});
  const [design, setDesign] = useState<SavedDesign | null>(null);
  const [loading, setLoading] = useState(false);
  const [referenceImage, setReferenceImage] = useState<File | null>(null);
  const [referencePreview, setReferencePreview] = useState<string | null>(null);
  const [referenceError, setReferenceError] = useState("");
  const referenceInput = useRef<HTMLInputElement>(null);
  const referencePreviewUrl = useRef<string | null>(null);

  useEffect(() => () => {
    if (referencePreviewUrl.current) URL.revokeObjectURL(referencePreviewUrl.current);
  }, []);

  function updateReferenceImage(file: File | null) {
    if (referencePreviewUrl.current) URL.revokeObjectURL(referencePreviewUrl.current);
    const previewUrl = file ? URL.createObjectURL(file) : null;
    referencePreviewUrl.current = previewUrl;
    setReferenceImage(file);
    setReferencePreview(previewUrl);
  }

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

    try {
      const body = new FormData();
      body.append("prompt_text", prompt);
      if (design) body.append("base_design_code", design.design_code);
      Object.entries(overrides).forEach(([key, value]) => {
        if (typeof value === "string" || typeof value === "number") body.append(key, String(value));
      });
      if (referenceImage) body.append("reference_image", referenceImage);

      const response = await fetch("/api/public/designs/generate", {
        method: "POST",
        body,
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
      void showSuccess("Desain berhasil dibuat", `Rancangan ${nextDesign.design_code} siap dipratinjau.`);
    } catch (reason) {
      void showError(reason, "Desain belum bisa dibuat.");
    } finally {
      setLoading(false);
    }
  }

  return <main className="storefront custom-page">
    <StorefrontHeader isHome={false} />
    <section className="custom-editor">
      <div className="custom-editor-copy"><p className="eyebrow"><span className="eyebrow-dot" /> Studio desain terbuka</p><h1>Bayangkan bentuknya.<br /><em>Kami putarkan.</em></h1><p>Tulis desain awal, lalu lanjutkan dengan instruksi perubahan. AI akan memakai rancangan terakhir sebagai konteks dan menjaga detail yang tidak kamu minta untuk diubah.</p>
        <form className="custom-form" onSubmit={generate}>
          <div className="reference-image-field">
            <label htmlFor="custom-reference-image">Gambar referensi <span>Opsional</span></label>
            <label className="reference-image-picker" htmlFor="custom-reference-image">
              <ImagePlus size={19} aria-hidden="true" />
              <span><strong>Pilih gambar bentuk atau motif</strong><small>JPG, PNG, atau WebP · maksimal 5 MB</small></span>
              <input
                ref={referenceInput}
                id="custom-reference-image"
                type="file"
                accept="image/jpeg,image/png,image/webp"
                onChange={(event) => {
                  const file = event.currentTarget.files?.[0];
                  if (!file) return;
                  if (!["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
                    setReferenceError("Gunakan gambar JPG, PNG, atau WebP.");
                    event.currentTarget.value = "";
                    return;
                  }
                  if (file.size > 5 * 1024 * 1024) {
                    setReferenceError("Ukuran gambar maksimal 5 MB.");
                    event.currentTarget.value = "";
                    return;
                  }
                  setReferenceError("");
                  updateReferenceImage(file);
                }}
              />
            </label>
            {referencePreview && referenceImage && <div className="reference-image-preview">
              <Image src={referencePreview} alt="Pratinjau gambar referensi gerabah" width={72} height={72} unoptimized />
              <span><strong>{referenceImage.name}</strong><small>{(referenceImage.size / (1024 * 1024)).toFixed(2)} MB · akan dianalisis AI</small></span>
              <button type="button" aria-label="Hapus gambar referensi" onClick={() => {
                if (referenceInput.current) referenceInput.current.value = "";
                setReferenceError("");
                updateReferenceImage(null);
              }}><X size={16} aria-hidden="true" /></button>
            </div>}
            {referenceError && <p className="reference-image-error" role="alert">{referenceError}</p>}
          </div>
          <label htmlFor="custom-prompt">{design ? "Apa yang ingin diubah dari desain ini?" : "Ceritakan desain yang kamu bayangkan"}</label>
          <textarea id="custom-prompt" required minLength={8} maxLength={1200} value={prompt} onChange={(event) => setPrompt(event.target.value)} placeholder={design ? "Contoh: ubah bentuk menjadi mangkuk lebar dan ganti warna menjadi hijau, pertahankan motifnya..." : "Contoh: vas tinggi warna tanah merah, badan membulat, leher kecil dengan garis melingkar..."} />
          <p className="custom-model-note"><Sparkles size={15} aria-hidden="true" /><span>{referenceImage ? "Gambar diproses oleh Gemini. Jika layanan gambar sedang terkendala, coba lagi atau kirim prompt tanpa gambar." : "Desain diproses otomatis, dengan layanan cadangan jika layanan utama sedang terkendala."}</span></p>
          <div className="form-split">
            <div className="form-field"><label htmlFor="custom-shape">Bentuk dasar</label><select id="custom-shape" value={shape} onChange={(event) => { const value = event.target.value as ShapeType; const nextHeight = value === "piring" ? 6 : shape === "piring" ? 42 : height; const nextDiameter = value === "piring" ? 30 : shape === "piring" ? 22 : diameter; setShape(value); setHeight(nextHeight); setDiameter(nextDiameter); setOverrides((current) => ({ ...current, shape_type: value, height_cm: nextHeight, diameter_cm: nextDiameter, profile_points: undefined })); }}><option value="vas">Vas</option><option value="kendi">Kendi</option><option value="mangkuk">Mangkuk</option><option value="pot">Pot tanaman</option><option value="piring">Piring saji</option></select></div>
            <div className="form-field"><label htmlFor="custom-color">Warna tanah</label><div className="color-control"><input id="custom-color" type="color" value={color} onChange={(event) => { setColor(event.target.value); setOverrides((current) => ({ ...current, color_hex: event.target.value })); }} /><span>{color.toUpperCase()}</span></div></div>
          </div>
          <div className="dimension-controls">
            <label htmlFor="custom-height">Tinggi <strong>{height} cm</strong></label><input id="custom-height" type="range" min="5" max="200" step="1" value={height} onChange={(event) => { const value = Number(event.target.value); setHeight(value); setOverrides((current) => ({ ...current, height_cm: value })); }} />
            <label htmlFor="custom-diameter">Diameter <strong>{diameter} cm</strong></label><input id="custom-diameter" type="range" min="4" max="150" step="1" value={diameter} onChange={(event) => { const value = Number(event.target.value); setDiameter(value); setOverrides((current) => ({ ...current, diameter_cm: value })); }} />
          </div>
          <button className="button button-dark" type="submit" disabled={loading}><Sparkles size={15} /> {loading ? "AI sedang membentuk..." : design ? "Kirim revisi ke AI" : "Generate desain 3D"} <ArrowRight size={15} /></button>
        </form>
      </div>
      <div className="custom-preview"><div className="custom-preview-head"><span>{design ? `DESAIN ${design.design_code}` : "PRATINJAU AWAL"}</span><span>PUTAR UNTUK MELIHAT</span></div><PotteryViewer className="custom-preview-canvas" shape={viewerShape(previewParameters.shape_type)} color={previewParameters.color_hex} parameters={previewParameters} /><div className="custom-preview-foot"><span>{design ? design.title : "Pratinjau akan mengikuti desain dan revisi AI"}</span><span>3D · LIVE</span></div>
        {design && <div className="preview-actions"><Link className="button button-outline" href={`/preview/${design.design_code}`}>Buka dan bagikan desain <ExternalLink size={14} /></Link><p>{design.params_json.craft_notes}</p></div>}
      </div>
    </section>
    <StorefrontFooter whatsappNumber={process.env.NEXT_PUBLIC_WHATSAPP_NUMBER ?? ""} />
  </main>;
}
