"use client";

import type { FormEvent, ReactNode } from "react";
import Link from "next/link";
import Image from "next/image";
import { useRouter } from "next/navigation";
import { useEffect, useRef, useState } from "react";
import { ArrowDownRight, ArrowLeft, ArrowRight, ArrowUpRight, Boxes, CalendarDays, Check, ChevronDown, ClipboardList, LayoutDashboard, LogOut, MapPin, MessageCircle, PackageCheck, Palette, Save, Settings2, ShieldCheck, Sparkles, Store, type LucideIcon } from "lucide-react";
import PotteryViewer from "@/components/pottery-viewer";
import { confirmAction, showError, showSuccess } from "@/lib/alerts";
import { adminApi } from "@/lib/admin-api";

const navItems = [
  { id: "overview", label: "Ringkasan & Kapasitas", icon: LayoutDashboard },
  { id: "studio", label: "Studio Ide 3D & Katalog", icon: Sparkles },
  { id: "gallery", label: "Galeri Desain Custom", icon: Boxes },
  { id: "orders", label: "Pesanan & Jadwal", icon: ClipboardList },
  { id: "settings", label: "Aturan & Info Bengkel", icon: Settings2 },
] as const;
type DashboardSection = (typeof navItems)[number]["id"];

type Capacity = { id: number; group_code: string; group_name: string; worker_count: number; daily_capacity_units: number; used_units: number; used_percent: number };
type DesignParams = { shape_type?: string; height_cm?: number; diameter_cm?: number; color_hex?: string; neck_ratio?: number; belly_ratio?: number; base_ratio?: number; estimated_price_idr?: number; estimated_minutes_per_unit?: number; craft_notes?: string; [key: string]: unknown };
type Product = { id: number; slug: string; name: string; category: string; price: string | number | null; image_url?: string | null; height_cm: string | number | null; diameter_cm: string | number | null; est_minutes_per_unit: number; description: string | null; is_active: boolean; design?: { design_code: string; params_json: DesignParams } | null };
type Design = { id: number; design_code: string; source: string; title: string; prompt_text: string | null; params_json: DesignParams; estimated_price: string | number; est_minutes_per_unit: number; is_published_to_catalog: boolean };
type Order = { id: number; order_code: string; customer_name: string; customer_phone: string | null; quantity: number; core_team_units: number; neighbor_units: number; start_date: string | null; estimated_finish_date: string | null; status: string; notes: string | null; payment_status: string; payment_note: string | null; payment_proof_url: string | null; requires_dp: boolean; dp_percent: number | null; total_price: string | number | null; dp_amount: string | number | null; product?: Product | null; design?: Design | null };
type OverviewData = { metrics: { active_orders: number; units_in_progress: number; saved_designs: number; active_products: number; awaiting_payment?: number; waiting_dp?: number }; capacities: Capacity[]; orders: Order[] };
type Paginator<T> = { data: T[] };

const emptyOverview: OverviewData = { metrics: { active_orders: 0, units_in_progress: 0, saved_designs: 0, active_products: 0 }, capacities: [], orders: [] };

function statusLabel(status: string) {
  return ({ pending: "Menunggu", menunggu_dp: "Menunggu DP", in_progress: "Diproses", completed: "Selesai", rejected: "Ditolak" } as Record<string, string>)[status] ?? status;
}

function paymentLabel(status: string) {
  return ({ unpaid: "Belum bayar", awaiting_verification: "Perlu dicek", paid: "Sudah bayar", rejected: "Bukti ditolak" } as Record<string, string>)[status] ?? status ?? "Belum bayar";
}

function rupiah(value: string | number | null | undefined) {
  return `Rp ${Number(value ?? 0).toLocaleString("id-ID")}`;
}

function productPriceLabel(price: Product["price"]) {
  return price != null && Number(price) > 0
    ? `Rp ${Number(price).toLocaleString("id-ID")}`
    : "Tanya harga";
}

function reportDashboardError(reason: unknown, fallback: string) {
  if (reason instanceof Error && reason.message === "Sesi admin berakhir.") return;
  void showError(reason, fallback);
}

function designShape(design?: Design | Product["design"]) {
  const shape = design?.params_json?.shape_type;
  if (shape === "kendi") return "silhouette-round";
  if (shape === "mangkuk" || shape === "piring") return "silhouette-bowl";
  return "silhouette-tall";
}

function promptShape(prompt: string) {
  const text = prompt.toLowerCase();
  if (text.includes("piring") || text.includes("plate")) return "piring";
  if (text.includes("mangkuk") || text.includes("bowl")) return "mangkuk";
  if (text.includes("kendi")) return "kendi";
  if (text.includes("pot")) return "pot";
  if (text.includes("vas") || text.includes("vase")) return "vas";
  return undefined;
}

function PageHeading({ section, onNewOrder }: { section: DashboardSection; onNewOrder: () => void }) {
  const titles: Record<Exclude<DashboardSection, "overview">, string> = {
    studio: "Studio ide 3D",
    gallery: "Galeri desain",
    orders: "Pesanan & jadwal",
    settings: "Aturan bengkel",
  };
  if (section === "overview") {
    return <section className="dash-hero" aria-labelledby="dash-hero-title">
      <div className="dash-hero-copy">
        <h1 id="dash-hero-title">Selamat pagi,<br />Pak Darno</h1>
        <p>Semangat berkarya, karya Anda berharga!</p>
        <span className="dash-hero-rule" aria-hidden="true" />
        <button className="dash-hero-action" type="button" onClick={onNewOrder}><ClipboardList size={13} aria-hidden="true" /> Catat pesanan <ArrowRight size={12} aria-hidden="true" /></button>
      </div>
      <div className="dash-hero-art" aria-hidden="true" />
    </section>;
  }
  return <div className="dash-page-heading">
    <div className="dash-heading-copy">
      <h1>{titles[section]}</h1>
    </div>
  </div>;
}

