"use client";

import type { FormEvent } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { ArrowDownRight, ArrowLeft, ArrowRight, ArrowUpRight, Boxes, Check, CircleHelp, ClipboardList, LayoutDashboard, LogOut, Palette, Save, Settings2, Sparkles } from "lucide-react";
import PotteryViewer from "@/components/pottery-viewer";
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
type Product = { id: number; slug: string; name: string; category: string; price: string | number; height_cm: string | number | null; diameter_cm: string | number | null; est_minutes_per_unit: number; description: string | null; is_active: boolean; design?: { design_code: string; params_json: DesignParams } | null };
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

function designShape(design?: Design | Product["design"]) {
  const shape = design?.params_json?.shape_type;
  if (shape === "kendi") return "silhouette-round";
  if (shape === "mangkuk") return "silhouette-bowl";
  return "silhouette-tall";
}

function PageHeading({ section, onNewOrder }: { section: DashboardSection; onNewOrder: () => void }) {
  const titles: Record<DashboardSection, [string, string]> = {
    overview: ["Selamat pagi, Pak Darno", "Kamis, 4 Desember 2026 · Bengkel Kasongan"],
    studio: ["Studio ide 3D", "Bentuk baru dimulai dari bayangan di kepala."],
    gallery: ["Galeri desain", "Semua bentuk dari studio dan permintaan pelanggan."],
    orders: ["Pesanan & jadwal", "Pantau proses kerja dan rencana selesai."],
    settings: ["Aturan bengkel", "Info yang digunakan pada katalog dan komunikasi pelanggan."],
  };
  return <div className="dash-page-heading"><div><p>{titles[section][1]}</p><h1>{titles[section][0]}</h1></div>{section === "overview" && <button className="button button-dark" type="button" onClick={onNewOrder}><ClipboardList size={14} /> Catat pesanan <ArrowRight size={14} /></button>}</div>;
}

function CapacityRow({ capacity, onSave }: { capacity: Capacity; onSave: (id: number, units: number) => Promise<void> }) {
  const [units, setUnits] = useState(capacity.daily_capacity_units);
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);
  async function save() {
    setSaving(true);
    await onSave(capacity.id, units);
    setSaving(false);
    setSaved(true);
    window.setTimeout(() => setSaved(false), 1600);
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
      <article className="metric-card"><div className="metric-label">Pesanan aktif <ClipboardList size={14} /></div><div className="metric-value">{data.metrics.active_orders.toString().padStart(2, "0")} <small>pesanan</small></div><div className="metric-trend">Dari database bengkel</div></article>
      <article className="metric-card"><div className="metric-label">Unit dalam proses <Boxes size={14} /></div><div className="metric-value">{data.metrics.units_in_progress} <small>unit</small></div><div className="metric-trend">Tim inti & perajin tetangga</div></article>
      <article className="metric-card"><div className="metric-label">Kapasitas hari ini <LayoutDashboard size={14} /></div><div className="metric-value">{utilization}<small>% terpakai</small></div><div className="metric-trend">{usedTotal} dari {capacityTotal} unit</div></article>
      <article className="metric-card"><div className="metric-label">Desain tersimpan <Palette size={14} /></div><div className="metric-value">{data.metrics.saved_designs} <small>desain</small></div><div className="metric-trend">{data.metrics.active_products} produk aktif</div></article>
      <article className="metric-card"><div className="metric-label">Perlu dicek bayar <CircleHelp size={14} /></div><div className="metric-value">{data.metrics.awaiting_payment ?? 0} <small>bukti</small></div><div className="metric-trend">{data.metrics.waiting_dp ?? 0} pesanan menunggu DP</div></article>
    </div>
    <div className="dashboard-columns">
      <section className="dash-panel">
        <div className="dash-panel-heading"><div><h2>Kapasitas produksi</h2><p>Edit kuota harian per tim</p></div><span className="status-pill">{data.capacities.length} kelompok</span></div>
        <div className="capacity-list">{data.capacities.map((capacity) => <CapacityRow key={capacity.id} capacity={capacity} onSave={onSaveCapacity} />)}</div>
        <div className="dash-panel-heading"><div><h2>Pesanan mendatang</h2><p>Jadwal kerja terdekat</p></div><button type="button" onClick={onOpenOrders}>Lihat semua <ArrowRight size={12} /></button></div>
        <div className="order-list">{data.orders.slice(0, 3).map((order) => <OrderRow key={order.id} order={order} />)}</div>
      </section>
      <section className="dash-panel">
        <div className="dash-panel-heading"><div><h2>Antrean pesanan</h2><p>Yang perlu diperhatikan</p></div><span className="status-pill"><i /> {data.orders.length} terjadwal</span></div>
        <div className="order-list">{data.orders.slice(0, 5).map((order) => <OrderRow key={order.id} order={order} />)}</div>
        <div className="dash-panel-heading"><div><h2>Catatan bengkel</h2><p>Pengingat hari ini</p></div><CircleHelp size={15} color="#758279" /></div>
        <div className="order-list"><div className="order-row"><div><strong>Pengiriman tanpa garansi pecah</strong><small>Pastikan pelanggan menerima informasi ini.</small></div><ArrowUpRight size={14} color="#849087" /></div></div>
      </section>
    </div>
  </>;
}

