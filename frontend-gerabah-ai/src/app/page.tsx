"use client";

import Link from "next/link";
import Image from "next/image";
import { useCallback, useEffect, useRef, useState } from "react";
import { ArrowRight, ArrowUpRight, ChevronLeft, ChevronRight, PackageCheck, Pause, Play } from "lucide-react";
import StorefrontHeader from "@/components/storefront-header";
import StorefrontFooter from "@/components/storefront-footer";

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

function whatsappLink(productName: string, phone: string, product?: CatalogProduct, quantity = 1) {
  const price = product?.price != null && Number(product.price) > 0
    ? `Harga katalog: Rp ${Number(product.price).toLocaleString("id-ID")}`
    : "Harga katalog: konfirmasi ke bengkel";
  const productDetails = product?.slug
    ? `\nSlug produk: ${product.slug}\n${price}`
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

const heroSlides = [
  { src: "/hero/bengkel-koleksi.png", title: "Koleksi gerabah", alt: "Deretan gerabah hasil karya bengkel Pak Darno" },
  { src: "/hero/bengkel-display.png", title: "Ruang bengkel", alt: "Ruang bengkel dengan gerabah yang sedang dipamerkan" },
  { src: "/hero/bengkel-karya.png", title: "Karya Pak Darno", alt: "Karya gerabah yang ditata di area produksi" },
] as const;

function displayPrice(price: CatalogProduct["price"]) {
  return price != null && Number(price) > 0
    ? `Rp ${Number(price).toLocaleString("id-ID")}`
    : "Tanya harga";
}

export default function Home() {
  const productGridRef = useRef<HTMLDivElement>(null);
  const [products, setProducts] = useState(starterProducts);
  const [activeHeroSlide, setActiveHeroSlide] = useState(0);
  const [isHeroPlaying, setIsHeroPlaying] = useState(true);
  const [isCatalogPlaying, setIsCatalogPlaying] = useState(true);
  const [quantities, setQuantities] = useState<Record<string, number>>({});
  const [whatsappNumber, setWhatsappNumber] = useState(process.env.NEXT_PUBLIC_WHATSAPP_NUMBER ?? "");
  const [shippingPolicy, setShippingPolicy] = useState("Tanpa garansi pecah selama pengiriman.");
  const [catalogUnavailable, setCatalogUnavailable] = useState(false);

  function changeHeroSlide(direction: -1 | 1) {
    setActiveHeroSlide((current) => (current + direction + heroSlides.length) % heroSlides.length);
  }

  function quantityOf(product: CatalogProduct) {
    return quantities[String(product.id)] ?? 1;
  }

  function changeQuantity(product: CatalogProduct, delta: number) {
    setQuantities((current) => ({
      ...current,
      [String(product.id)]: Math.max(1, Math.min(200, (current[String(product.id)] ?? 1) + delta)),
    }));
  }

  const scrollCatalog = useCallback((direction: -1 | 1) => {
    const grid = productGridRef.current;
    if (!grid) return;
    const firstProduct = grid.querySelector<HTMLElement>(".product-item");
    if (!firstProduct) return;

    const gap = Number.parseFloat(window.getComputedStyle(grid).columnGap) || 0;
    const maxScroll = Math.max(0, grid.scrollWidth - grid.clientWidth);
    const atStart = grid.scrollLeft <= 2;
    const atEnd = grid.scrollLeft >= maxScroll - 2;

    if (direction > 0 && atEnd) {
      grid.scrollLeft = 0;
      return;
    }

    if (direction < 0 && atStart) {
      grid.scrollLeft = maxScroll;
      return;
    }

    const nextPosition = grid.scrollLeft + direction * (firstProduct.offsetWidth + gap);
    grid.scrollTo({ left: Math.max(0, Math.min(maxScroll, nextPosition)), behavior: "smooth" });
  }, []);

  useEffect(() => {
    if (!isHeroPlaying) return;
    const timer = window.setInterval(() => {
      setActiveHeroSlide((current) => (current + 1) % heroSlides.length);
    }, 5000);

    return () => window.clearInterval(timer);
  }, [isHeroPlaying]);

  useEffect(() => {
    if (!isCatalogPlaying || products.length < 2) return;
    const timer = window.setInterval(() => scrollCatalog(1), 4500);

    return () => window.clearInterval(timer);
  }, [isCatalogPlaying, products.length, scrollCatalog]);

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
      <StorefrontHeader isHome />

      <section className="hero-band">
        <div className="hero-copy">
          <div className="eyebrow"><span className="eyebrow-dot" /> Tanah, tangan, dan waktu</div>
          <h1>Bentuk yang<br />tinggal <em>lebih lama.</em></h1>
          <p className="hero-description">Gerabah dibuat satu per satu di Kasongan. Ada tekstur yang tak pernah benar-benar sama, dan justru itu yang membuatnya terasa dekat.</p>
          <div className="hero-actions"><a className="button button-dark" href="#koleksi">Jelajahi koleksi <ArrowRight size={16} /></a><Link className="text-link" href="/cerita">Kenali bengkel <ArrowUpRight size={16} /></Link></div>
          <div className="hero-note"><span>{String(activeHeroSlide + 1).padStart(2, "0")} / {String(heroSlides.length).padStart(2, "0")}</span><span>Suasana bengkel Pak Darno</span></div>
        </div>
        <div className="hero-art">
          <div className="hero-photo-frame" role="region" aria-label="Foto bengkel Gerabah Darno" aria-roledescription="carousel">
            {heroSlides.map((slide, index) => (
              <div className={`hero-slide${index === activeHeroSlide ? " is-active" : ""}`} key={slide.src} aria-hidden={index !== activeHeroSlide}>
                <Image className="hero-photo" src={slide.src} alt={slide.alt} fill priority={index === 0} sizes="(max-width: 760px) 100vw, 48vw" />
              </div>
            ))}
            <div className="hero-carousel-controls">
              <button type="button" aria-label="Foto sebelumnya" onClick={() => changeHeroSlide(-1)}><ChevronLeft size={16} /></button>
              <div className="hero-carousel-dots" aria-label="Pilih foto">
                {heroSlides.map((slide, index) => (
                  <button
                    type="button"
                    key={slide.src}
                    className={index === activeHeroSlide ? "is-active" : ""}
                    aria-label={`Tampilkan foto ${index + 1}: ${slide.title}`}
                    aria-current={index === activeHeroSlide ? "true" : undefined}
                    onClick={() => setActiveHeroSlide(index)}
                  />
                ))}
              </div>
              <button type="button" aria-label="Foto berikutnya" onClick={() => changeHeroSlide(1)}><ChevronRight size={16} /></button>
              <button type="button" aria-label={isHeroPlaying ? "Jeda perpindahan foto" : "Putar perpindahan foto"} onClick={() => setIsHeroPlaying((playing) => !playing)}>
                {isHeroPlaying ? <Pause size={14} /> : <Play size={14} />}
              </button>
            </div>
          </div>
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
        <div className="section-heading">
          <div><p className="eyebrow">Pilihan bengkel</p><h2>Benda dengan <em>watak.</em></h2></div>
          <div className="catalog-actions">
            <a className="text-link catalog-all" href={whatsappLink("katalog Gerabah Darno", whatsappNumber)}>Tanya semua koleksi <ArrowUpRight size={15} /></a>
            <div className="catalog-controls" aria-label="Kontrol katalog">
              <button type="button" aria-label="Geser katalog ke kiri" onClick={() => scrollCatalog(-1)}><ChevronLeft size={17} /></button>
              <button type="button" aria-label="Geser katalog ke kanan" onClick={() => scrollCatalog(1)}><ChevronRight size={17} /></button>
              <button
                type="button"
                aria-label={isCatalogPlaying ? "Jeda geser otomatis koleksi" : "Putar geser otomatis koleksi"}
                aria-pressed={!isCatalogPlaying}
                onClick={() => setIsCatalogPlaying((playing) => !playing)}
              >
                {isCatalogPlaying ? <Pause size={15} /> : <Play size={15} />}
              </button>
            </div>
          </div>
        </div>
        {catalogUnavailable && <p className="catalog-fallback-note" role="status">Menampilkan foto katalog yang tersedia. Konfirmasi harga dan ketersediaan kepada bengkel melalui WhatsApp.</p>}
        <div className="product-grid" ref={productGridRef} role="region" aria-label="Koleksi produk" tabIndex={0}>
          {products.map((product, index) => {
            const quantity = quantityOf(product);
            return (
            <article className="product-item" key={product.id}>
              <a className="product-visual" href={whatsappLink(product.name, whatsappNumber, product, quantity)} aria-label={`Tanya ${product.name} melalui WhatsApp`}>
                {product.image_url ? (
                  <Image className="product-photo" src={product.image_url} alt={product.name} fill sizes="(max-width: 760px) 100vw, 32vw" />
                ) : (
                  <span className="product-photo-placeholder">Foto produk belum tersedia</span>
                )}
                <span className="product-number">{String(index + 1).padStart(2, "0")}</span>
                <span className="product-view-label">Lihat karya <ArrowUpRight size={14} /></span>
              </a>
              <div className="product-meta"><div><p>{product.category}</p><h3>{product.name}</h3></div><span className="product-price">{displayPrice(product.price)}</span></div>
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

      <StorefrontFooter whatsappNumber={whatsappNumber} />
    </main>
  );
}