function PanelHeading({ icon: Icon, title, description, trailing }: { icon: LucideIcon; title: string; description?: string; trailing?: ReactNode }) {
  return <div className="dash-panel-heading">
    <div className="dash-panel-title">
      <span className="dash-panel-icon"><Icon size={16} strokeWidth={1.8} aria-hidden="true" /></span>
      <div><h2>{title}</h2>{description && <p>{description}</p>}</div>
    </div>
    {trailing && <div className="dash-panel-trailing">{trailing}</div>}
  </div>;
}

function CapacityRow({ capacity, onSave }: { capacity: Capacity; onSave: (id: number, units: number) => Promise<void> }) {
  const [units, setUnits] = useState(capacity.daily_capacity_units);
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);
  async function save() {
    setSaving(true);
    try {
      await onSave(capacity.id, units);
      setSaved(true);
      void showSuccess("Kapasitas tersimpan", `Kuota ${capacity.group_name} berhasil diperbarui.`);
      window.setTimeout(() => setSaved(false), 1600);
    } catch (reason) {
      reportDashboardError(reason, "Kapasitas belum tersimpan.");
    } finally {
      setSaving(false);
    }
  }
  return <div className="capacity-row">
    <div className="capacity-name"><strong>{capacity.group_name}</strong><small>{capacity.worker_count} perajin</small></div>
    <div className="capacity-track" aria-label={`${capacity.group_name} terpakai ${capacity.used_percent}%`}><div className={`capacity-fill${capacity.group_code === "neighbor_network" ? " neighbor" : ""}`} style={{ width: `${capacity.used_percent}%` }} /></div>
    <span className="capacity-number">{capacity.used_units} /</span>
    <input className="capacity-edit" aria-label={`Kapasitas harian ${capacity.group_name}`} type="number" min="0" value={units} onChange={(event) => setUnits(Number(event.target.value))} />
    <button className="icon-save" aria-label={`Simpan kapasitas ${capacity.group_name}`} type="button" disabled={saving} onClick={() => void save()}>{saved ? <Check size={13} /> : <Save size={13} />}</button>
  </div>;
}

function OrderRow({ order }: { order: Order }) {
  const itemName = order.product?.name ?? order.design?.title ?? "Desain custom";
  const paymentBadge = order.requires_dp ? `DP ${order.dp_percent ?? 50}% · ${paymentLabel(order.payment_status)}` : paymentLabel(order.payment_status);
  return <div className="order-row"><div><strong>{order.order_code} · {order.customer_name}</strong><small>{itemName} · {order.quantity} unit · {order.estimated_finish_date ?? "Jadwal belum diatur"}</small><small className={`payment-line ${order.payment_status}`}>{paymentBadge}</small></div><span className={`order-tag ${order.status}`}>{statusLabel(order.status)}</span></div>;
}

function Overview({ data, onOpenOrders, onSaveCapacity }: { data: OverviewData; onOpenOrders: () => void; onSaveCapacity: (id: number, units: number) => Promise<void> }) {
  const capacityTotal = data.capacities.reduce((sum, item) => sum + item.daily_capacity_units, 0);
  const usedTotal = data.capacities.reduce((sum, item) => sum + item.used_units, 0);
  const utilization = capacityTotal ? Math.min(100, Math.round((usedTotal / capacityTotal) * 100)) : 0;
  return <>
    <div className="metric-grid">
      <article className="metric-card"><div className="metric-label"><span>Pesanan aktif</span></div><div className="metric-value">{data.metrics.active_orders.toString().padStart(2, "0")} <small>pesanan</small></div><div className="metric-trend">Pesanan yang masih berjalan</div></article>
      <article className="metric-card"><div className="metric-label"><span>Unit dalam proses</span></div><div className="metric-value">{data.metrics.units_in_progress} <small>unit</small></div><div className="metric-trend">Tim inti & perajin tetangga</div></article>
      <article className="metric-card"><div className="metric-label"><span>Kapasitas hari ini</span></div><div className="metric-value">{utilization}<small>% terpakai</small></div><div className="metric-trend">{usedTotal} dari {capacityTotal} unit</div></article>
      <article className="metric-card"><div className="metric-label"><span>Desain tersimpan</span></div><div className="metric-value">{data.metrics.saved_designs} <small>desain</small></div><div className="metric-trend">{data.metrics.active_products} produk aktif</div></article>
      <article className="metric-card"><div className="metric-label"><span>Perlu dicek bayar</span></div><div className="metric-value">{data.metrics.awaiting_payment ?? 0} <small>bukti</small></div><div className="metric-trend">{data.metrics.waiting_dp ?? 0} pesanan menunggu DP</div></article>
    </div>
    <div className="dashboard-columns">
      <section className="dash-panel">
        <PanelHeading icon={LayoutDashboard} title="Kapasitas produksi" description="Edit kuota harian per tim" trailing={<span className="status-pill">{data.capacities.length} kelompok</span>} />
        <div className="capacity-list">{data.capacities.map((capacity) => <CapacityRow key={capacity.id} capacity={capacity} onSave={onSaveCapacity} />)}</div>
        <PanelHeading icon={CalendarDays} title="Pesanan mendatang" description="Jadwal kerja terdekat" trailing={<button type="button" onClick={onOpenOrders}>Lihat semua <ArrowRight size={12} /></button>} />
        <div className="order-list">{data.orders.slice(0, 3).map((order) => <OrderRow key={order.id} order={order} />)}</div>
      </section>
      <section className="dash-panel">
        <PanelHeading icon={ClipboardList} title="Antrean pesanan" description="Yang perlu diperhatikan" trailing={<span className="status-pill"><i /> {data.orders.length} terjadwal</span>} />
        <div className="order-list">{data.orders.slice(0, 5).map((order) => <OrderRow key={order.id} order={order} />)}</div>
        <PanelHeading icon={ShieldCheck} title="Catatan bengkel" description="Pengingat untuk pesanan" />
        <div className="order-list"><div className="order-row workshop-reminder"><div><strong>Pengiriman tanpa garansi pecah</strong><small>Pastikan pelanggan menerima informasi ini.</small></div><ArrowUpRight size={14} aria-hidden="true" /></div></div>
      </section>
    </div>
  </>;
}