function Studio({ products, onReload }: { products: Product[]; onReload: () => void }) {
  const [provider, setProvider] = useState<"gemini" | "groq">("groq");
  const [shape, setShape] = useState<"vase" | "kendi" | "bowl">("vase");
  const [color, setColor] = useState("#ad563f");
  const [prompt, setPrompt] = useState("");
  const [notice, setNotice] = useState("");
  const [height, setHeight] = useState(42);
  const [diameter, setDiameter] = useState(22);
  const [generated, setGenerated] = useState<Design | null>(null);
  const [busy, setBusy] = useState(false);
  const [productName, setProductName] = useState("");
  const [productPrice, setProductPrice] = useState(0);
  async function previewDesign(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setBusy(true);
    setNotice("");
    try {
      const result = await adminApi<{ data: Design }>("designs/generate", { method: "POST", body: JSON.stringify({ provider, prompt_text: prompt, shape_type: shape === "vase" ? "vas" : shape === "bowl" ? "mangkuk" : "kendi", height_cm: height, diameter_cm: diameter, color_hex: color }) });
      setGenerated(result.data);
      setProductName(result.data.title);
      setProductPrice(Number(result.data.estimated_price));
      setNotice(`Desain ${result.data.design_code} tersimpan.`);
    } catch (reason) {
      setNotice(reason instanceof Error ? reason.message : "Desain belum dapat dibuat.");
    } finally {
      setBusy(false);
    }
  }
  async function publish(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!generated) return;
    setBusy(true);
    try {
      await adminApi(`designs/${generated.design_code}/publish`, { method: "POST", body: JSON.stringify({ name: productName, price: productPrice, category: "Gerabah custom" }) });
      setNotice("Desain diterbitkan sebagai produk katalog.");
      onReload();
    } catch (reason) {
      setNotice(reason instanceof Error ? reason.message : "Produk belum dapat diterbitkan.");
    } finally {
      setBusy(false);
    }
  }
  return <div className="studio-layout">
    <section className="studio-viewer"><div className="studio-viewer-head"><span>{generated ? `DESAIN ${generated.design_code}` : "PRATINJAU 3D · PUTAR UNTUK MELIHAT"}</span><span>01 / 01</span></div><PotteryViewer className="studio-viewer-canvas" shape={shape} color={color} parameters={generated?.params_json} /></section>
    <section className="studio-form">
      <form className="studio-generate-form" onSubmit={previewDesign}>
      <h2>Rancang bentuk</h2>
      <div className="form-field"><label htmlFor="design-prompt">Catatan desain</label><textarea id="design-prompt" required minLength={8} value={prompt} onChange={(event) => setPrompt(event.target.value)} placeholder="Contoh: vas tinggi dengan bahu membulat..." /></div>
      <div className="form-field"><label htmlFor="studio-provider">Mesin desain AI</label><select id="studio-provider" value={provider} onChange={(event) => setProvider(event.target.value as typeof provider)}><option value="groq">Groq · Qwen 3.8 27B</option><option value="gemini">Gemini · Flash Lite</option></select></div>
      <div className="form-field"><label htmlFor="design-shape">Siluet</label><select id="design-shape" value={shape} onChange={(event) => setShape(event.target.value as typeof shape)}><option value="vase">Vas ramping</option><option value="kendi">Kendi bulat</option><option value="bowl">Mangkuk lebar</option></select></div>
      <div className="form-split"><div className="form-field"><label htmlFor="design-height">Tinggi · {height} cm</label><input id="design-height" type="range" min="10" max="100" value={height} onChange={(event) => setHeight(Number(event.target.value))} /></div><div className="form-field"><label htmlFor="design-diameter">Diameter · {diameter} cm</label><input id="design-diameter" type="range" min="8" max="60" value={diameter} onChange={(event) => setDiameter(Number(event.target.value))} /></div></div>
      <div className="form-field"><label htmlFor="design-color">Warna tanah</label><div className="color-control"><input id="design-color" type="color" value={color} onChange={(event) => setColor(event.target.value)} /><span>{color.toUpperCase()}</span></div></div>
      <button className="button button-dark" type="submit" disabled={busy}><Sparkles size={14} /> {busy ? "AI sedang merancang..." : `Generate dengan ${provider === "groq" ? "Qwen 3.8" : "Gemini Flash Lite"}`} <ArrowRight size={14} /></button><p className="form-notice" aria-live="polite">{notice}</p>
      </form>
      {generated && <form className="publish-form" onSubmit={publish}><h3>Terbitkan ke katalog</h3><div className="form-field"><label htmlFor="publish-name">Nama produk</label><input id="publish-name" value={productName} onChange={(event) => setProductName(event.target.value)} required /></div><div className="form-field"><label htmlFor="publish-price">Harga dasar (Rp)</label><input id="publish-price" type="number" min="0" value={productPrice} onChange={(event) => setProductPrice(Number(event.target.value))} required /></div><button type="submit" disabled={busy}>Terbitkan produk <ArrowUpRight size={13} /></button></form>}
      <div className="studio-saved-designs"><strong>Produk katalog</strong>{products.slice(0, 4).map((product) => <span key={product.id}>{product.name}<small>Rp {Number(product.price).toLocaleString("id-ID")}</small></span>)}</div>
    </section>
  </div>;
}

