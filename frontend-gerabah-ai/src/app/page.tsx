"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { ArrowDownRight, ArrowRight, ArrowUpRight, LockKeyhole, PackageCheck, Sparkles } from "lucide-react";
import PotteryViewer from "@/components/pottery-viewer";

type CatalogProduct = {
  id: number | string;
  slug?: string;
  name: string;
  category: string;
  price: string | number;
  design_3d_id?: number | null;
  design?: { design_code?: string; params_json?: { color_hex?: string; shape_type?: string } } | null;
};

const starterProducts: CatalogProduct[] = [
  { id: "GD-014", slug: "vas-lembah", name: "Vas Lembah", category: "Vas bunga · Edisi tanah", price: 285000, design: { design_code: "GD-014", params_json: { color_hex: "#b85d43", shape_type: "vas" } } },
  { id: "GD-021", slug: "kendi-sela", name: "Kendi Sela", category: "Kendi air · Putar tangan", price: 195000, design: { design_code: "GD-021", params_json: { color_hex: "#648b79", shape_type: "kendi" } } },
  { id: "GD-033", slug: "mangkuk-rona", name: "Mangkuk Rona", category: "Mangkuk saji · Glasir satin", price: 145000, design: { design_code: "GD-033", params_json: { color_hex: "#d2a64e", shape_type: "mangkuk" } } },
];

function whatsappLink(productName: string, phone: string, product?: CatalogProduct, quantity = 1) {
  const productDetails = product?.slug
    ? `\nSlug produk: ${product.slug}\nHarga katalog: Rp ${Number(product.price).toLocaleString("id-ID")}`
    : "";
  const quantityLine = quantity > 1 ? `\nJumlah: ${quantity}` : "";
  const message = `Halo, saya ingin membeli ${productName} dari Gerabah Darno.${productDetails}${quantityLine}`;
  return `https://wa.me/${phone}?text=${encodeURIComponent(message)}`;
}

function whatsappCommand(command: string, phone: string) {
  return `https://wa.me/${phone}?text=${encodeURIComponent(command)}`;
}

const quickChats = [
  { label: "Katalog & harga", command: "katalog" },
  { label: "Sisa slot hari ini", command: "slot" },
  { label: "Kebijakan pengiriman", command: "pengiriman" },
  { label: "Alamat bengkel", command: "alamat" },
] as const;

function shapeClass(shape?: string) {
  if (shape === "kendi") return "silhouette-round";
  if (shape === "mangkuk") return "silhouette-bowl";
  return "silhouette-tall";
}