function Studio({ products, onReload }: { products: Product[]; onReload: () => void }) {
  const [shape, setShape] = useState<"auto" | "vase" | "kendi" | "bowl" | "plate">("auto");
  const [color, setColor] = useState("#ad563f");
  const [prompt, setPrompt] = useState("");
  const [height, setHeight] = useState(42);
  const [diameter, setDiameter] = useState(22);
  const [customColor, setCustomColor] = useState(false);
  const [customHeight, setCustomHeight] = useState(false);
  const [customDiameter, setCustomDiameter] = useState(false);
  const [generated, setGenerated] = useState<Design | null>(null);
  const [busy, setBusy] = useState(false);
  const [productName, setProductName] = useState("");
  const [productPrice, setProductPrice] = useState(0);
  const selectedShape = shape === "auto"
    ? promptShape(prompt) ?? generated?.params_json.shape_type ?? "vas"
    : ({ vase: "vas", kendi: "kendi", bowl: "mangkuk", plate: "piring" } as const)[shape];
  const viewerShape = selectedShape === "piring"
    ? "plate"
    : selectedShape === "mangkuk"
      ? "bowl"
      : selectedShape === "kendi" || selectedShape === "pot"
        ? "kendi"
        : "vase";
  const previewParameters: DesignParams = {
    ...generated?.params_json,
    shape_type: selectedShape,
    height_cm: height,
    diameter_cm: diameter,
    color_hex: color,
    ...(generated?.params_json.shape_type === selectedShape ? {} : { profile_points: undefined }),
  };

  async function previewDesign(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setBusy(true);
    try {
      const result = await adminApi<{ data: Design }>("designs/generate", { method: "POST", body: JSON.stringify({
        prompt_text: prompt,
        ...(shape !== "auto" || promptShape(prompt) ? { shape_type: selectedShape } : {}),
        ...(customHeight ? { height_cm: height } : {}),
        ...(customDiameter ? { diameter_cm: diameter } : {}),
        ...(customColor ? { color_hex: color } : {}),
      }) });
      setGenerated(result.data);
      if (!customHeight) setHeight(Number(result.data.params_json.height_cm ?? height));
      if (!customDiameter) setDiameter(Number(result.data.params_json.diameter_cm ?? diameter));
      if (!customColor && typeof result.data.params_json.color_hex === "string") setColor(result.data.params_json.color_hex);
      setProductName(result.data.title);
      setProductPrice(Number(result.data.estimated_price));
      void showSuccess("Desain berhasil dibuat", `Kode desain ${result.data.design_code} siap diterbitkan.`);
    } catch (reason) {
      reportDashboardError(reason, "Desain belum dapat dibuat.");
    } finally {
      setBusy(false);
    }
  }
  async function publish(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!generated) return;
    const confirmed = await confirmAction({
      title: "Terbitkan produk ke katalog?",
      text: `${productName.trim()} akan ditampilkan di katalog dengan harga ${rupiah(productPrice)}.`,
      confirmText: "Terbitkan produk",
    });
    if (!confirmed) return;
    setBusy(true);
    try {
      await adminApi(`designs/${generated.design_code}/publish`, { method: "POST", body: JSON.stringify({ name: productName, price: productPrice, category: "Gerabah custom" }) });
      void showSuccess("Produk diterbitkan", `${productName.trim()} sudah masuk ke katalog.`);
      onReload();
    } catch (reason) {
      reportDashboardError(reason, "Produk belum dapat diterbitkan.");
    } finally {
      setBusy(false);
    }
  }
  return <div className="studio-layout">
    <section className="studio-viewer">
      <div className="studio-viewer-head">
        <div className="studio-viewer-title"><span className="studio-viewer-icon"><Boxes size={16} aria-hidden="true" /></span><span><strong>Pratinjau 3D</strong><small>{generated ? `Desain ${generated.design_code}` : "Putar untuk melihat dari berbagai sudut"}</small></span></div>
        <span className="studio-viewer-state"><i /> Interaktif</span>
      </div>
      <PotteryViewer className="studio-viewer-canvas" shape={viewerShape} color={color} parameters={previewParameters} />
    </section>
    <section className="studio-form">
      <form className="studio-generate-form" onSubmit={previewDesign}>
      <div className="studio-section-heading"><span className="studio-section-icon"><Sparkles size={16} aria-hidden="true" /></span><div><h2>Rancang bentuk</h2><p>Mulai dari ide, lalu sesuaikan detail gerabahnya.</p></div></div>
      <div className="form-field"><label htmlFor="design-prompt">Catatan desain</label><textarea id="design-prompt" required minLength={8} value={prompt} onChange={(event) => setPrompt(event.target.value)} placeholder="Contoh: vas tinggi dengan bahu membulat..." /></div>
      <div className="form-field"><label htmlFor="design-shape">Siluet</label><select id="design-shape" value={shape} onChange={(event) => setShape(event.target.value as typeof shape)}><option value="auto">Ikuti catatan desain</option><option value="vase">Vas ramping</option><option value="kendi">Kendi bulat</option><option value="bowl">Mangkuk lebar</option><option value="plate">Piring saji</option></select></div>
      <div className="form-split"><div className="form-field"><label htmlFor="design-height">Tinggi · {height} cm</label><input id="design-height" type="range" min="5" max="200" value={height} onChange={(event) => { setHeight(Number(event.target.value)); setCustomHeight(true); }} /></div><div className="form-field"><label htmlFor="design-diameter">Diameter · {diameter} cm</label><input id="design-diameter" type="range" min="4" max="150" value={diameter} onChange={(event) => { setDiameter(Number(event.target.value)); setCustomDiameter(true); }} /></div></div>
      <div className="form-field"><label htmlFor="design-color">Warna tanah</label><div className="color-control"><input id="design-color" type="color" value={color} onChange={(event) => { setColor(event.target.value); setCustomColor(true); }} /><span>{color.toUpperCase()}</span></div></div>
      <button className="button button-dark" type="submit" disabled={busy}><Sparkles size={14} /> {busy ? "AI sedang merancang..." : "Generate desain 3D"} <ArrowRight size={14} /></button>
      </form>
      {generated && <form className="publish-form" onSubmit={publish}><div className="studio-section-heading"><span className="studio-section-icon"><PackageCheck size={16} aria-hidden="true" /></span><div><h3>Terbitkan ke katalog</h3><p>Jadikan rancangan ini produk bengkel.</p></div></div><div className="form-field"><label htmlFor="publish-name">Nama produk</label><input id="publish-name" value={productName} onChange={(event) => setProductName(event.target.value)} required /></div><div className="form-field"><label htmlFor="publish-price">Harga dasar (Rp)</label><input id="publish-price" type="number" min="0" value={productPrice} onChange={(event) => setProductPrice(Number(event.target.value))} required /></div><button type="submit" disabled={busy}>Terbitkan produk <ArrowUpRight size={13} /></button></form>}
      <div className="studio-saved-designs"><div className="studio-saved-heading"><Palette size={15} aria-hidden="true" /><strong>Produk katalog</strong></div>{products.slice(0, 4).map((product) => <span key={product.id}>{product.name}<small>{productPriceLabel(product.price)}</small></span>)}</div>
    </section>
  </div>;
}