function Gallery({ designs }: { designs: Design[] }) {
  return <div className="gallery-grid">{designs.map((design) => <article className="gallery-item" key={design.id}><div className={`gallery-swatch ${designShape(design)}`}><PotteryViewer className="gallery-model" parameters={design.params_json} /></div><h3>{design.title}</h3><p>{design.source} · {design.design_code}</p><Link href={`/preview/${design.design_code}`}>Buka desain <ArrowUpRight size={12} /></Link></article>)}</div>;
}

function NewOrderForm({ products, onCreated }: { products: Product[]; onCreated: () => void }) {
  const [customer, setCustomer] = useState("");
  const [phone, setPhone] = useState("");
  const [productId, setProductId] = useState("");
  const [quantity, setQuantity] = useState(1);
  const [core, setCore] = useState(1);
  const [neighbors, setNeighbors] = useState(0);
  const [message, setMessage] = useState("");
  async function createOrder(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    try {
      await adminApi("orders", { method: "POST", body: JSON.stringify({ customer_name: customer, customer_phone: phone, product_id: Number(productId), quantity, core_team_units: core, neighbor_units: neighbors }) });
      setMessage("Pesanan tersimpan.");
      setCustomer("");
      setPhone("");
      onCreated();
    } catch (reason) {
      setMessage(reason instanceof Error ? reason.message : "Pesanan belum tersimpan.");
    }
  }
  return <details className="new-order-details"><summary>Catat pesanan manual</summary><form className="new-order-form" onSubmit={createOrder}><div className="form-field"><label htmlFor="order-customer">Nama pelanggan</label><input id="order-customer" required value={customer} onChange={(event) => setCustomer(event.target.value)} /></div><div className="form-field"><label htmlFor="order-phone">Nomor telepon</label><input id="order-phone" value={phone} onChange={(event) => setPhone(event.target.value)} /></div><div className="form-field"><label htmlFor="order-product">Produk</label><select id="order-product" required value={productId} onChange={(event) => setProductId(event.target.value)}><option value="">Pilih produk</option>{products.filter((product) => product.is_active).map((product) => <option value={product.id} key={product.id}>{product.name}</option>)}</select></div><div className="form-field"><label htmlFor="order-quantity">Jumlah unit</label><input id="order-quantity" type="number" min="1" value={quantity} onChange={(event) => { const next = Number(event.target.value); setQuantity(next); setCore(next - neighbors); }} /></div><div className="form-split"><div className="form-field"><label htmlFor="order-core">Tim inti</label><input id="order-core" type="number" min="0" value={core} onChange={(event) => { const next = Number(event.target.value); setCore(next); setNeighbors(quantity - next); }} /></div><div className="form-field"><label htmlFor="order-neighbors">Tetangga</label><input id="order-neighbors" type="number" min="0" value={neighbors} onChange={(event) => { const next = Number(event.target.value); setNeighbors(next); setCore(quantity - next); }} /></div></div><button className="button button-dark" type="submit">Simpan pesanan <ArrowRight size={13} /></button><p className="form-notice" aria-live="polite">{message}</p></form></details>;
}