export default function Home() {
  const [products, setProducts] = useState(starterProducts);
  const [quantities, setQuantities] = useState<Record<string, number>>({});
  const [whatsappNumber, setWhatsappNumber] = useState(process.env.NEXT_PUBLIC_WHATSAPP_NUMBER ?? "");
  const [shippingPolicy, setShippingPolicy] = useState("Tanpa garansi pecah selama pengiriman.");
  const displayWhatsappNumber = whatsappNumber.startsWith("62")
    ? `0${whatsappNumber.slice(2, 5)} ${whatsappNumber.slice(5, 9)} ${whatsappNumber.slice(9)}`
    : whatsappNumber;

  function quantityOf(product: CatalogProduct) {
    return quantities[String(product.id)] ?? 1;
  }

  function changeQuantity(product: CatalogProduct, delta: number) {
    setQuantities((current) => ({
      ...current,
      [String(product.id)]: Math.max(1, Math.min(200, (current[String(product.id)] ?? 1) + delta)),
    }));
  }

  useEffect(() => {
    fetch("/api/public/catalog", { cache: "no-store" })
      .then(async (response) => {
        if (!response.ok) return;
        const result = await response.json();
        if (Array.isArray(result.data)) setProducts(result.data);
        if (result.settings?.wa_bot_number) setWhatsappNumber(result.settings.wa_bot_number);
        if (result.settings?.shipping_warranty_policy) setShippingPolicy(result.settings.shipping_warranty_policy);
      })
      .catch(() => undefined);
  }, []);

  return (
    <main className="storefront">
      <div className="announcement-bar">
        <span>Kasongan, Bantul</span>
        <span className="announcement-center">Dibentuk perlahan, dipakai bertahun-tahun</span>
        <a href={whatsappLink("koleksi gerabah", whatsappNumber)}>Hubungi bengkel <ArrowUpRight size={13} /></a>
      </div>
      <header className="site-header">
        <Link className="wordmark" href="/" aria-label="Gerabah Darno, beranda">
          <span className="wordmark-mark">D</span><span className="wordmark-name">DARNO<span>GERABAH KASONGAN</span></span>
        </Link>
        <nav className="public-nav" aria-label="Navigasi utama"><a href="#koleksi">Koleksi</a><a href="#cerita">Cerita bengkel</a><Link href="/custom">Rancang gerabah</Link></nav>
        <Link className="header-cta" href="/custom">Buat desain <Sparkles size={14} /></Link>
      </header>

      <section className="hero-band">
        <div className="hero-copy">
          <div className="eyebrow"><span className="eyebrow-dot" /> Tanah, tangan, dan waktu</div>
          <h1>Bentuk yang<br />tinggal <em>lebih lama.</em></h1>
          <p className="hero-description">Gerabah dibuat satu per satu di Kasongan. Ada tekstur yang tak pernah benar-benar sama, dan justru itu yang membuatnya terasa dekat.</p>
          <div className="hero-actions"><a className="button button-dark" href="#koleksi">Jelajahi koleksi <ArrowRight size={16} /></a><a className="text-link" href="#cerita">Kenali bengkel <ArrowDownRight size={16} /></a></div>
          <div className="hero-note"><span>01 / 03</span><span>Putar untuk melihat bentuk</span></div>
        </div>
        <div className="hero-art" aria-label="Visualisasi 3D vas gerabah">
          <div className="hero-art-topline"><span>Karya studio</span><span>01 — Vas Lembah</span></div>
          <PotteryViewer shape="vase" color="#a94f39" className="hero-viewer" />
          <div className="hero-art-caption"><span>Terakota lokal</span><span>01 / 12</span></div>
          <span className="hero-seal">Dibuat<br />di Kasongan</span>
        </div>
        <div className="hero-index">YOGYAKARTA · INDONESIA</div>
      </section>

      <section className="intro-strip" id="cerita">
        <p className="intro-label">Bengkel Pak Darno<br />Sejak 1998</p>
        <p className="intro-copy">Kami percaya benda sehari-hari layak dibuat dengan perhatian. Dari tanah pilihan, dibentuk tangan, lalu dibakar dengan sabar.</p>
        <a className="circle-link" href="#pesan" aria-label="Lanjut ke informasi pemesanan"><ArrowDownRight size={19} /></a>
      </section>

      <section className="shipping-policy"><span className="shipping-icon"><PackageCheck size={18} /></span><div><p>Perhatian pengiriman</p><strong>{shippingPolicy}</strong></div><span className="shipping-location">Bengkel Kasongan · Yogyakarta</span></section>

      <section className="chat-helper" id="tanya">
        <div className="chat-helper-copy">
          <p className="eyebrow">Tanya cepat lewat WhatsApp</p>
          <strong>Bot bengkel menjawab dari data katalog dan jadwal produksi yang sama dengan dashboard Pak Darno.</strong>
        </div>
        <div className="chat-helper-actions">
          {quickChats.map((chat) => (
            <a key={chat.command} href={whatsappCommand(chat.command, whatsappNumber)}>
              {chat.label} <ArrowUpRight size={13} />
            </a>
          ))}
        </div>
      </section>

      <section className="catalog-section" id="koleksi">
        <div className="section-heading"><div><p className="eyebrow">Pilihan bengkel</p><h2>Benda dengan <em>watak.</em></h2></div><a className="text-link catalog-all" href={whatsappLink("katalog Gerabah Darno", whatsappNumber)}>Tanya semua koleksi <ArrowUpRight size={15} /></a></div>
        <div className="product-grid">
          {products.map((product, index) => {
            const quantity = quantityOf(product);
            return (
            <article className="product-item" key={product.id}>
              <a className={`product-visual ${shapeClass(product.design?.params_json?.shape_type)}`} href={whatsappLink(product.name, whatsappNumber, product, quantity)} aria-label={`Tanya ${product.name} melalui WhatsApp`}>
                <span className="product-number">{product.design?.design_code ?? product.slug}</span>
                <span className="product-pot" style={{ "--pot-color": product.design?.params_json?.color_hex ?? "#ad563f" } as React.CSSProperties} />
                <span className="product-view-label">Lihat karya <ArrowUpRight size={14} /></span>
              </a>
              <div className="product-meta"><div><p>{product.category}</p><h3>{product.name}</h3></div><span className="product-price">Rp {Number(product.price).toLocaleString("id-ID")}</span></div>
              <div className="product-quantity">
                <span>Jumlah</span>
                <div className="quantity-control">
                  <button type="button" onClick={() => changeQuantity(product, -1)} disabled={quantity <= 1} aria-label={`Kurangi jumlah ${product.name}`}>−</button>
                  <strong aria-live="polite">{quantity}</strong>
                  <button type="button" onClick={() => changeQuantity(product, 1)} aria-label={`Tambah jumlah ${product.name}`}>+</button>
                </div>
                <small>{quantity > 1 ? `${quantity} unit · bot membagi jadwal tim` : "1 unit"}</small>
              </div>
              <a className="product-order" href={whatsappLink(product.name, whatsappNumber, product, quantity)}>Pesan via WhatsApp <ArrowUpRight size={14} /></a>
              <span className="product-index">0{index + 1}</span>
            </article>
            );
          })}
        </div>
      </section>

      <section className="custom-band" id="pesan">
        <div className="custom-orbit" aria-hidden="true"><span /><span /><span /></div>
        <div className="custom-copy"><p className="eyebrow">Bentuk dari imajinasi</p><h2>Punya bentuk<br />yang <em>ingin diwujudkan?</em></h2><p>Mulai dari sketsa di kepala. Atur tinggi, siluet, dan warna, lalu biarkan AI menerjemahkannya menjadi pratinjau 3D untuk dibagikan ke bengkel.</p><Link className="button button-light" href="/custom">Mulai desain custom <ArrowRight size={16} /></Link></div>
        <div className="custom-stats"><div><strong>01</strong><span>Rancang bentuk</span></div><div><strong>02</strong><span>Lihat dari segala sisi</span></div><div><strong>03</strong><span>Diskusikan dengan bengkel</span></div></div>
      </section>

      <footer className="site-footer">
        <Link className="wordmark wordmark-footer" href="/"><span className="wordmark-mark">D</span><span className="wordmark-name">DARNO<span>GERABAH KASONGAN</span></span></Link>
        <p>Tanah Kasongan, dibentuk dengan tangan.</p>
        <Link className="admin-login-link" href="/login"><LockKeyhole size={13} /> Area Pak Darno</Link>
        <a href={whatsappLink("Gerabah Darno", whatsappNumber)}>{displayWhatsappNumber} <ArrowUpRight size={14} /></a>
      </footer>
    </main>
  );
}