function GalleryModel({ design }: { design: Design }) {
  const containerRef = useRef<HTMLDivElement>(null);
  const [isNearViewport, setIsNearViewport] = useState(false);

  useEffect(() => {
    const container = containerRef.current;
    if (!container) return;

    const observer = new IntersectionObserver(
      ([entry]) => setIsNearViewport(entry.isIntersecting),
      { rootMargin: "100px" },
    );
    observer.observe(container);

    return () => observer.disconnect();
  }, []);

  return <div ref={containerRef} className="gallery-model-slot">
    {isNearViewport
      ? <PotteryViewer className="gallery-model" parameters={design.params_json} />
      : <div className="gallery-model-placeholder" aria-hidden="true" />}
  </div>;
}

function Gallery({ designs }: { designs: Design[] }) {
  return <section className="dash-panel gallery-panel">
    <PanelHeading icon={Palette} title="Rancangan tersimpan" description="Karya dari studio dan permintaan pelanggan." trailing={<span className="status-pill">{designs.length} desain</span>} />
    {designs.length ? <div className="gallery-grid">{designs.map((design) => <article className="gallery-item" key={design.id}>
      <div className={`gallery-swatch ${designShape(design)}`}><span className="gallery-design-code">{design.design_code}</span><GalleryModel design={design} /></div>
      <div className="gallery-item-meta"><span>{design.source}</span><span>{design.est_minutes_per_unit} menit/unit</span></div>
      <h3>{design.title}</h3>
      <Link className="gallery-link" href={`/preview/${design.design_code}`}>Lihat rancangan <ArrowUpRight size={13} aria-hidden="true" /></Link>
    </article>)}</div> : <div className="dashboard-empty"><span className="dashboard-empty-icon"><Palette size={19} aria-hidden="true" /></span><strong>Belum ada rancangan tersimpan</strong><p>Desain yang dibuat melalui studio akan muncul di sini.</p></div>}
  </section>;
}

