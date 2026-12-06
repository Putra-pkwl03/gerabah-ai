import type { Metadata } from "next";
import { DM_Sans, Fraunces } from "next/font/google";
import "sweetalert2/dist/sweetalert2.min.css";
import "./globals.css";

const dmSans = DM_Sans({
  variable: "--font-body",
  subsets: ["latin"],
});

const fraunces = Fraunces({
  variable: "--font-display",
  subsets: ["latin"],
});

export const metadata: Metadata = {
  title: "Gerabah AI",
  description:
    "Gerabah buatan tangan dari Kasongan. Temukan karya pilihan atau rancang bentuk tembikar Anda sendiri.",
  icons: {
    icon: "/logo-putih.png",
    shortcut: "/favicon.png",
    apple: "/favicon.png",
  },
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html lang="id" className={`${dmSans.variable} ${fraunces.variable}`}>
      <body>{children}</body>
    </html>
  );
}
