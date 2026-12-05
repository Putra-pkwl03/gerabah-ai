import Image from "next/image";
import Link from "next/link";
import { ArrowUpRight, LockKeyhole, MapPin, MessageCircle } from "lucide-react";

type StorefrontFooterProps = {
  whatsappNumber: string;
};

export default function StorefrontFooter({ whatsappNumber }: StorefrontFooterProps) {
  const phoneDigits = whatsappNumber.replace(/\D/g, "");
  const internationalPhone = phoneDigits.startsWith("0")
    ? `62${phoneDigits.slice(1)}`
    : phoneDigits;
  const displayPhone = phoneDigits.startsWith("62")
    ? `0${phoneDigits.slice(2, 5)} ${phoneDigits.slice(5, 9)} ${phoneDigits.slice(9)}`
    : phoneDigits;
  const whatsappHref = internationalPhone
    ? `https://wa.me/${internationalPhone}?text=${encodeURIComponent("Halo Pak Darno, saya ingin bertanya tentang gerabah.")}`
    : null;

  return (
    <footer className="site-footer">
      <div className="site-footer-main">
        <div className="site-footer-brand">
          <Link className="wordmark wordmark-footer" href="/">
            <Image className="wordmark-logo" src="/logo.png" alt="" aria-hidden="true" width={38} height={38} />
            <span className="wordmark-name">DARNO<span>GERABAH KASONGAN</span></span>
          </Link>
          <p>Gerabah Kasongan yang dibentuk dengan tangan, satu per satu, untuk menemani keseharian.</p>
        </div>

        <nav className="site-footer-nav" aria-label="Tautan footer">
          <h2>Jelajahi</h2>
          <Link href="/#koleksi">Koleksi gerabah</Link>
          <Link href="/cerita">Cerita bengkel</Link>
          <Link href="/custom">Rancang gerabah 3D</Link>
        </nav>

        <div className="site-footer-contact">
          <h2>Kunjungi bengkel</h2>
          <p><MapPin size={15} aria-hidden="true" /> Kasongan, Bantul, Yogyakarta</p>
          {whatsappHref && (
            <a href={whatsappHref}>
              <MessageCircle size={15} aria-hidden="true" />
              {displayPhone || "Hubungi lewat WhatsApp"}
              <ArrowUpRight size={14} aria-hidden="true" />
            </a>
          )}
        </div>
      </div>

      <div className="site-footer-bottom">
        <span>© Gerabah Darno · Tanah Kasongan, dibentuk dengan tangan.</span>
        <Link className="admin-login-link" href="/login"><LockKeyhole size={13} /> Area Pak Darno</Link>
      </div>
    </footer>
  );
}