function NewOrderForm({ products, onCreated }: { products: Product[]; onCreated: () => void }) {
  const [customer, setCustomer] = useState("");
  const [phone, setPhone] = useState("");
  const [productId, setProductId] = useState("");
  const [quantity, setQuantity] = useState(1);
  const [core, setCore] = useState(1);
  const [neighbors, setNeighbors] = useState(0);
  const [saving, setSaving] = useState(false);
  async function createOrder(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!Number.isInteger(quantity) || quantity < 1 || !Number.isInteger(core) || !Number.isInteger(neighbors) || core < 0 || neighbors < 0 || core + neighbors !== quantity) {
      await showError("Alokasi tim inti dan perajin tetangga harus berjumlah sama dengan jumlah unit.");
      return;
    }

    const confirmed = await confirmAction({
      title: "Simpan pesanan manual?",
      text: `Pesanan ${quantity} unit untuk ${customer.trim()} akan ditambahkan ke antrean.`,
      confirmText: "Simpan pesanan",
    });
    if (!confirmed) return;

    setSaving(true);
    try {
      await adminApi("orders", { method: "POST", body: JSON.stringify({ customer_name: customer, customer_phone: phone, product_id: Number(productId), quantity, core_team_units: core, neighbor_units: neighbors }) });
      void showSuccess("Pesanan tersimpan", `Pesanan untuk ${customer.trim()} sudah masuk ke antrean.`);
      setCustomer("");
      setPhone("");
      onCreated();
    } catch (reason) {
      reportDashboardError(reason, "Pesanan belum tersimpan.");
    } finally {
      setSaving(false);
    }
  }
  return <details className="new-order-details">
    <summary><span className="new-order-icon"><ClipboardList size={17} aria-hidden="true" /></span><span className="new-order-copy"><strong>Catat pesanan manual</strong><small>Masukkan detail pesanan yang diterima langsung.</small></span><ChevronDown className="new-order-chevron" size={16} aria-hidden="true" /></summary>
    <form className="new-order-form" onSubmit={createOrder}>
      <div className="form-field"><label htmlFor="order-customer">Nama pelanggan</label><input id="order-customer" required value={customer} onChange={(event) => setCustomer(event.target.value)} /></div>
      <div className="form-field"><label htmlFor="order-phone">Nomor telepon</label><input id="order-phone" value={phone} onChange={(event) => setPhone(event.target.value)} /></div>
      <div className="form-field"><label htmlFor="order-product">Produk</label><select id="order-product" required value={productId} onChange={(event) => setProductId(event.target.value)}><option value="">Pilih produk</option>{products.filter((product) => product.is_active).map((product) => <option value={product.id} key={product.id}>{product.name}</option>)}</select></div>
      <div className="form-field"><label htmlFor="order-quantity">Jumlah unit</label><input id="order-quantity" type="number" min="1" value={quantity} onChange={(event) => { const next = Number(event.target.value); setQuantity(next); setCore(next - neighbors); }} /></div>
      <div className="form-split">
        <div className="form-field"><label htmlFor="order-core">Tim inti</label><input id="order-core" type="number" min="0" max={quantity} value={core} onChange={(event) => { const next = Number(event.target.value); setCore(next); setNeighbors(quantity - next); }} /></div>
        <div className="form-field"><label htmlFor="order-neighbors">Tetangga</label><input id="order-neighbors" type="number" min="0" max={quantity} value={neighbors} onChange={(event) => { const next = Number(event.target.value); setNeighbors(next); setCore(quantity - next); }} /></div>
      </div>
      <button className="button button-dark" type="submit" disabled={saving}>{saving ? "Menyimpan..." : "Simpan pesanan"} <ArrowRight size={13} /></button>
    </form>
  </details>;
}

function Orders({ orders, products, onReload }: { orders: Order[]; products: Product[]; onReload: () => void }) {
  async function updateOrder(id: number, orderCode: string, field: string, nextValue: string, payload: Record<string, unknown>) {
    const confirmed = await confirmAction({
      title: `Ubah ${field.toLowerCase()}?`,
      text: `${orderCode}: ${field} akan diubah menjadi "${nextValue}".`,
      confirmText: "Simpan perubahan",
      danger: nextValue === "Ditolak" || nextValue === "Bukti ditolak",
    });
    if (!confirmed) return;

    try {
      await adminApi(`orders/${id}`, { method: "PATCH", body: JSON.stringify(payload) });
      void showSuccess("Status diperbarui", `${field} ${orderCode} berhasil diubah.`);
      onReload();
    } catch (reason) {
      reportDashboardError(reason, "Perubahan status pesanan belum tersimpan.");
    }
  }
  return <>
    <NewOrderForm products={products} onCreated={onReload} />
    <section className="dash-panel">
      <PanelHeading icon={ClipboardList} title="Daftar pesanan" description="Jadwal, alokasi, pembayaran, dan status tersimpan" trailing={<span className="status-pill"><i /> {orders.length} pesanan</span>} />
      <div className="table-wrap">
        <table className="data-table">
          <thead><tr><th>Kode & pelanggan</th><th>Pesanan</th><th>Jadwal selesai</th><th>Alokasi</th><th>Pembayaran</th><th>Status</th></tr></thead>
          <tbody>{orders.map((order) => <tr key={order.id}>
            <td><strong>{order.order_code}</strong><small>{order.customer_name}</small>{order.customer_phone && <small>{order.customer_phone}</small>}</td>
            <td>{order.product?.name ?? order.design?.title ?? "Desain custom"} · {order.quantity} unit</td>
            <td>{order.estimated_finish_date ?? "Belum diatur"}</td>
            <td>{order.core_team_units} inti · {order.neighbor_units} tetangga</td>
            <td>
              <div className="payment-cell">
                <span className={`payment-badge ${order.payment_status}`}>{paymentLabel(order.payment_status)}</span>
                {order.requires_dp && <small>Wajib DP {order.dp_percent ?? 50}% · {rupiah(order.dp_amount)} dari {rupiah(order.total_price)}</small>}
                {order.payment_note && <small className="payment-note">{order.payment_note}</small>}
                {order.payment_proof_url && <a href={order.payment_proof_url} target="_blank" rel="noreferrer">Lihat bukti <ArrowUpRight size={11} /></a>}
                <select
                  className="status-select payment-select"
                  value={order.payment_status}
                  aria-label={`Pembayaran ${order.order_code}`}
                  onChange={(event) => {
                    const nextStatus = event.currentTarget.value;
                    event.currentTarget.value = order.payment_status;
                    if (nextStatus !== order.payment_status) {
                      void updateOrder(order.id, order.order_code, "Pembayaran", paymentLabel(nextStatus), { payment_status: nextStatus });
                    }
                  }}
                >
                  <option value="unpaid">Belum bayar</option>
                  <option value="awaiting_verification">Perlu dicek</option>
                  <option value="paid">Sudah bayar</option>
                  <option value="rejected">Bukti ditolak</option>
                </select>
              </div>
            </td>
            <td>
              <select
                className="status-select"
                value={order.status}
                aria-label={`Status ${order.order_code}`}
                onChange={(event) => {
                  const nextStatus = event.currentTarget.value;
                  event.currentTarget.value = order.status;
                  if (nextStatus !== order.status) {
                    void updateOrder(order.id, order.order_code, "Status pesanan", statusLabel(nextStatus), { status: nextStatus });
                  }
                }}
              >
                <option value="pending">Menunggu</option>
                <option value="menunggu_dp">Menunggu DP</option>
                <option value="in_progress">Diproses</option>
                <option value="completed">Selesai</option>
                <option value="rejected">Ditolak</option>
              </select>
            </td>
          </tr>)}</tbody>
        </table>
      </div>
    </section>
  </>;
}