function Orders({ orders, products, onReload }: { orders: Order[]; products: Product[]; onReload: () => void }) {
  async function updateOrder(id: number, payload: Record<string, unknown>) {
    await adminApi(`orders/${id}`, { method: "PATCH", body: JSON.stringify(payload) });
    onReload();
  }
  return <><NewOrderForm products={products} onCreated={onReload} /><section className="dash-panel"><div className="dash-panel-heading"><div><h2>Daftar pesanan</h2><p>Jadwal, alokasi, pembayaran, dan status tersimpan</p></div><span className="status-pill"><i /> {orders.length} pesanan</span></div><div className="table-wrap"><table className="data-table"><thead><tr><th>Kode & pelanggan</th><th>Pesanan</th><th>Jadwal selesai</th><th>Alokasi</th><th>Pembayaran</th><th>Status</th></tr></thead><tbody>{orders.map((order) => <tr key={order.id}><td><strong>{order.order_code}</strong><small>{order.customer_name}</small>{order.customer_phone && <small>{order.customer_phone}</small>}</td><td>{order.product?.name ?? order.design?.title ?? "Desain custom"} · {order.quantity} unit</td><td>{order.estimated_finish_date ?? "Belum diatur"}</td><td>{order.core_team_units} inti · {order.neighbor_units} tetangga</td><td><div className="payment-cell"><span className={`payment-badge ${order.payment_status}`}>{paymentLabel(order.payment_status)}</span>{order.requires_dp && <small>Wajib DP {order.dp_percent ?? 50}% · {rupiah(order.dp_amount)} dari {rupiah(order.total_price)}</small>}{order.payment_note && <small className="payment-note">{order.payment_note}</small>}{order.payment_proof_url && <a href={order.payment_proof_url} target="_blank" rel="noreferrer">Lihat bukti <ArrowUpRight size={11} /></a>}<select className="status-select payment-select" value={order.payment_status} aria-label={`Pembayaran ${order.order_code}`} onChange={(event) => void updateOrder(order.id, { payment_status: event.target.value })}><option value="unpaid">Belum bayar</option><option value="awaiting_verification">Perlu dicek</option><option value="paid">Sudah bayar</option><option value="rejected">Bukti ditolak</option></select></div></td><td><select className="status-select" value={order.status} aria-label={`Status ${order.order_code}`} onChange={(event) => void updateOrder(order.id, { status: event.target.value })}><option value="pending">Menunggu</option><option value="menunggu_dp">Menunggu DP</option><option value="in_progress">Diproses</option><option value="completed">Selesai</option><option value="rejected">Ditolak</option></select></td></tr>)}</tbody></table></div></section></>;
}

