"use client";

import Link from "next/link";
import Image from "next/image";
import { useEffect, useRef, useState } from "react";
import { ArrowRight, ArrowUpRight, ChevronLeft, ChevronRight, LockKeyhole, PackageCheck } from "lucide-react";
import StorefrontHeader from "@/components/storefront-header";

type CatalogProduct = {
  id: number | string;
  slug?: string;
  name: string;
  category: string;
  price: string | number | null;
  image_url?: string | null;
  design_3d_id?: number | null;
  design?: { design_code?: string; params_json?: { color_hex?: string; shape_type?: string } } | null;
};

const starterProducts: CatalogProduct[] = [
  { id: "pot-tabung-membulat", slug: "pot-tabung-membulat", name: "Pot Tabung Membulat", category: "Pot gerabah", price: null, image_url: "/products/01_pot_tabung_membulat.png" },
  { id: "pot-bibir-bergelombang", slug: "pot-bibir-bergelombang", name: "Pot Bibir Bergelombang", category: "Pot gerabah", price: null, image_url: "/products/02_pot_bibir_bergelombang.png" },
  { id: "pot-tabung-lurus", slug: "pot-tabung-lurus", name: "Pot Tabung Lurus", category: "Pot gerabah", price: null, image_url: "/products/03_pot_tabung_lurus.png" },
  { id: "pot-tabung-sederhana", slug: "pot-tabung-sederhana", name: "Pot Tabung Sederhana", category: "Pot gerabah", price: null, image_url: "/products/04_pot_tabung_sederhana.png" },
  { id: "pot-bulat-bibir-gulung", slug: "pot-bulat-bibir-gulung", name: "Pot Bulat Bibir Gulung", category: "Pot gerabah", price: null, image_url: "/products/05_pot_bulat_bibir_gulung.png" },
  { id: "pot-gembung-bibir-lebar", slug: "pot-gembung-bibir-lebar", name: "Pot Gembung Bibir Lebar", category: "Pot gerabah", price: null, image_url: "/products/06_pot_gembung_bibir_lebar.png" },
];

function whatsappLink(productName: string, phone: string, product?: CatalogProduct) {
  const price = product?.price != null && Number(product.price) > 0
    ? `Harga katalog: Rp ${Number(product.price).toLocaleString("id-ID")}`
    : "Harga katalog: konfirmasi ke bengkel";
  const productDetails = product?.slug
    ? `\nSlug produk: ${product.slug}\n${price}`
    : "";
  const message = `Halo, saya ingin membeli ${productName} dari Gerabah Darno.${productDetails}`;
  return `https://wa.me/${phone}?text=${encodeURIComponent(message)}`;
}

function displayPrice(price: CatalogProduct["price"]) {
  return price != null && Number(price) > 0
    ? `Rp ${Number(price).toLocaleString("id-ID")}`
    : "Tanya harga";
}