function ProductRow({ product, onSave }: { product: Product; onSave: (product: Product, values: { name: string; price: number | null; is_active: boolean }) => Promise<void> }) {
  const [name, setName] = useState(product.name);
  const [price, setPrice] = useState(product.price == null ? "" : String(product.price));
  const [active, setActive] = useState(product.is_active);
  const [saving, setSaving] = useState(false);

  async function save() {
    const normalizedName = name.trim();
    const normalizedPrice = price === "" ? null : Number(price);
    if (!normalizedName) {
      void showError("Nama produk wajib diisi.");
      return;
    }
    if (normalizedPrice !== null && (!Number.isFinite(normalizedPrice) || normalizedPrice < 0)) {
      void showError("Harga produk harus berupa angka nol atau lebih.");
      return;
    }
    if (product.is_active && !active) {
      const confirmed = await confirmAction({
        title: "Nonaktifkan produk ini?",
        text: `${normalizedName} tidak akan ditampilkan di katalog pelanggan.`,
        confirmText: "Nonaktifkan",
        danger: true,
      });
      if (!confirmed) {
        setActive(true);
        return;
      }
    }

    setSaving(true);
    try {
      await onSave(product, { name: normalizedName, price: normalizedPrice, is_active: active });
      void showSuccess("Produk diperbarui", `${normalizedName} berhasil disimpan.`);
    } catch (reason) {
      reportDashboardError(reason, "Produk belum berhasil disimpan.");
    } finally {
      setSaving(false);
    }
  }

  return <tr>
    <td><input className="table-edit-input" value={name} onChange={(event) => setName(event.target.value)} aria-label={`Nama ${product.name}`} /></td>
    <td><input className="table-edit-input price" type="number" min="0" value={price} placeholder="Belum diatur" onChange={(event) => setPrice(event.target.value)} aria-label={`Harga ${product.name}`} /></td>
    <td>{product.design?.design_code ?? "Manual"}</td>
    <td><label className="toggle-label"><input type="checkbox" checked={active} onChange={(event) => setActive(event.target.checked)} /> Tayang</label></td>
    <td><button className="table-save" type="button" disabled={saving} onClick={() => void save()}><Save size={12} /> {saving ? "Menyimpan..." : "Simpan"}</button></td>
  </tr>;
}

function ProductManager({ products, onReload }: { products: Product[]; onReload: () => void }) {
  async function save(product: Product, values: { name: string; price: number | null; is_active: boolean }) {
    await adminApi(`products/${product.id}`, { method: "PUT", body: JSON.stringify({ ...product, ...values }) });
    onReload();
  }
  return <section className="dash-panel studio-products"><PanelHeading icon={Store} title="Produk katalog" description="Ubah harga, nama, dan status tayang" trailing={<span className="status-pill">{products.length} produk</span>} /><div className="table-wrap"><table className="data-table"><thead><tr><th>Nama produk</th><th>Harga (Rp)</th><th>Desain</th><th>Status</th><th>Aksi</th></tr></thead><tbody>{products.map((product) => <ProductRow key={product.id} product={product} onSave={save} />)}</tbody></table></div></section>;
}