function ProductRow({ product, onSave }: { product: Product; onSave: (product: Product, values: { name: string; price: number; is_active: boolean }) => Promise<void> }) {
  const [name, setName] = useState(product.name);
  const [price, setPrice] = useState(Number(product.price));
  const [active, setActive] = useState(product.is_active);
  return <tr><td><input className="table-edit-input" value={name} onChange={(event) => setName(event.target.value)} aria-label={`Nama ${product.name}`} /></td><td><input className="table-edit-input price" type="number" min="0" value={price} onChange={(event) => setPrice(Number(event.target.value))} aria-label={`Harga ${product.name}`} /></td><td>{product.design?.design_code ?? "Manual"}</td><td><label className="toggle-label"><input type="checkbox" checked={active} onChange={(event) => setActive(event.target.checked)} /> Tayang</label></td><td><button className="table-save" type="button" onClick={() => void onSave(product, { name, price, is_active: active })}><Save size={12} /> Simpan</button></td></tr>;
}

function ProductManager({ products, onReload }: { products: Product[]; onReload: () => void }) {
  async function save(product: Product, values: { name: string; price: number; is_active: boolean }) {
    await adminApi(`products/${product.id}`, { method: "PUT", body: JSON.stringify({ ...product, ...values }) });
    onReload();
  }
  return <section className="dash-panel studio-products"><div className="dash-panel-heading"><div><h2>Produk katalog</h2><p>Ubah harga, nama, dan status tayang</p></div><span className="status-pill">{products.length} produk</span></div><div className="table-wrap"><table className="data-table"><thead><tr><th>Nama produk</th><th>Harga (Rp)</th><th>Desain</th><th>Status</th><th>Aksi</th></tr></thead><tbody>{products.map((product) => <ProductRow key={product.id} product={product} onSave={save} />)}</tbody></table></div></section>;
}

function Settings({ settings, onSave }: { settings: Record<string, string>; onSave: (settings: Record<string, string>) => Promise<void> }) {
  const [form, setForm] = useState(settings);
  const [saved, setSaved] = useState("");
  function change(key: string, value: string) { setForm((previous) => ({ ...previous, [key]: value })); setSaved(""); }
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    await onSave(form);
    setSaved("Perubahan tersimpan ke database.");
  }
  return <div className="settings-layout"><form className="settings-form" onSubmit={submit}><h2>Informasi bengkel</h2><div className="form-field"><label htmlFor="shop-whatsapp">Nomor WhatsApp internasional</label><input id="shop-whatsapp" value={form.wa_bot_number ?? ""} onChange={(event) => change("wa_bot_number", event.target.value)} /></div><div className="form-field"><label htmlFor="shop-admin">Nomor WhatsApp Pak Darno (perintah bot)</label><input id="shop-admin" placeholder="628xxxxxxxxxx" value={form.admin_wa_number ?? ""} onChange={(event) => change("admin_wa_number", event.target.value)} /></div><div className="form-field"><label htmlFor="shop-policy">Kebijakan pengiriman</label><textarea id="shop-policy" value={form.shipping_warranty_policy ?? ""} onChange={(event) => change("shipping_warranty_policy", event.target.value)} /></div><div className="form-field"><label htmlFor="shop-dp">Kebijakan uang muka</label><textarea id="shop-dp" value={form.dp_policy ?? ""} onChange={(event) => change("dp_policy", event.target.value)} /></div><div className="form-field"><label htmlFor="shop-address">Alamat bengkel</label><input id="shop-address" value={form.workshop_address ?? ""} onChange={(event) => change("workshop_address", event.target.value)} /></div><button className="button button-dark" type="submit">Simpan perubahan <ArrowRight size={14} /></button><p className="form-notice" aria-live="polite">{saved}</p></form><aside className="policy-note"><strong>Perintah WhatsApp Pak Darno</strong>Kirim dari nomor yang terdaftar di kolom atas:<div className="command-list"><span><code>prioritas</code> briefing: apa yang harus dikerjakan hari ini</span><span><code>rekap</code> jumlah pesanan per status</span><span><code>pesanan</code> antrean pesanan terdekat</span><span><code>slot</code> kapasitas dan sisa slot</span><span><code>bayar</code> bukti bayar & DP yang menunggu</span><span><code>order ORD-XXXXXX</code> detail satu pesanan</span><span><code>proses ORD-XXXXXX</code> tandai dikerjakan</span><span><code>selesai ORD-XXXXXX</code> tandai selesai — pembeli otomatis dikabari</span><span><code>tolak ORD-XXXXXX</code> tandai ditolak — pembeli otomatis dikabari</span><span><code>sudah bayar ORD-XXXXXX</code> pembayaran sah, DP lolos</span><span><code>tolak bayar ORD-XXXXXX</code> bukti bayar tidak sah</span><span><code>kapasitas inti 30</code> ubah kuota harian tim inti</span><span><code>kapasitas tetangga 20</code> ubah kuota perajin tetangga</span></div><small className="policy-note-foot">Bisa juga ditulis bebas: <code>kabari pembeli ORD-XXXXXX bahwa pesanan sudah siap diambil</code> — bot akan mengirim pesan itu ke pembeli atas nama bengkel.<br /><br />Saat pesanan ditandai <strong>Selesai</strong> atau <strong>Ditolak</strong> (dari dashboard maupun chat), pembeli otomatis menerima pesan WhatsApp. Pesan hanya dikirim sekali per perubahan status.</small></aside></div>;
}

