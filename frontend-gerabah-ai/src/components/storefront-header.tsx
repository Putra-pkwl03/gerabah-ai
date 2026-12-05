"use client";

import Link from "next/link";
import Image from "next/image";
import { useEffect, useState } from "react";
import { Menu, Sparkles, X } from "lucide-react";

type StorefrontHeaderProps = {
  isHome: boolean;
  whatsappNumber: string;
};

function whatsappQuestionLink(subject: string, phone: string) {
  const message = `Halo, saya ingin bertanya tentang ${subject} Gerabah Darno.`;
  return `https://wa.me/${phone}?text=${encodeURIComponent(message)}`;
}

export default function StorefrontHeader({ isHome, whatsappNumber }: StorefrontHeaderProps) {
  const [isScrolled, setIsScrolled] = useState(false);
  const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false);
  const collectionHref = isHome ? "#koleksi" : "/#koleksi";

  useEffect(() => {
    const updateScrollState = () => setIsScrolled(window.scrollY > 24);
    updateScrollState();
    window.addEventListener("scroll", updateScrollState, { passive: true });

    return () => window.removeEventListener("scroll", updateScrollState);
  }, []);

  function closeMobileMenu() {
    setIsMobileMenuOpen(false);
  }

  return (
    <>
      <header className={`site-header${isScrolled ? " is-scrolled" : ""}`}>
        <Link className="wordmark" href="/" aria-label="Gerabah Darno, beranda">
          <Image className="wordmark-logo" src="/logo.png" alt="" aria-hidden="true" width={42} height={42} />
          <span className="wordmark-name">DARNO<span>GERABAH KASONGAN</span></span>
        </Link>
        <nav className="public-nav" aria-label="Navigasi utama">
          <Link href={collectionHref}>Koleksi</Link>
          <Link href="/cerita">Cerita gerabah</Link>
          <Link href="/custom">3D Customizer</Link>
          <a href={whatsappQuestionLink("jadwal dan kapasitas produksi", whatsappNumber)}>Jadwal &amp; kapasitas</a>
        </nav>
        <Link className="header-cta" href="/custom">Buat desain 3D <Sparkles size={14} /></Link>
        <button
          className="mobile-nav-toggle"
          type="button"
          aria-label={isMobileMenuOpen ? "Tutup menu navigasi" : "Buka menu navigasi"}
          aria-expanded={isMobileMenuOpen}
          aria-controls="mobile-navigation"
          onClick={() => setIsMobileMenuOpen((open) => !open)}
        >
          {isMobileMenuOpen ? <X size={20} /> : <Menu size={20} />}
        </button>
        {isMobileMenuOpen && (
          <nav className="mobile-nav-panel" id="mobile-navigation" aria-label="Navigasi utama">
            <Link href={collectionHref} onClick={closeMobileMenu}>Koleksi</Link>
            <Link href="/cerita" onClick={closeMobileMenu}>Cerita gerabah</Link>
            <Link href="/custom" onClick={closeMobileMenu}>3D Customizer</Link>
            <a href={whatsappQuestionLink("jadwal dan kapasitas produksi", whatsappNumber)} onClick={closeMobileMenu}>Jadwal &amp; kapasitas</a>
            <Link className="mobile-nav-cta" href="/custom" onClick={closeMobileMenu}>Buat desain 3D <Sparkles size={14} /></Link>
          </nav>
        )}
      </header>
    </>
  );
}