function Settings({ settings, onSave }: { settings: Record<string, string>; onSave: (settings: Record<string, string>) => Promise<void> }) {
  const [form, setForm] = useState(settings);
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState("");
  function change(key: string, value: string) { setForm((previous) => ({ ...previous, [key]: value })); setSaved(""); }
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const confirmed = await confirmAction({
      title: "Simpan perubahan bengkel?",
      text: "Informasi dan kebijakan ini akan digunakan pada katalog dan komunikasi pelanggan.",
      confirmText: "Simpan perubahan",
    });
    if (!confirmed) return;

    setSaving(true);
    try {
      await onSave(form);
      setSaved("Perubahan berhasil disimpan.");
      void showSuccess("Pengaturan tersimpan", "Informasi bengkel berhasil diperbarui.");
    } catch (reason) {
      reportDashboardError(reason, "Pengaturan belum berhasil disimpan.");
    } finally {
      setSaving(false);
    }
  }


  return <div className="settings-layout"><form className="settings-form" onSubmit={submit}><div className="settings-heading"><span className="settings-heading-icon"><Store size={17} aria-hidden="true" /></span><div><h2>Informasi bengkel</h2><p>Kontak, lokasi, dan ketentuan untuk pelanggan.</p></div></div><div className="form-field"><label htmlFor="shop-whatsapp">Nomor WhatsApp internasional</label><input id="shop-whatsapp" value={form.wa_bot_number ?? ""} onChange={(event) => change("wa_bot_number", event.target.value)} /></div><div className="form-field"><label htmlFor="shop-admin">Nomor WhatsApp Pak Darno (perintah bot)</label><input id="shop-admin" placeholder="628xxxxxxxxxx" value={form.admin_wa_number ?? ""} onChange={(event) => change("admin_wa_number", event.target.value)} /></div><div className="form-field"><label htmlFor="shop-policy">Kebijakan pengiriman</label><textarea id="shop-policy" value={form.shipping_warranty_policy ?? ""} onChange={(event) => change("shipping_warranty_policy", event.target.value)} /></div><div className="form-field"><label htmlFor="shop-dp">Kebijakan uang muka</label><textarea id="shop-dp" value={form.dp_policy ?? ""} onChange={(event) => change("dp_policy", event.target.value)} /></div><div className="form-field"><label htmlFor="shop-address"><MapPin size={12} aria-hidden="true" /> Alamat bengkel</label><input id="shop-address" value={form.workshop_address ?? ""} onChange={(event) => change("workshop_address", event.target.value)} /></div><button className="button button-dark" type="submit" disabled={saving}>{saving ? "Menyimpan..." : <>Simpan perubahan <ArrowRight size={14} /></>}</button><p className="form-notice" aria-live="polite">{saved}</p></form><aside className="policy-note"><div className="policy-note-heading"><span><MessageCircle size={16} aria-hidden="true" /></span><div><strong>Perintah WhatsApp Pak Darno</strong><p>Kirim dari nomor admin yang terdaftar.</p></div></div><div className="command-list"><span><code>slot</code> cek kapasitas dan sisa slot</span><span><code>rekap</code> jumlah pesanan per status</span><span><code>pesanan</code> antrean pesanan terdekat</span><span><code>bayar</code> bukti bayar & DP yang menunggu</span><span><code>order ORD-XXXXXX</code> detail satu pesanan</span><span><code>proses ORD-XXXXXX</code> tandai dikerjakan</span><span><code>selesai ORD-XXXXXX</code> tandai selesai</span><span><code>tolak ORD-XXXXXX</code> tandai ditolak</span><span><code>sudah bayar ORD-XXXXXX</code> pembayaran sah, DP lolos</span><span><code>tolak bayar ORD-XXXXXX</code> bukti bayar tidak sah</span><span><code>kapasitas inti 30</code> ubah kuota harian tim inti</span><span><code>kapasitas tetangga 20</code> ubah kuota perajin tetangga</span></div><small className="policy-note-foot">Bot pelanggan sudah aktif: katalog, slot, pengiriman, alamat, bayar, pesanan dari tombol katalog dan tautan pratinjau desain, serta pembacaan bukti transfer. Pesanan di atas 1.000 unit otomatis berstatus <strong>Menunggu DP</strong> (DP 50–60%) sampai kamu menandai pembayarannya sah.</small></aside></div>;

}