export default function DashboardPage() {
  const router = useRouter();
  const [section, setSection] = useState<DashboardSection>("overview");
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
    const expire = () => router.replace("/login");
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
    await fetch("/api/auth/logout", { method: "POST" });
    router.replace("/login");
    router.refresh();
  }

  return <main className="dashboard-shell">
    <aside className="dash-sidebar">
      <Link className="dash-brand" href="/" aria-label="Kembali ke Gerabah Darno"><span className="wordmark-mark">D</span><span className="wordmark-name">DARNO<span>STUDIO KASONGAN</span></span></Link>
      <p className="dash-shop-label">Ruang kerja</p>
      <nav className="dash-nav" aria-label="Menu dashboard">{navItems.map((item) => { const Icon = item.icon; return <button aria-current={section === item.id ? "page" : undefined} className={section === item.id ? "active" : ""} key={item.id} onClick={() => navigateToSection(item.id)} type="button"><Icon size={15} strokeWidth={1.8} /><span>{item.label}</span></button>; })}</nav>
      <div className="dash-sidebar-bottom"><div className="dash-operator"><span className="operator-avatar">D</span><span><strong>Pak Darno</strong><small>Pemilik bengkel</small></span></div></div>
    </aside>
    <section className="dash-main">
      <header className="dash-topbar"><div className="dash-breadcrumb"><span>Darno Studio</span><ArrowRight size={12} /><strong>{activeLabel}</strong></div><div className="dash-top-actions"><span className="status-pill"><i /> Bengkel buka</span><Link className="dash-back-link" href="/"><ArrowLeft size={13} /> Lihat landing page</Link><button className="logout-button" type="button" onClick={() => void logout()} aria-label="Keluar"><LogOut size={14} /></button></div></header>
      <div className="dash-content"><PageHeading section={section} onNewOrder={() => navigateToSection("orders")} />{error && <p className="login-error" role="alert">{error}</p>}{loading && <p className="dash-loading">Memuat data bengkel...</p>}{!loading && !error && section === "overview" && <Overview data={overview} onOpenOrders={() => navigateToSection("orders")} onSaveCapacity={saveCapacity} />}{!loading && !error && section === "studio" && <><Studio products={products} onReload={reloadCurrentSection} /><ProductManager products={products} onReload={reloadCurrentSection} /></>}{!loading && !error && section === "gallery" && <Gallery designs={designs} />}{!loading && !error && section === "orders" && <Orders orders={orders} products={products} onReload={reloadCurrentSection} />}{!loading && !error && section === "settings" && <Settings settings={settings} onSave={saveSettings} />}<div className="dashboard-footnote"><span>GERABAH DARNO · KASONGAN</span><span>Ruang kerja <ArrowDownRight size={11} /></span></div></div>
    </section>
  </main>;
}