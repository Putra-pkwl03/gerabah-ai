import Link from "next/link";
import Image from "next/image";
import { ArrowDownRight, ArrowRight, ArrowUpRight, LockKeyhole } from "lucide-react";
import StorefrontHeader from "@/components/storefront-header";

const processSteps = [
  {
    number: "01",
    title: "Tanah pilihan",
    description: "Setiap karya dimulai dari tanah pilihan yang menjadi dasar bentuk dan karakternya.",
  },
  {
    number: "02",
    title: "Dibentuk tangan",
    description: "Gerabah dibentuk satu per satu. Karena itu, tekstur tiap karya tidak pernah benar-benar sama.",
  },
  {
    number: "03",
    title: "Dibakar dengan sabar",
    description: "Setelah dibentuk, gerabah dibakar dengan sabar hingga siap menjadi bagian dari keseharian.",
  },
];

export default function StoryPage() {
  const whatsappNumber = process.env.NEXT_PUBLIC_WHATSAPP_NUMBER ?? "";

  return (
    <main className="storefront story-page">
      <StorefrontHeader
        isHome={false}
        whatsappNumber={whatsappNumber}
      />

      <section className="story-hero">
        <div className="story-hero-copy">
          <p className="eyebrow"><span className="eyebrow-dot" /> Cerita gerabah · Kasongan, Bantul</p>
          <h1>Dibentuk tanah,<br /><em>dipelihara waktu.</em></h1>
          <p>Sejak 1998, bengkel Pak Darno membuat gerabah satu per satu di Kasongan. Berawal dari tanah pilihan, dibentuk tangan, lalu dibakar dengan sabar.</p>
          <div className="story-hero-actions">
            <Link className="button button-light" href="/#koleksi">Jelajahi koleksi <ArrowRight size={16} /></Link>
            <a className="story-hero-scroll" href="#story-origin">Kenali perjalanan <ArrowDownRight size={15} /></a>
          </div>
        </div>
        <aside className="story-hero-years" aria-label="Bengkel Pak Darno berdiri sejak 1998">
          <span className="story-year-label">Awal perjalanan</span>
          <strong>1998</strong>
          <span className="story-year-place">Kasongan · Bantul<br />Yogyakarta</span>
          <span className="story-year-note">Tanah · Tangan · Waktu</span>
        </aside>
      </section>

      <section className="story-origin" id="story-origin">
        <div className="story-origin-label">
          <p className="eyebrow">Bengkel Pak Darno</p>
          <span>Kasongan<br />Bantul · Yogyakarta</span>
        </div>
        <div className="story-origin-copy">
          <h2>Berangkat dari tanah,<br /><em>menjadi bagian dari rumah.</em></h2>
          <p>Bengkel Pak Darno telah berkarya di Kasongan sejak 1998. Setiap benda sehari-hari dibuat dengan perhatian, mengandalkan tanah pilihan dan keterampilan tangan.</p>
          <blockquote>“Ada tekstur yang tak pernah benar-benar sama, dan justru itu yang membuatnya terasa dekat.”</blockquote>
        </div>
      </section>

      <section className="story-process">
        <div className="story-section-heading">
          <p className="eyebrow">Dari tanah menjadi gerabah</p>
          <h2>Proses sederhana.<br /><em>Perhatian penuh.</em></h2>
        </div>
        <div className="story-process-grid">
          {processSteps.map((step) => (
            <article className="story-process-card" key={step.number}>
              <span>{step.number}</span>
              <h3>{step.title}</h3>
              <p>{step.description}</p>
            </article>
          ))}
        </div>
      </section>

      <section className="story-cta">
        <div>
          <p className="eyebrow">Temukan karya bengkel</p>
          <h2>Benda dengan <em>watak.</em></h2>
          <p>Lihat koleksi gerabah atau rancang bentuk yang ingin kamu wujudkan.</p>
        </div>
        <div className="story-cta-actions">
          <Link className="button button-light" href="/#koleksi">Lihat koleksi <ArrowUpRight size={15} /></Link>
          <Link className="story-custom-link" href="/custom">Rancang gerabah 3D <ArrowRight size={15} /></Link>
        </div>
      </section>

      <footer className="site-footer">
        <Link className="wordmark wordmark-footer" href="/"><Image className="wordmark-logo" src="/logo.png" alt="" aria-hidden="true" width={38} height={38} /><span className="wordmark-name">DARNO<span>GERABAH KASONGAN</span></span></Link>
        <p>Tanah Kasongan, dibentuk dengan tangan.</p>
        <Link className="admin-login-link" href="/login"><LockKeyhole size={13} /> Area Pak Darno</Link>
      </footer>
    </main>
  );
}