export default function DashboardPage() {
  const router = useRouter();
  const sessionExpiredAlert = useRef(false);
  const profileMenuRef = useRef<HTMLDivElement>(null);
  const [section, setSection] = useState<DashboardSection>("overview");
  const [profileMenuOpen, setProfileMenuOpen] = useState(false);
  const [overview, setOverview] = useState<OverviewData>(emptyOverview);
  const [products, setProducts] = useState<Product[]>([]);
  const [designs, setDesigns] = useState<Design[]>([]);
  const [orders, setOrders] = useState<Order[]>([]);
  const [settings, setSettings] = useState<Record<string, string>>({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const activeLabel = navItems.find((item) => item.id === section)?.label ?? "Ringkasan";
  useEffect(() => {
    if (!profileMenuOpen) return;

    function closeOnPointerDown(event: PointerEvent) {
      if (profileMenuRef.current && event.target instanceof Node && !profileMenuRef.current.contains(event.target)) {
        setProfileMenuOpen(false);
      }
    }

    function closeOnEscape(event: KeyboardEvent) {
      if (event.key === "Escape") setProfileMenuOpen(false);
    }

    document.addEventListener("pointerdown", closeOnPointerDown);
    document.addEventListener("keydown", closeOnEscape);
    return () => {
      document.removeEventListener("pointerdown", closeOnPointerDown);
      document.removeEventListener("keydown", closeOnEscape);
    };
  }, [profileMenuOpen]);

  useEffect(() => {
    const expire = () => {
      if (sessionExpiredAlert.current) return;
      sessionExpiredAlert.current = true;
      void showError("Sesi admin berakhir. Silakan masuk kembali.").then(() => {
        router.replace("/login");
        router.refresh();
      });
    };
    window.addEventListener("darno:session-expired", expire);
    return () => window.removeEventListener("darno:session-expired", expire);
  }, [router]);

  useEffect(() => {
    let active = true;
    async function load() {
      try {
        if (section === "overview") setOverview(await adminApi<OverviewData>("overview"));
        if (section === "studio") {
          const [productResult, designResult] = await Promise.all([adminApi<{ data: Product[] }>("products"), adminApi<Paginator<Design>>("designs")]);
          if (active) { setProducts(productResult.data); setDesigns(designResult.data); }
        }
        if (section === "gallery") setDesigns((await adminApi<Paginator<Design>>("designs")).data);
        if (section === "orders") {
          const [orderResult, productResult] = await Promise.all([adminApi<Paginator<Order>>("orders"), adminApi<{ data: Product[] }>("products")]);
          if (active) { setOrders(orderResult.data); setProducts(productResult.data); }
        }
        if (section === "settings") setSettings((await adminApi<{ data: Record<string, string> }>("settings")).data);
      } catch (reason) {
        if (active) setError(reason instanceof Error ? reason.message : "Data tidak dapat dimuat.");
      } finally {
        if (active) setLoading(false);
      }
    }
    void load();
    return () => { active = false; };
  }, [section, reload]);

  function navigateToSection(nextSection: DashboardSection) {
    setLoading(true);
    setError("");
    setSection(nextSection);
  }

  function reloadCurrentSection() {
    setLoading(true);
    setError("");
    setReload((value) => value + 1);
  }

  async function saveCapacity(id: number, units: number) {
    await adminApi(`capacities/${id}`, { method: "PUT", body: JSON.stringify({ daily_capacity_units: units }) });
    reloadCurrentSection();
  }

  async function saveSettings(nextSettings: Record<string, string>) {
    await adminApi("settings", { method: "PUT", body: JSON.stringify({ settings: nextSettings }) });
    reloadCurrentSection();
  }

  async function logout() {
    const confirmed = await confirmAction({
      title: "Keluar dari dashboard?",
      text: "Sesi admin akan diakhiri dan kamu perlu masuk kembali untuk mengelola bengkel.",
      confirmText: "Ya, keluar",
      danger: true,
    });
    if (!confirmed) return;

    try {
      const response = await fetch("/api/auth/logout", { method: "POST" });
      const result = await response.json().catch(() => null);
      if (!response.ok) throw new Error(result?.message ?? "Sesi belum berhasil diakhiri.");
      void showSuccess("Berhasil keluar", "Sesi admin telah diakhiri.");
      router.replace("/login");
      router.refresh();
    } catch (reason) {
      void showError(reason, "Tidak dapat mengakhiri sesi admin.");
    }
  }

  return <main className="dashboard-shell">
    <aside className="dash-sidebar">
      <Link className="dash-brand" href="/" aria-label="Kembali ke Gerabah Darno"><Image className="dash-brand-logo" src="/logo-putih.png" alt="" aria-hidden="true" width={42} height={42} /><span className="wordmark-name">DARNO<span>GERABAH KASONGAN</span></span></Link>
      <nav className="dash-nav" aria-label="Menu dashboard">{navItems.map((item) => { const Icon = item.icon; return <button aria-current={section === item.id ? "page" : undefined} className={section === item.id ? "active" : ""} key={item.id} onClick={() => navigateToSection(item.id)} type="button"><Icon size={15} strokeWidth={1.8} /><span>{item.label}</span></button>; })}</nav>
      <div className="dash-sidebar-illustration" aria-hidden="true" />
      <div className="dash-sidebar-bottom">
        <div className="profile-menu-wrapper" ref={profileMenuRef}>
          <button
            aria-controls={profileMenuOpen ? "admin-profile-menu" : undefined}
            aria-expanded={profileMenuOpen}
            aria-haspopup="true"
            aria-label="Profil Pak Darno"
            className="dash-operator profile-trigger"
            onClick={() => setProfileMenuOpen((open) => !open)}
            type="button"
          >
            <span className="operator-avatar">PD</span>
            <span><strong>Pak Darno</strong><small>Pemilik bengkel</small></span>
            <ChevronDown className={profileMenuOpen ? "profile-chevron open" : "profile-chevron"} size={14} aria-hidden="true" />
          </button>
          {profileMenuOpen && (
            <div className="profile-dropdown" id="admin-profile-menu">
              <button type="button" onClick={() => { setProfileMenuOpen(false); void logout(); }}>
                <LogOut size={14} aria-hidden="true" />
                Keluar
              </button>
            </div>
          )}
        </div>
      </div>
    </aside>
    <section className="dash-main">
      <header className="dash-topbar"><div className="dash-breadcrumb"><span>Ruang Admin</span><ArrowRight size={12} /><strong>{activeLabel}</strong></div><div className="dash-top-actions"><span className="status-pill"><i /> Bengkel buka</span><Link className="dash-back-link" href="/"><ArrowLeft size={13} /> Lihat landing page</Link></div></header>
      {section === "overview" && <PageHeading section={section} onNewOrder={() => navigateToSection("orders")} />}
      <div className={`dash-content${section === "overview" ? " dash-content-overview" : ""}`}>{section !== "overview" && <PageHeading section={section} onNewOrder={() => navigateToSection("orders")} />}{error && <p className="login-error" role="alert">{error}</p>}{loading && <p className="dash-loading">Memuat data bengkel...</p>}{!loading && !error && section === "overview" && <Overview data={overview} onOpenOrders={() => navigateToSection("orders")} onSaveCapacity={saveCapacity} />}{!loading && !error && section === "studio" && <><Studio products={products} onReload={reloadCurrentSection} /><ProductManager products={products} onReload={reloadCurrentSection} /></>}{!loading && !error && section === "gallery" && <Gallery designs={designs} />}{!loading && !error && section === "orders" && <Orders orders={orders} products={products} onReload={reloadCurrentSection} />}{!loading && !error && section === "settings" && <Settings settings={settings} onSave={saveSettings} />}<div className="dashboard-footnote"><span>GERABAH DARNO · KASONGAN</span><span>Ruang kerja <ArrowDownRight size={11} /></span></div></div>
    </section>
  </main>;
}