export default function Home() {
  const productGridRef = useRef<HTMLDivElement>(null);
  const [products, setProducts] = useState(starterProducts);
  const [whatsappNumber, setWhatsappNumber] = useState(process.env.NEXT_PUBLIC_WHATSAPP_NUMBER ?? "");
  const [shippingPolicy, setShippingPolicy] = useState("Tanpa garansi pecah selama pengiriman.");
  const [catalogUnavailable, setCatalogUnavailable] = useState(false);
  const displayWhatsappNumber = whatsappNumber.startsWith("62")
    ? `0${whatsappNumber.slice(2, 5)} ${whatsappNumber.slice(5, 9)} ${whatsappNumber.slice(9)}`
    : whatsappNumber;

  function scrollCatalog(direction: -1 | 1) {
    const grid = productGridRef.current;
    if (!grid) return;
    grid.scrollBy({ left: direction * grid.clientWidth * 0.8, behavior: "smooth" });
  }

  useEffect(() => {
    fetch("/api/public/catalog", { cache: "no-store" })
      .then(async (response) => {
        if (!response.ok) throw new Error("Katalog belum tersedia.");
        const result = await response.json();
        if (!Array.isArray(result.data)) throw new Error("Format katalog tidak valid.");
        setProducts(result.data);
        if (result.settings?.wa_bot_number) setWhatsappNumber(result.settings.wa_bot_number);
        if (result.settings?.shipping_warranty_policy) setShippingPolicy(result.settings.shipping_warranty_policy);
      })
      .catch(() => setCatalogUnavailable(true));
  }, []);

  return (
    <main className="storefront">
      <StorefrontHeader isHome whatsappNumber={whatsappNumber} />

      <section className="hero-band">
        <div className="hero-copy">
          <div className="eyebrow"><span className="eyebrow-dot" /> Tanah, tangan, dan waktu</div>
          <h1>Bentuk yang<br />tinggal <em>lebih lama.</em></h1>
          <p className="hero-description">Gerabah dibuat satu per satu di Kasongan. Ada tekstur yang tak pernah benar-benar sama, dan justru itu yang membuatnya terasa dekat.</p>
          <div className="hero-actions"><a className="button button-dark" href="#koleksi">Jelajahi koleksi <ArrowRight size={16} /></a><Link className="text-link" href="/cerita">Kenali bengkel <ArrowUpRight size={16} /></Link></div>
          <div className="hero-note"><span>01 / 03</span><span>Putar untuk melihat bentuk</span></div>
        </div>
        <div className="hero-art">
          <div className="hero-art-topline"><span>Karya bengkel</span><span>06 — Pot Gembung</span></div>
          <div className="hero-photo-frame">
            <Image
              className="hero-photo"
              src="/products/06_pot_gembung_bibir_lebar.png"
              alt="Pot gerabah gembung dengan bibir lebar"
              fill
              priority
              sizes="(max-width: 760px) 100vw, 48vw"
            />
          </div>
          <div className="hero-art-caption"><span>Gerabah Kasongan</span><span>Koleksi bengkel</span></div>
          <span className="hero-seal">Dibuat<br />di Kasongan</span>
        </div>
        <div className="hero-index">YOGYAKARTA · INDONESIA</div>
      </section>

      <section className="intro-strip">
        <div className="intro-origin">
          <p className="intro-label">Bengkel Pak Darno · Kasongan</p>
          <strong className="intro-year">1998</strong>
          <span className="intro-origin-caption">Berawal dari tanah pilihan</span>
        </div>
        <div className="intro-message">
          <p className="intro-copy">Benda sehari-hari terasa lebih dekat saat dibuat dengan perhatian. Dari tanah pilihan, dibentuk tangan, lalu dibakar dengan sabar.</p>
          <div className="intro-values" aria-label="Proses pembuatan gerabah">
            <span>Tanah pilihan</span>
            <span>Dibentuk tangan</span>
            <span>Dibakar sabar</span>
          </div>
        </div>
        <Link className="circle-link" href="/cerita" aria-label="Baca cerita bengkel Pak Darno"><ArrowUpRight size={19} /></Link>
      </section>

      <section className="shipping-policy"><span className="shipping-icon"><PackageCheck size={18} /></span><div><p>Perhatian pengiriman</p><strong>{shippingPolicy}</strong></div><span className="shipping-location">Bengkel Kasongan · Yogyakarta</span></section>

      <section className="catalog-section" id="koleksi">
        <div className="section-heading">
          <div><p className="eyebrow">Pilihan bengkel</p><h2>Benda dengan <em>watak.</em></h2></div>
          <div className="catalog-actions">
            <a className="text-link catalog-all" href={whatsappLink("katalog Gerabah Darno", whatsappNumber)}>Tanya semua koleksi <ArrowUpRight size={15} /></a>
            <div className="catalog-controls" aria-label="Kontrol katalog">
              <button type="button" aria-label="Geser katalog ke kiri" onClick={() => scrollCatalog(-1)}><ChevronLeft size={17} /></button>
              <button type="button" aria-label="Geser katalog ke kanan" onClick={() => scrollCatalog(1)}><ChevronRight size={17} /></button>
            </div>
          </div>
        </div>
        {catalogUnavailable && <p className="catalog-fallback-note" role="status">Menampilkan foto katalog yang tersedia. Konfirmasi harga dan ketersediaan kepada bengkel melalui WhatsApp.</p>}
        <div className="product-grid" ref={productGridRef} role="region" aria-label="Koleksi produk" tabIndex={0}>
          {products.map((product, index) => (
            <article className="product-item" key={product.id}>
              <a className="product-visual" href={whatsappLink(product.name, whatsappNumber, product)} aria-label={`Tanya ${product.name} melalui WhatsApp`}>
                {product.image_url ? (
                  <Image className="product-photo" src={product.image_url} alt={product.name} fill sizes="(max-width: 760px) 100vw, 32vw" />
                ) : (
                  <span className="product-photo-placeholder">Foto produk belum tersedia</span>
                )}
                <span className="product-number">{String(index + 1).padStart(2, "0")}</span>
                <span className="product-view-label">Lihat karya <ArrowUpRight size={14} /></span>
              </a>
              <div className="product-meta"><div><p>{product.category}</p><h3>{product.name}</h3></div><span className="product-price">{displayPrice(product.price)}</span></div>
              <a className="product-order" href={whatsappLink(product.name, whatsappNumber, product)}>Pesan via WhatsApp <ArrowUpRight size={14} /></a>
            </article>
          ))}
        </div>
      </section>

      <section className="custom-band" id="pesan">
        <div className="custom-orbit" aria-hidden="true"><span /><span /><span /></div>
        <div className="custom-copy"><p className="eyebrow">Bentuk dari imajinasi</p><h2>Punya bentuk<br />yang <em>ingin diwujudkan?</em></h2><p>Mulai dari sketsa di kepala. Atur tinggi, siluet, dan warna, lalu biarkan AI menerjemahkannya menjadi pratinjau 3D untuk dibagikan ke bengkel.</p><Link className="button button-light" href="/custom">Mulai desain custom <ArrowRight size={16} /></Link></div>
        <div className="custom-stats"><div><strong>01</strong><span>Rancang bentuk</span></div><div><strong>02</strong><span>Lihat dari segala sisi</span></div><div><strong>03</strong><span>Diskusikan dengan bengkel</span></div></div>
      </section>

      <footer className="site-footer">
        <Link className="wordmark wordmark-footer" href="/"><Image className="wordmark-logo" src="/logo.png" alt="" aria-hidden="true" width={38} height={38} /><span className="wordmark-name">DARNO<span>GERABAH KASONGAN</span></span></Link>
        <p>Tanah Kasongan, dibentuk dengan tangan.</p>
        <Link className="admin-login-link" href="/login"><LockKeyhole size={13} /> Area Pak Darno</Link>
        <a href={whatsappLink("Gerabah Darno", whatsappNumber)}>{displayWhatsappNumber} <ArrowUpRight size={14} /></a>
      </footer>
    </main>
  );
}
