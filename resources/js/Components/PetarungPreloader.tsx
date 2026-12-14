import React from 'react';

interface PetarungPreloaderProps {
  visible: boolean;
}

const PETARUNG_CSS = `
.petarung-stage {
  position: relative;
  width: min(95vw, 780px);
  aspect-ratio: 720 / 460;
  display: flex;
  align-items: center;
  justify-content: center;
  background: transparent;
  filter: drop-shadow(0 8px 18px rgba(8, 32, 70, 0.14));
}

.petarung-svg {
  width: 100%;
  height: 100%;
  display: block;
  overflow: visible;
}

.petarung-svg .anim-part {
  transform-box: fill-box;
  will-change: transform, opacity;
}

.petarung-svg .joint-pivot {
  transform-origin: 0 0;
  will-change: transform;
}

/* 1. Bayangan Lantai Sinkron dengan Pergeseran Bobot Tubuh (Siklus 1.8s) */
.petarung-svg .ground-shadow {
  transform-origin: 50% 50%;
  animation: silatShadowShift 1.8s cubic-bezier(0.25, 1, 0.5, 1) infinite;
}

@keyframes silatShadowShift {
  0%, 100% { transform: translateX(0px) scaleX(1); opacity: 0.16; }
  18% { transform: translateX(-8px) scaleX(1.06); opacity: 0.22; }
  36% { transform: translateX(22px) scaleX(1.12); opacity: 0.24; }
  48% { transform: translateX(18px) scaleX(1.08); opacity: 0.21; }
  84% { transform: translateX(14px) scaleX(1.04); opacity: 0.19; }
}

/* 2. Tubuh Utama: Pergeseran Bobot Kuda-Kuda & Dorongan Kaki Belakang */
.petarung-svg .fighter-root {
  transform-origin: 50% 96%;
  animation: silatBodyDrive 1.8s cubic-bezier(0.22, 1, 0.36, 1) infinite;
}

@keyframes silatBodyDrive {
  0%, 100% { transform: translate(0px, 0px) scaleY(1); }
  16% { transform: translate(-10px, 6px) scaleY(0.96); }
  24% { transform: translate(-12px, 7px) scaleY(0.95); }
  37% { transform: translate(22px, 2px) scaleY(0.99); }
  43% { transform: translate(25px, 1px) scaleY(1); }
  54% { transform: translate(18px, -2px) scaleY(1.02); }
  82% { transform: translate(16px, 0px) scaleY(1); }
  92% { transform: translate(4px, 1px) scaleY(0.99); }
}

/* 3. Rotasi Pinggul & Torso */
.petarung-svg .torso-group {
  transform-origin: 50% 88%;
  animation: silatTorsoSnap 1.8s cubic-bezier(0.22, 1, 0.36, 1) infinite;
}

@keyframes silatTorsoSnap {
  0%, 100% { transform: rotate(-2deg); }
  18% { transform: rotate(-10deg); }
  25% { transform: rotate(-11deg); }
  37% { transform: rotate(9deg); }
  44% { transform: rotate(10deg); }
  58% { transform: rotate(3deg); }
  84% { transform: rotate(2deg); }
}

/* 4. Lengan Kanan (Near Arm): Chamber -> Pukulan Lurus Eksplosif */
.petarung-svg .right-arm-upper {
  animation: silatRightUpperPunch 1.8s cubic-bezier(0.18, 1, 0.32, 1) infinite;
}

.petarung-svg .right-arm-forearm {
  animation: silatRightForearmPunch 1.8s cubic-bezier(0.18, 1, 0.32, 1) infinite;
}

@keyframes silatRightUpperPunch {
  0%, 100% { transform: rotate(14deg); }
  18% { transform: rotate(36deg); }
  25% { transform: rotate(38deg); }
  36% { transform: rotate(-76deg); }
  45% { transform: rotate(-74deg); }
  62% { transform: rotate(-64deg); }
  84% { transform: rotate(-56deg); }
  93% { transform: rotate(8deg); }
}

@keyframes silatRightForearmPunch {
  0%, 100% { transform: rotate(-54deg); }
  18% { transform: rotate(-88deg); }
  25% { transform: rotate(-90deg); }
  36% { transform: rotate(-12deg); }
  45% { transform: rotate(-14deg); }
  62% { transform: rotate(-22deg); }
  84% { transform: rotate(-26deg); }
  93% { transform: rotate(-50deg); }
}

/* 5. Lengan Kiri (Far Arm): Guard Depan -> Tarik ke Rusuk (Hikite) */
.petarung-svg .left-arm-upper {
  animation: silatLeftUpperHikite 1.8s cubic-bezier(0.22, 1, 0.36, 1) infinite;
}

.petarung-svg .left-arm-forearm {
  animation: silatLeftForearmHikite 1.8s cubic-bezier(0.22, 1, 0.36, 1) infinite;
}

@keyframes silatLeftUpperHikite {
  0%, 100% { transform: rotate(-24deg); }
  18% { transform: rotate(-38deg); }
  25% { transform: rotate(-40deg); }
  36% { transform: rotate(24deg); }
  48% { transform: rotate(22deg); }
  82% { transform: rotate(18deg); }
  93% { transform: rotate(-18deg); }
}

@keyframes silatLeftForearmHikite {
  0%, 100% { transform: rotate(-32deg); }
  18% { transform: rotate(-24deg); }
  25% { transform: rotate(-22deg); }
  36% { transform: rotate(-76deg); }
  48% { transform: rotate(-72deg); }
  82% { transform: rotate(-68deg); }
  93% { transform: rotate(-36deg); }
}

/* 6. Biomekanika Kaki */
.petarung-svg .leg-back {
  animation: silatLegBackPush 1.8s ease-in-out infinite;
}

.petarung-svg .leg-front {
  animation: silatLegFrontBrace 1.8s ease-in-out infinite;
}

@keyframes silatLegBackPush {
  0%, 100% { transform: rotate(0deg); }
  20% { transform: rotate(-5deg); }
  37% { transform: rotate(8deg); }
  55% { transform: rotate(5deg); }
  84% { transform: rotate(4deg); }
}

@keyframes silatLegFrontBrace {
  0%, 100% { transform: rotate(0deg); }
  20% { transform: rotate(4deg); }
  37% { transform: rotate(-6deg); }
  55% { transform: rotate(-4deg); }
  84% { transform: rotate(-3deg); }
}

/* 7. Kepala & Rambut */
.petarung-svg .head-group {
  transform-origin: 48% 88%;
  animation: silatHeadAction 1.8s cubic-bezier(0.34, 1.56, 0.64, 1) infinite;
}

@keyframes silatHeadAction {
  0%, 100% { transform: rotate(0deg) translateY(0px); }
  18% { transform: rotate(-4deg) translateY(2px); }
  36% { transform: rotate(5deg) translateY(-1px); }
  48% { transform: rotate(-2deg) translateY(-3px); }
  62% { transform: rotate(3deg) translateY(-2px); }
  84% { transform: rotate(1deg) translateY(0px); }
}

.petarung-svg .hair-bounce {
  transform-origin: 48% 72%;
  animation: silatHairFollowThrough 1.8s cubic-bezier(0.25, 1, 0.5, 1) infinite;
}

.petarung-svg .hair-bangs-sway {
  transform-origin: 35% 15%;
  animation: silatBangsSway 1.8s cubic-bezier(0.25, 1, 0.5, 1) infinite;
}

@keyframes silatHairFollowThrough {
  0%, 100% { transform: rotate(0deg) translateY(0px); }
  18% { transform: rotate(-2deg) translateY(1px); }
  35% { transform: rotate(-4.5deg) translateY(-1px); }
  44% { transform: rotate(2.5deg) translateY(1.2px); }
  56% { transform: rotate(-1.2deg) translateY(-1.2px); }
  76% { transform: rotate(0.8deg) translateY(0.4px); }
}

@keyframes silatBangsSway {
  0%, 100% { transform: rotate(0deg) translateX(0px); }
  20% { transform: rotate(-1.5deg) translateX(-0.8px); }
  36% { transform: rotate(-5.5deg) translateX(-2px); }
  45% { transform: rotate(3.2deg) translateX(1.2px); }
  58% { transform: rotate(-1.5deg) translateX(-0.5px); }
  78% { transform: rotate(1deg) translateX(0.3px); }
}

/* Alis Berubah Ekspresi */
.petarung-svg .eyebrow-left {
  transform-origin: 50% 50%;
  animation: silatBrowLeftExpr 1.8s ease-in-out infinite;
}

.petarung-svg .eyebrow-right {
  transform-origin: 50% 50%;
  animation: silatBrowRightExpr 1.8s ease-in-out infinite;
}

@keyframes silatBrowLeftExpr {
  0%, 12% { transform: translateY(0px) rotate(0deg); }
  22%, 40% { transform: translateY(2px) rotate(10deg); }
  48%, 84% { transform: translateY(-2.5px) rotate(-6deg); }
  94%, 100% { transform: translateY(0px) rotate(0deg); }
}

@keyframes silatBrowRightExpr {
  0%, 12% { transform: translateY(0px) rotate(0deg); }
  22%, 40% { transform: translateY(2px) rotate(-10deg); }
  48%, 84% { transform: translateY(-2.5px) rotate(6deg); }
  94%, 100% { transform: translateY(0px) rotate(0deg); }
}

/* 8. Kedipan Mata Realistis */
.petarung-svg .eyelid-upper {
  transform-origin: 50% 0%;
  animation: silatNaturalBlink 2.4s ease-in-out infinite;
}

.petarung-svg .eyelash-closed {
  animation: silatClosedLashFade 2.4s ease-in-out infinite;
}

@keyframes silatNaturalBlink {
  0%, 44% { transform: scaleY(0.04); }
  46.5% { transform: scaleY(1.08); }
  49.5%, 86% { transform: scaleY(0.04); }
  88.5% { transform: scaleY(1.08); }
  91% { transform: scaleY(0.04); }
  93.5% { transform: scaleY(1.08); }
  96.5%, 100% { transform: scaleY(0.04); }
}

@keyframes silatClosedLashFade {
  0%, 45% { opacity: 0; }
  46.5% { opacity: 1; }
  48.5%, 87% { opacity: 0; }
  88.5% { opacity: 1; }
  90.2%, 92% { opacity: 0; }
  93.5% { opacity: 1; }
  95.5%, 100% { opacity: 0; }
}

/* 9. Mulut Berteriak Sinkron dengan "Tunggu ya!" */
.petarung-svg .mouth-anim {
  transform-origin: 50% 25%;
  animation: silatMouthShout 1.8s ease-in-out infinite;
}

@keyframes silatMouthShout {
  0%, 34% { transform: scaleY(0.28) scaleX(0.88); }
  41% { transform: scaleY(0.85) scaleX(0.95); }
  48% { transform: scaleY(1.22) scaleX(1.08); }
  56% { transform: scaleY(0.68) scaleX(0.96); }
  64% { transform: scaleY(1.28) scaleX(1.12); }
  76% { transform: scaleY(1.06) scaleX(1.05); }
  86% { transform: scaleY(0.42) scaleX(0.92); }
  94%, 100% { transform: scaleY(0.28) scaleX(0.88); }
}

/* 10. Ujung Sabuk Silat Putih Berkibar */
.petarung-svg .belt-tail-left {
  transform-origin: 72% 8%;
  animation: silatBeltWaveLeft 1.8s ease-in-out infinite;
}

.petarung-svg .belt-tail-right {
  transform-origin: 12% 18%;
  animation: silatBeltWaveRight 1.8s ease-in-out infinite;
}

@keyframes silatBeltWaveLeft {
  0%, 100% { transform: rotate(4deg); }
  20% { transform: rotate(-10deg); }
  38% { transform: rotate(26deg); }
  56% { transform: rotate(-6deg); }
  82% { transform: rotate(8deg); }
}

@keyframes silatBeltWaveRight {
  0%, 100% { transform: rotate(-6deg); }
  20% { transform: rotate(12deg); }
  38% { transform: rotate(-28deg); }
  56% { transform: rotate(6deg); }
  82% { transform: rotate(-8deg); }
}

/* 11. Kepulan Debu Kaki Belakang */
.petarung-svg .foot-dust {
  transform-origin: 80% 80%;
  animation: silatDustKick 1.8s ease-out infinite;
}

@keyframes silatDustKick {
  0%, 28% { opacity: 0; transform: translate(8px, 4px) scale(0.35); }
  36% { opacity: 0.85; transform: translate(-8px, -2px) scale(1.05); }
  50%, 100% { opacity: 0; transform: translate(-24px, -10px) scale(1.3); }
}

/* 12. Efek Lintasan Pukulan & Gelombang Kejut Benturan */
.petarung-svg .punch-swoosh {
  stroke-dasharray: 140;
  stroke-dashoffset: 140;
  animation: silatPunchSwooshAnim 1.8s cubic-bezier(0.16, 1, 0.3, 1) infinite;
}

@keyframes silatPunchSwooshAnim {
  0%, 27% { stroke-dashoffset: 140; opacity: 0; }
  35% { stroke-dashoffset: 0; opacity: 0.9; }
  44%, 100% { stroke-dashoffset: -140; opacity: 0; }
}

.petarung-svg .impact-ring {
  transform-origin: 50% 50%;
  animation: silatImpactRingPop 1.8s cubic-bezier(0.16, 1, 0.3, 1) infinite;
}

.petarung-svg .impact-flash {
  transform-origin: 50% 50%;
  animation: silatImpactFlashPop 1.8s ease-out infinite;
}

@keyframes silatImpactRingPop {
  0%, 35% { opacity: 0; transform: scale(0.2); stroke-width: 6; }
  39% { opacity: 0.9; transform: scale(0.75); stroke-width: 4; }
  52%, 100% { opacity: 0; transform: scale(1.55); stroke-width: 0.8; }
}

@keyframes silatImpactFlashPop {
  0%, 35% { opacity: 0; transform: scale(0.3) rotate(0deg); }
  38.5% { opacity: 1; transform: scale(1.15) rotate(12deg); }
  45%, 100% { opacity: 0; transform: scale(1.4) rotate(24deg); }
}

/* 13. Papan Kayu Pecah Dua & Serpihan Terbang */
.petarung-svg .board-top-half {
  transform-origin: 50% 100%;
  animation: silatBoardBreakTop 1.8s cubic-bezier(0.22, 1, 0.36, 1) infinite;
}

.petarung-svg .board-bottom-half {
  transform-origin: 50% 0%;
  animation: silatBoardBreakBottom 1.8s cubic-bezier(0.22, 1, 0.36, 1) infinite;
}

@keyframes silatBoardBreakTop {
  0% { opacity: 0; transform: translate(30px, 0px) rotate(0deg); }
  12%, 37% { opacity: 1; transform: translate(0px, 0px) rotate(0deg); }
  39% { opacity: 1; transform: translate(4px, -2px) rotate(3deg); }
  62% { opacity: 0.9; transform: translate(110px, -85px) rotate(68deg); }
  74%, 90% { opacity: 0; transform: translate(145px, -110px) rotate(95deg); }
  91% { opacity: 0; transform: translate(30px, 0px) rotate(0deg); }
  100% { opacity: 0; transform: translate(30px, 0px) rotate(0deg); }
}

@keyframes silatBoardBreakBottom {
  0% { opacity: 0; transform: translate(30px, 0px) rotate(0deg); }
  12%, 37% { opacity: 1; transform: translate(0px, 0px) rotate(0deg); }
  39% { opacity: 1; transform: translate(4px, 2px) rotate(-3deg); }
  62% { opacity: 0.9; transform: translate(102px, 92px) rotate(-72deg); }
  74%, 90% { opacity: 0; transform: translate(135px, 125px) rotate(-102deg); }
  91% { opacity: 0; transform: translate(30px, 0px) rotate(0deg); }
  100% { opacity: 0; transform: translate(30px, 0px) rotate(0deg); }
}

.petarung-svg .board-crack {
  animation: silatCrackFlash 1.8s linear infinite;
}

@keyframes silatCrackFlash {
  0%, 35.5% { opacity: 0; }
  37.5%, 41% { opacity: 1; }
  43%, 100% { opacity: 0; }
}

.petarung-svg .splinter-1 { animation: silatSplinterFly1 1.8s cubic-bezier(0.16, 1, 0.3, 1) infinite; }
.petarung-svg .splinter-2 { animation: silatSplinterFly2 1.8s cubic-bezier(0.16, 1, 0.3, 1) infinite; }
.petarung-svg .splinter-3 { animation: silatSplinterFly3 1.8s cubic-bezier(0.16, 1, 0.3, 1) infinite; }
.petarung-svg .splinter-4 { animation: silatSplinterFly4 1.8s cubic-bezier(0.16, 1, 0.3, 1) infinite; }
.petarung-svg .splinter-5 { animation: silatSplinterFly5 1.8s cubic-bezier(0.16, 1, 0.3, 1) infinite; }
.petarung-svg .splinter-6 { animation: silatSplinterFly6 1.8s cubic-bezier(0.16, 1, 0.3, 1) infinite; }

@keyframes silatSplinterFly1 {
  0%, 36% { opacity: 0; transform: translate(0, 0) rotate(0deg) scale(0.6); }
  40% { opacity: 1; transform: translate(18px, -16px) rotate(35deg) scale(1); }
  66% { opacity: 0; transform: translate(128px, -64px) rotate(190deg) scale(0.7); }
  100% { opacity: 0; transform: translate(0, 0); }
}

@keyframes silatSplinterFly2 {
  0%, 36% { opacity: 0; transform: translate(0, 0) rotate(0deg) scale(0.6); }
  40% { opacity: 1; transform: translate(22px, 10px) rotate(-40deg) scale(1); }
  68% { opacity: 0; transform: translate(136px, 52px) rotate(-210deg) scale(0.7); }
  100% { opacity: 0; transform: translate(0, 0); }
}

@keyframes silatSplinterFly3 {
  0%, 36% { opacity: 0; transform: translate(0, 0) rotate(0deg) scale(0.5); }
  40% { opacity: 1; transform: translate(10px, -28px) rotate(60deg) scale(1); }
  64% { opacity: 0; transform: translate(78px, -96px) rotate(240deg) scale(0.6); }
  100% { opacity: 0; transform: translate(0, 0); }
}

@keyframes silatSplinterFly4 {
  0%, 36% { opacity: 0; transform: translate(0, 0) rotate(0deg) scale(0.5); }
  40% { opacity: 1; transform: translate(14px, 24px) rotate(-55deg) scale(1); }
  66% { opacity: 0; transform: translate(86px, 104px) rotate(-230deg) scale(0.6); }
  100% { opacity: 0; transform: translate(0, 0); }
}

@keyframes silatSplinterFly5 {
  0%, 36% { opacity: 0; transform: translate(0, 0) rotate(0deg) scale(0.6); }
  40% { opacity: 1; transform: translate(28px, -4px) rotate(25deg) scale(1); }
  64% { opacity: 0; transform: translate(152px, -12px) rotate(170deg) scale(0.6); }
  100% { opacity: 0; transform: translate(0, 0); }
}

@keyframes silatSplinterFly6 {
  0%, 36% { opacity: 0; transform: translate(0, 0) rotate(0deg) scale(0.5); }
  40% { opacity: 1; transform: translate(-8px, -18px) rotate(-45deg) scale(0.95); }
  60% { opacity: 0; transform: translate(-34px, -58px) rotate(-180deg) scale(0.5); }
  100% { opacity: 0; transform: translate(0, 0); }
}

/* 14. Tipografi Kinetik "Tunggu ya!" */
.petarung-svg .shout-wrapper {
  transform-origin: 10% 70%;
  animation: silatShoutContainerPop 1.8s cubic-bezier(0.34, 1.56, 0.64, 1) infinite;
}

@keyframes silatShoutContainerPop {
  0%, 42% { opacity: 0; transform: scale(0.45) translate(-16px, 14px) rotate(-5deg); }
  50% { opacity: 1; transform: scale(1.08) translate(2px, -3px) rotate(1.5deg); }
  58% { opacity: 1; transform: scale(0.98) translate(0px, 0px) rotate(-1deg); }
  66% { opacity: 1; transform: scale(1.04) translate(2px, -2px) rotate(1deg); }
  74%, 86% { opacity: 1; transform: scale(1) translate(0px, 0px) rotate(0deg); }
  95%, 100% { opacity: 0; transform: scale(0.75) translate(-8px, 6px) rotate(-3deg); }
}

.petarung-svg .word-tunggu {
  transform-origin: 50% 60%;
  animation: silatWordTungguPop 1.8s cubic-bezier(0.22, 1, 0.36, 1) infinite;
}

.petarung-svg .word-ya {
  transform-origin: 50% 60%;
  animation: silatWordYaPop 1.8s cubic-bezier(0.22, 1, 0.36, 1) infinite;
}

@keyframes silatWordTungguPop {
  0%, 44% { opacity: 0; transform: translateY(10px) scale(0.6); }
  52% { opacity: 1; transform: translateY(-2px) scale(1.12); }
  60%, 86% { opacity: 1; transform: translateY(0px) scale(1); }
  95%, 100% { opacity: 0; transform: scale(0.8); }
}

@keyframes silatWordYaPop {
  0%, 52% { opacity: 0; transform: translateY(12px) scale(0.5) rotate(-8deg); }
  61% { opacity: 1; transform: translateY(-4px) scale(1.22) rotate(4deg); }
  69%, 86% { opacity: 1; transform: translateY(0px) scale(1) rotate(0deg); }
  95%, 100% { opacity: 0; transform: scale(0.8); }
}

.petarung-svg .shout-waves {
  transform-origin: 0% 50%;
  animation: silatWavePulse 1.8s ease-out infinite;
}

@keyframes silatWavePulse {
  0%, 45% { opacity: 0; transform: scale(0.5); }
  54% { opacity: 1; transform: scale(1.08); }
  66% { opacity: 0.9; transform: scale(1.15); }
  84% { opacity: 0.7; transform: scale(1.02); }
  94%, 100% { opacity: 0; transform: scale(1.25); }
}
`;

export function PetarungPreloader({ visible }: PetarungPreloaderProps) {
  if (!visible) return null;

  return (
    <div
      className="fixed inset-0 z-[9999] flex items-center justify-center bg-slate-900/10 backdrop-blur-[3px] p-4 select-none pointer-events-auto"
      role="status"
      aria-live="polite"
      aria-label="Memuat halaman..."
    >
      <style>{PETARUNG_CSS}</style>
      <div className="petarung-stage">
        <svg
          className="petarung-svg"
          viewBox="0 0 720 460"
          xmlns="http://www.w3.org/2000/svg"
          role="img"
          aria-label="Petarung cilik Pencak Silat Record berambut rapi memecahkan papan kayu dan berteriak Tunggu ya!"
        >
          <defs>
            <linearGradient id="silatNavyGrad" x1="12%" y1="0%" x2="88%" y2="100%">
              <stop offset="0%" stopColor="#153566" />
              <stop offset="50%" stopColor="#0B1F3A" />
              <stop offset="100%" stopColor="#061226" />
            </linearGradient>

            <linearGradient id="silatPantsGrad" x1="0%" y1="0%" x2="100%" y2="100%">
              <stop offset="0%" stopColor="#132E54" />
              <stop offset="55%" stopColor="#0B1F3A" />
              <stop offset="100%" stopColor="#061226" />
            </linearGradient>

            <linearGradient id="whiteTrimGrad" x1="0%" y1="0%" x2="100%" y2="100%">
              <stop offset="0%" stopColor="#FFFFFF" />
              <stop offset="70%" stopColor="#F1F5F9" />
              <stop offset="100%" stopColor="#E2E8F0" />
            </linearGradient>

            <radialGradient id="skinHeadGrad" cx="38%" cy="30%" r="68%">
              <stop offset="0%" stopColor="#FFE6D1" />
              <stop offset="48%" stopColor="#F9C9A5" />
              <stop offset="85%" stopColor="#E7A67E" />
              <stop offset="100%" stopColor="#D48D64" />
            </radialGradient>

            <linearGradient id="hairBaseGrad" x1="15%" y1="0%" x2="85%" y2="100%">
              <stop offset="0%" stopColor="#273652" />
              <stop offset="40%" stopColor="#182235" />
              <stop offset="100%" stopColor="#0D1422" />
            </linearGradient>

            <linearGradient id="hairShadowGrad" x1="0%" y1="0%" x2="100%" y2="100%">
              <stop offset="0%" stopColor="#182235" />
              <stop offset="100%" stopColor="#0D1422" />
            </linearGradient>

            <linearGradient id="hairSheenGrad" x1="0%" y1="0%" x2="100%" y2="0%">
              <stop offset="0%" stopColor="#334666" stopOpacity="0" />
              <stop offset="50%" stopColor="#4A638C" stopOpacity="0.65" />
              <stop offset="100%" stopColor="#334666" stopOpacity="0" />
            </linearGradient>

            <linearGradient id="skinLimbGrad" x1="0%" y1="0%" x2="100%" y2="100%">
              <stop offset="0%" stopColor="#FDD8BC" />
              <stop offset="100%" stopColor="#E5A47C" />
            </linearGradient>

            <radialGradient id="irisGrad" cx="45%" cy="35%" r="60%">
              <stop offset="0%" stopColor="#5C3A21" />
              <stop offset="58%" stopColor="#2D1A10" />
              <stop offset="100%" stopColor="#120A06" />
            </radialGradient>

            <linearGradient id="shoeNavyGrad" x1="0%" y1="0%" x2="100%" y2="100%">
              <stop offset="0%" stopColor="#193C75" />
              <stop offset="100%" stopColor="#081630" />
            </linearGradient>

            <linearGradient id="woodFaceGrad" x1="0%" y1="0%" x2="100%" y2="0%">
              <stop offset="0%" stopColor="#E5B982" />
              <stop offset="50%" stopColor="#D4A064" />
              <stop offset="100%" stopColor="#B88146" />
            </linearGradient>

            <linearGradient id="woodSideGrad" x1="0%" y1="0%" x2="100%" y2="0%">
              <stop offset="0%" stopColor="#9C6833" />
              <stop offset="100%" stopColor="#7A4E22" />
            </linearGradient>

            <clipPath id="eyeClipLeft">
              <ellipse cx="236" cy="144" rx="9" ry="11.2" />
            </clipPath>
            <clipPath id="eyeClipRight">
              <ellipse cx="272" cy="143" rx="8.4" ry="10.8" />
            </clipPath>
          </defs>

          <ellipse className="anim-part ground-shadow" cx="240" cy="404" rx="96" ry="13" fill="#0B1F3A" />

          <g className="anim-part foot-dust" fill="#E2E8F0" stroke="#94A3B8" strokeWidth="1.4" strokeLinejoin="round">
            <path d="M150 398 C142 398, 138 390, 145 386 C145 377, 158 374, 165 381 C172 378, 180 385, 176 393 C181 395, 179 398, 172 398 Z" />
            <circle cx="132" cy="389" r="5" />
          </g>

          <g className="anim-part fighter-root">
            {/* 1. LENGAN KIRI */}
            <g transform="translate(270, 212)">
              <g className="joint-pivot left-arm-upper">
                <path d="M-8 -8 L12 38 L32 30 L12 -13 Z" fill="url(#silatNavyGrad)" stroke="#061226" strokeWidth="2.1" strokeLinejoin="round" />
                <g transform="translate(20, 34)">
                  <g className="joint-pivot left-arm-forearm">
                    <path d="M-9 -4 L10 -11 L14 -1 L-5 6 Z" fill="url(#whiteTrimGrad)" stroke="#061226" strokeWidth="1.9" strokeLinejoin="round" />
                    <path d="M-2 2 L32 -12 L38 0 L4 14 Z" fill="url(#skinLimbGrad)" stroke="#061226" strokeWidth="2" strokeLinejoin="round" />
                    <ellipse cx="41" cy="-9" rx="11" ry="9.5" fill="url(#skinLimbGrad)" stroke="#061226" strokeWidth="2" />
                    <path d="M35 -13 Q41 -16 47 -11 M36 -7 Q42 -9 47 -5" fill="none" stroke="#8C5332" strokeWidth="1.5" strokeLinecap="round" />
                  </g>
                </g>
              </g>
            </g>

            {/* 2. KAKI BELAKANG */}
            <g transform="translate(216, 286)">
              <g className="joint-pivot leg-back">
                <path
                  d="M-16 0 C-26 18, -33 36, -35 49 C-39 63, -41 74, -42 84 L-8 86 C-5 74, 0 60, 4 46 C8 32, 13 18, 16 4 Z"
                  fill="url(#silatPantsGrad)"
                  stroke="#061226"
                  strokeWidth="2.1"
                  strokeLinejoin="round"
                />
                <path d="M-14 8 C-21 22, -27 38, -29 48 C-32 60, -35 72, -37 80" fill="none" stroke="#1E4B94" strokeWidth="2" opacity="0.45" strokeLinecap="round" />
                <path d="M-32 48 Q-20 53 -9 47 M-30 55 Q-19 59 -10 53" fill="none" stroke="#040D1F" strokeWidth="1.6" opacity="0.6" strokeLinecap="round" />
                <path d="M-42 79 L-8 81 L-8 86 L-42 84 Z" fill="url(#whiteTrimGrad)" stroke="#061226" strokeWidth="1.6" strokeLinejoin="round" />
                <path
                  d="M-36 85 C-37 90, -37 94, -36 98 L-14 99 C-13 94, -12 90, -13 86 Z"
                  fill="#FFFFFF"
                  stroke="#061226"
                  strokeWidth="1.8"
                  strokeLinejoin="round"
                />
                <g transform="translate(-39, 95)">
                  <path
                    d="M4 2 L24 3 C29 7, 34 10, 42 12 C46 13, 47 18, 44 21 L2 21 C-2 19, -2 10, 4 2 Z"
                    fill="url(#shoeNavyGrad)"
                    stroke="#061226"
                    strokeWidth="2"
                    strokeLinejoin="round"
                  />
                  <path d="M35 11 C41 12, 46 14, 45 19 L34 19 Z" fill="#FFFFFF" stroke="#061226" strokeWidth="1.4" />
                  <path d="M10 13 Q20 11 31 15" fill="none" stroke="#E60012" strokeWidth="2.6" strokeLinecap="round" />
                  <path d="M24 6 L28 9 M28 9 L32 11" stroke="#FFFFFF" strokeWidth="1.8" strokeLinecap="round" />
                  <path
                    d="M0 19 L46 19 C47 23, 44 25, 40 25 L3 25 C0 25, -1 22, 0 19 Z"
                    fill="#FFFFFF"
                    stroke="#061226"
                    strokeWidth="1.8"
                    strokeLinejoin="round"
                  />
                  <path d="M2 24 L43 24" stroke="#061226" strokeWidth="2.8" strokeLinecap="round" />
                </g>
              </g>
            </g>

            {/* 3. KAKI DEPAN */}
            <g transform="translate(252, 286)">
              <g className="joint-pivot leg-front">
                <path
                  d="M-14 0 C-8 18, 0 34, 6 47 C12 61, 16 73, 19 84 L52 81 C49 68, 44 54, 38 42 C32 28, 27 14, 21 2 Z"
                  fill="url(#silatPantsGrad)"
                  stroke="#061226"
                  strokeWidth="2.1"
                  strokeLinejoin="round"
                />
                <path d="M6 10 C12 24, 19 36, 23 47 C27 59, 31 69, 33 78" fill="none" stroke="#285CA8" strokeWidth="2.2" opacity="0.5" strokeLinecap="round" />
                <path d="M8 46 Q21 51 35 44 M11 53 Q23 57 35 50" fill="none" stroke="#040D1F" strokeWidth="1.6" opacity="0.6" strokeLinecap="round" />
                <path d="M18 79 L51 76 L52 81 L19 84 Z" fill="url(#whiteTrimGrad)" stroke="#061226" strokeWidth="1.6" strokeLinejoin="round" />
                <path
                  d="M23 84 C24 89, 25 93, 25 97 L47 95 C47 90, 46 86, 45 82 Z"
                  fill="#FFFFFF"
                  stroke="#061226"
                  strokeWidth="1.8"
                  strokeLinejoin="round"
                />
                <g transform="translate(21, 93)">
                  <path
                    d="M3 2 L24 1 C30 5, 36 9, 46 11 C50 12, 51 18, 47 21 L2 21 C-2 19, -2 10, 3 2 Z"
                    fill="url(#shoeNavyGrad)"
                    stroke="#061226"
                    strokeWidth="2"
                    strokeLinejoin="round"
                  />
                  <path d="M38 10 C44 11, 50 13, 49 19 L37 19 Z" fill="#FFFFFF" stroke="#061226" strokeWidth="1.4" />
                  <path d="M10 13 Q22 10 34 15" fill="none" stroke="#E60012" strokeWidth="2.8" strokeLinecap="round" />
                  <path d="M25 5 L29 8 M29 8 L34 10" stroke="#FFFFFF" strokeWidth="1.8" strokeLinecap="round" />
                  <path
                    d="M0 19 L50 19 C51 23, 48 25, 43 25 L3 25 C0 25, -1 22, 0 19 Z"
                    fill="#FFFFFF"
                    stroke="#061226"
                    strokeWidth="1.8"
                    strokeLinejoin="round"
                  />
                  <path d="M2 24 L47 24" stroke="#061226" strokeWidth="2.8" strokeLinecap="round" />
                </g>
              </g>
            </g>

            {/* 4. TORSO, KEPALA & LENGAN KANAN */}
            <g className="anim-part torso-group">
              <g>
                <path
                  d="M198 274 L191 304 Q240 312 288 302 L282 274 Z"
                  fill="url(#silatNavyGrad)"
                  stroke="#061226"
                  strokeWidth="2.2"
                  strokeLinejoin="round"
                />
                <path d="M238 282 L236 306" stroke="#061226" strokeWidth="1.8" opacity="0.65" />
                <path d="M192 300 Q240 308 287 298" fill="none" stroke="#FFFFFF" strokeWidth="2.5" opacity="0.95" />

                <path
                  d="M201 198 Q240 188 279 200 L282 280 Q244 288 198 278 Z"
                  fill="url(#silatNavyGrad)"
                  stroke="#061226"
                  strokeWidth="2.2"
                  strokeLinejoin="round"
                />

                <path d="M201 198 L219 195 L217 278 L198 278 Z" fill="#061226" opacity="0.42" />
                <path d="M208 242 Q226 248 242 244" fill="none" stroke="#1E4B94" strokeWidth="1.8" opacity="0.45" strokeLinecap="round" />

                <path d="M227 192 L247 224 L265 194 Z" fill="url(#skinLimbGrad)" stroke="#061226" strokeWidth="1.8" strokeLinejoin="round" />

                <path
                  d="M220 194 L248 232 L239 272 L229 271 L239 232 L212 198 Z"
                  fill="url(#whiteTrimGrad)"
                  stroke="#061226"
                  strokeWidth="2"
                  strokeLinejoin="round"
                />
                <path
                  d="M270 196 L248 232 L255 238 L277 200 Z"
                  fill="url(#whiteTrimGrad)"
                  stroke="#061226"
                  strokeWidth="2"
                  strokeLinejoin="round"
                />

                {/* LENCANA LOGO RESMI BRAND "Record" */}
                <g transform="translate(263, 238)">
                  <rect x="-15.5" y="-8.5" width="32" height="17" rx="4.5" fill="#FFFFFF" stroke="#061226" strokeWidth="1.5" />
                  <g transform="translate(-13, -4.5) scale(0.18)">
                    <path d="M0 44 C14 14, 44 2, 74 2 C50 10, 30 22, 18 44 Z" fill="#0B1F3A" />
                    <path d="M38 24 C50 12, 62 6, 74 3 C64 11, 58 17, 56 22 C66 26, 72 34, 76 44 L56 44 C52 34, 46 28, 38 24 Z" fill="#E60012" />
                  </g>
                  <text
                    x="1.5"
                    y="2.8"
                    fontFamily="'Segoe UI', system-ui, -apple-system, sans-serif"
                    fontWeight="900"
                    fontSize="4.9"
                    letterSpacing="-0.1"
                    fill="#0B1F3A"
                  >
                    Record
                  </text>
                </g>

                {/* SABUK PENCAK SILAT PUTIH */}
                <g>
                  <path
                    className="anim-part belt-tail-left"
                    d="M235 274 L217 316 L232 319 L246 277 Z"
                    fill="url(#whiteTrimGrad)"
                    stroke="#061226"
                    strokeWidth="2"
                    strokeLinejoin="round"
                  />
                  <path
                    className="anim-part belt-tail-right"
                    d="M250 272 Q284 282 314 268 L310 281 Q278 295 245 283 Z"
                    fill="url(#whiteTrimGrad)"
                    stroke="#061226"
                    strokeWidth="2"
                    strokeLinejoin="round"
                  />
                  <path
                    d="M197 265 Q240 272 283 265 L283 280 Q240 287 197 280 Z"
                    fill="#FFFFFF"
                    stroke="#061226"
                    strokeWidth="2.1"
                    strokeLinejoin="round"
                  />
                  <path d="M200 273 Q240 279 280 273" fill="none" stroke="#CBD5E1" strokeWidth="1.5" />
                  <rect x="234" y="263" width="20" height="20" rx="5.5" fill="#FFFFFF" stroke="#061226" strokeWidth="2.1" />
                  <path d="M238 273 L250 273" stroke="#CBD5E1" strokeWidth="1.5" strokeLinecap="round" />
                </g>
              </g>

              {/* KEPALA */}
              <g className="anim-part head-group">
                <rect x="232" y="177" width="22" height="20" rx="8" fill="#E4A076" stroke="#061226" strokeWidth="2" />

                <path
                  className="anim-part hair-bounce"
                  d="M194 142 C188 122, 192 92, 214 78 C236 66, 270 70, 286 92 C294 104, 294 124, 289 140 L278 148 L200 154 Z"
                  fill="url(#hairShadowGrad)"
                  stroke="#061226"
                  strokeWidth="2"
                  strokeLinejoin="round"
                />

                <ellipse cx="286" cy="147" rx="5.5" ry="9" fill="#E4A076" stroke="#061226" strokeWidth="1.8" />

                <path
                  d="M198 134 C196 102, 212 78, 244 78 C274 78, 290 100, 288 132 C288 152, 284 170, 272 180 C258 190, 232 190, 216 179 C204 170, 199 152, 198 134 Z"
                  fill="url(#skinHeadGrad)"
                  stroke="#061226"
                  strokeWidth="2.2"
                  strokeLinejoin="round"
                />

                <ellipse cx="196" cy="148" rx="9.5" ry="12" fill="url(#skinHeadGrad)" stroke="#061226" strokeWidth="2.1" />
                <path d="M194 143 Q200 148 194 154" fill="none" stroke="#B67652" strokeWidth="1.8" strokeLinecap="round" />

                <path d="M224 182 Q248 188 270 179" fill="none" stroke="#D9926A" strokeWidth="3" strokeLinecap="round" opacity="0.55" />

                <ellipse cx="222" cy="159" rx="8.5" ry="4.5" fill="#F28B82" opacity="0.48" />
                <ellipse cx="277" cy="157" rx="7.5" ry="4" fill="#F28B82" opacity="0.45" />

                <path className="anim-part eyebrow-left" d="M225 129 Q236 124 246 128" fill="none" stroke="#1E293B" strokeWidth="2.8" strokeLinecap="round" />
                <path className="anim-part eyebrow-right" d="M262 128 Q272 124 281 128" fill="none" stroke="#1E293B" strokeWidth="2.8" strokeLinecap="round" />

                {/* Mata Kiri */}
                <g>
                  <g clipPath="url(#eyeClipLeft)">
                    <ellipse cx="236" cy="144" rx="9" ry="11.2" fill="#FFFFFF" />
                    <circle cx="238" cy="144.5" r="6.4" fill="url(#irisGrad)" />
                    <circle cx="238.5" cy="144.5" r="3.1" fill="#0B0F19" />
                    <circle cx="235" cy="140.5" r="2.4" fill="#FFFFFF" />
                    <circle cx="241" cy="147.8" r="1.15" fill="#FFFFFF" />
                    <rect className="anim-part eyelid-upper" x="224" y="131" width="24" height="26" fill="#F7C29E" stroke="#061226" strokeWidth="2" />
                  </g>
                  <ellipse cx="236" cy="144" rx="9" ry="11.2" fill="none" stroke="#061226" strokeWidth="2.2" />
                  <path className="anim-part eyelash-closed" d="M227 146 Q236 152 245 146" fill="none" stroke="#061226" strokeWidth="2.6" strokeLinecap="round" />
                </g>

                {/* Mata Kanan */}
                <g>
                  <g clipPath="url(#eyeClipRight)">
                    <ellipse cx="272" cy="143" rx="8.4" ry="10.8" fill="#FFFFFF" />
                    <circle cx="273.5" cy="143.5" r="6" fill="url(#irisGrad)" />
                    <circle cx="274" cy="143.5" r="2.9" fill="#0B0F19" />
                    <circle cx="270.8" cy="139.8" r="2.2" fill="#FFFFFF" />
                    <circle cx="276.2" cy="146.8" r="1.1" fill="#FFFFFF" />
                    <rect className="anim-part eyelid-upper" x="261" y="130" width="23" height="26" fill="#F7C29E" stroke="#061226" strokeWidth="2" />
                  </g>
                  <ellipse cx="272" cy="143" rx="8.4" ry="10.8" fill="none" stroke="#061226" strokeWidth="2.2" />
                  <path className="anim-part eyelash-closed" d="M263.5 145 Q272 151 280.5 145" fill="none" stroke="#061226" strokeWidth="2.6" strokeLinecap="round" />
                </g>

                <path d="M256 149 Q259 152 256 154.5" fill="none" stroke="#9C6040" strokeWidth="2" strokeLinecap="round" />

                <g className="anim-part mouth-anim">
                  <path
                    d="M239 161 Q255 158 270 161 Q271 178 254 179 Q238 178 239 161 Z"
                    fill="#78222B"
                    stroke="#061226"
                    strokeWidth="2.2"
                    strokeLinejoin="round"
                  />
                  <path d="M241.5 161.5 Q255 159.5 267.5 161.5 L266.5 166 Q255 164.5 242.5 166 Z" fill="#FFFFFF" />
                  <path d="M245 173.5 Q254.5 168 264 173.5 Q254.5 178.5 245 173.5 Z" fill="#EC6D78" />
                </g>

                <g className="anim-part hair-bounce">
                  <path
                    d="M206 116 Q232 110 258 115 Q274 111 286 118 L284 124 Q264 117 242 121 Q218 118 206 124 Z"
                    fill="#D48D64"
                    opacity="0.34"
                  />
                  <path
                    d="M196 142 C191 120, 195 89, 217 75 C234 64, 259 66, 275 76 C289 85, 294 103, 290 125 C287 116, 281 110, 274 109 C266 107, 254 105, 238 108 C224 110, 214 116, 208 126 C205 132, 204 140, 203 147 L196 142 Z"
                    fill="url(#hairBaseGrad)"
                    stroke="#061226"
                    strokeWidth="2.1"
                    strokeLinejoin="round"
                  />
                  <g className="anim-part hair-bangs-sway">
                    <path
                      d="M210 108 C224 94, 246 92, 266 100 C278 105, 286 113, 288 123 C283 116, 276 112, 268 113 C271 119, 268 124, 261 125 C259 116, 251 110, 240 111 C244 118, 240 124, 230 126 C228 117, 220 113, 212 117 Z"
                      fill="url(#hairBaseGrad)"
                      stroke="#061226"
                      strokeWidth="2"
                      strokeLinejoin="round"
                    />
                  </g>
                  <path d="M222 84 Q244 80 268 91" fill="none" stroke="#0D1422" strokeWidth="1.8" strokeLinecap="round" opacity="0.7" />
                  <path d="M206 106 Q224 94 248 96" fill="none" stroke="#0D1422" strokeWidth="1.5" strokeLinecap="round" opacity="0.6" />
                  <path d="M213 94 Q236 82 265 89" fill="none" stroke="url(#hairSheenGrad)" strokeWidth="5.5" strokeLinecap="round" />
                  <path d="M220 104 Q240 95 262 101" fill="none" stroke="url(#hairSheenGrad)" strokeWidth="2.8" strokeLinecap="round" />
                </g>
              </g>

              {/* 5. LENGAN KANAN */}
              <g transform="translate(208, 214)">
                <g className="joint-pivot right-arm-upper">
                  <path d="M-11 -6 L-12 46 L12 46 L11 -6 Z" fill="url(#silatNavyGrad)" stroke="#061226" strokeWidth="2.2" strokeLinejoin="round" />
                  <path d="M0 4 L0 38" fill="none" stroke="#285CA8" strokeWidth="2.2" strokeLinecap="round" opacity="0.5" />
                  <g transform="translate(0, 44)">
                    <g className="joint-pivot right-arm-forearm">
                      <path d="M-12 -3 L12 -3 L12 8 L-12 8 Z" fill="url(#whiteTrimGrad)" stroke="#061226" strokeWidth="1.9" strokeLinejoin="round" />
                      <path d="M-9 8 L-7 48 L7 48 L9 8 Z" fill="url(#skinLimbGrad)" stroke="#061226" strokeWidth="2.1" strokeLinejoin="round" />
                      <rect x="-8.5" y="34" width="17" height="10" rx="2" fill="#0B1F3A" stroke="#061226" strokeWidth="1.8" />
                      <line x1="-8" y1="39" x2="8" y2="39" stroke="#E60012" strokeWidth="2.6" />
                      <ellipse cx="0" cy="56" rx="12" ry="13" fill="url(#skinLimbGrad)" stroke="#061226" strokeWidth="2.1" />
                      <path d="M-7 54 Q0 59 7 54 M-6 60 Q0 64 6 60" fill="none" stroke="#8C5332" strokeWidth="1.6" strokeLinecap="round" />
                    </g>
                  </g>
                </g>
              </g>
            </g>
          </g>

          {/* EFEK LINTASAN PUKULAN & GELOMBANG KEJUT */}
          <path className="punch-swoosh" d="M272 240 L394 238" fill="none" stroke="#0B1F3A" strokeWidth="5" strokeLinecap="round" opacity="0" />
          <circle className="anim-part impact-ring" cx="404" cy="238" r="34" fill="none" stroke="#E60012" strokeWidth="4" opacity="0" />
          <g className="anim-part impact-flash" stroke="#0B1F3A" strokeWidth="2.6" strokeLinecap="round" opacity="0">
            <line x1="404" y1="202" x2="404" y2="188" />
            <line x1="432" y1="214" x2="444" y2="204" />
            <line x1="438" y1="238" x2="454" y2="238" />
            <line x1="432" y1="262" x2="444" y2="272" />
            <line x1="404" y1="274" x2="404" y2="288" />
          </g>

          {/* PAPAN KAYU REALISTIS */}
          <g>
            <g className="anim-part board-top-half">
              <path d="M409 168 L421 172 L421 238 L409 235 Z" fill="url(#woodSideGrad)" stroke="#5A3614" strokeWidth="1.8" strokeLinejoin="round" />
              <path
                d="M393 168 L409 168 L409 235 L403 241 L397 234 L393 239 Z"
                fill="url(#woodFaceGrad)"
                stroke="#5A3614"
                strokeWidth="2"
                strokeLinejoin="round"
              />
              <path d="M398 174 Q401 198 398 228 M404 172 Q406 202 403 233" fill="none" stroke="#9C6833" strokeWidth="1.2" opacity="0.55" />
            </g>

            <g className="anim-part board-bottom-half">
              <path d="M409 235 L421 238 L421 304 L409 308 Z" fill="url(#woodSideGrad)" stroke="#5A3614" strokeWidth="1.8" strokeLinejoin="round" />
              <path
                d="M393 239 L397 234 L403 241 L409 235 L409 308 L393 308 Z"
                fill="url(#woodFaceGrad)"
                stroke="#5A3614"
                strokeWidth="2"
                strokeLinejoin="round"
              />
              <path d="M398 242 Q401 270 398 302 M404 244 Q406 274 404 304" fill="none" stroke="#9C6833" strokeWidth="1.2" opacity="0.55" />
            </g>

            <path
              className="board-crack"
              d="M392 239 L397 234 L403 241 L410 235 L422 238"
              fill="none"
              stroke="#FFFBEB"
              strokeWidth="3"
              strokeLinecap="round"
              strokeLinejoin="round"
              opacity="0"
            />

            <polygon className="anim-part splinter-1" points="406,232 418,228 414,236" fill="#D4A064" stroke="#5A3614" strokeWidth="1.2" opacity="0" />
            <polygon className="anim-part splinter-2" points="408,242 420,246 412,250" fill="#E5B982" stroke="#5A3614" strokeWidth="1.2" opacity="0" />
            <polygon className="anim-part splinter-3" points="402,226 410,218 408,228" fill="#B88146" stroke="#5A3614" strokeWidth="1.1" opacity="0" />
            <polygon className="anim-part splinter-4" points="404,248 412,256 406,258" fill="#D4A064" stroke="#5A3614" strokeWidth="1.1" opacity="0" />
            <polygon className="anim-part splinter-5" points="412,236 424,235 418,241" fill="#E5B982" stroke="#5A3614" strokeWidth="1.1" opacity="0" />
            <polygon className="anim-part splinter-6" points="396,232 402,226 400,235" fill="#B88146" stroke="#5A3614" strokeWidth="1.1" opacity="0" />
          </g>

          {/* TIPOGRAFI KINETIK "Tunggu ya!" */}
          <g className="anim-part shout-wrapper">
            <g className="anim-part shout-waves" fill="none" strokeLinecap="round">
              <path d="M402 106 Q412 94 406 80" stroke="#0B1F3A" strokeWidth="3.2" />
              <path d="M415 112 Q429 94 420 73" stroke="#E60012" strokeWidth="3.2" />
              <line x1="674" y1="68" x2="690" y2="56" stroke="#E60012" strokeWidth="3.4" />
              <line x1="680" y1="86" x2="698" y2="84" stroke="#0B1F3A" strokeWidth="3.2" />
              <line x1="674" y1="104" x2="688" y2="114" stroke="#0B1F3A" strokeWidth="3" />
            </g>

            <g transform="rotate(-2 554 96)">
              <text
                className="anim-part word-tunggu"
                x="584"
                y="104"
                textAnchor="end"
                fontFamily="'Segoe UI', system-ui, -apple-system, sans-serif"
                fontWeight="900"
                fontSize="38"
                letterSpacing="-0.8"
                fill="#0B1F3A"
              >
                Tunggu
              </text>
              <text
                className="anim-part word-ya"
                x="594"
                y="104"
                textAnchor="start"
                fontFamily="'Segoe UI', system-ui, -apple-system, sans-serif"
                fontWeight="900"
                fontSize="38"
                letterSpacing="0.2"
                fill="#E60012"
              >
                ya!
              </text>
            </g>
          </g>
        </svg>
      </div>
    </div>
  );
}

export function MenuLoadingSkeleton() {
  return (
    <div className="space-y-5 animate-pulse" aria-hidden="true">
      {/* Header card skeleton */}
      <div className="rounded-2xl border border-slate-200 bg-white p-5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div className="space-y-2.5">
          <div className="h-6 w-52 rounded-lg bg-slate-200" />
          <div className="h-3.5 w-80 max-w-full rounded bg-slate-100" />
        </div>
        <div className="flex items-center gap-2">
          <div className="h-9 w-28 rounded-xl bg-slate-200" />
          <div className="h-9 w-32 rounded-xl bg-slate-200" />
        </div>
      </div>

      {/* KPI cards skeleton */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        {[0, 1, 2, 3].map((idx) => (
          <div key={idx} className="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
            <div className="flex items-center justify-between">
              <div className="h-3 w-24 rounded bg-slate-200" />
              <div className="h-7 w-7 rounded-lg bg-slate-100" />
            </div>
            <div className="h-7 w-28 rounded-lg bg-slate-200" />
            <div className="h-3 w-36 rounded bg-slate-100" />
          </div>
        ))}
      </div>

      {/* Filter & table skeleton */}
      <div className="rounded-2xl border border-slate-200 bg-white overflow-hidden">
        <div className="border-b border-slate-100 p-4 flex flex-wrap items-center gap-2.5">
          <div className="h-9 w-56 rounded-xl bg-slate-100" />
          <div className="h-8 w-24 rounded-full bg-slate-100" />
          <div className="h-8 w-24 rounded-full bg-slate-100" />
          <div className="h-8 w-24 rounded-full bg-slate-100" />
        </div>
        <div className="divide-y divide-slate-100">
          {[0, 1, 2, 3, 4, 5].map((row) => (
            <div key={row} className="p-4 flex items-center justify-between gap-4">
              <div className="flex items-center gap-3 flex-1 min-w-0">
                <div className="h-11 w-11 rounded-xl bg-slate-200 shrink-0" />
                <div className="space-y-2 flex-1 min-w-0">
                  <div className="h-4 w-64 max-w-full rounded bg-slate-200" />
                  <div className="h-3 w-44 max-w-full rounded bg-slate-100" />
                </div>
              </div>
              <div className="hidden md:flex items-center gap-4">
                <div className="h-6 w-24 rounded-full bg-slate-100" />
                <div className="h-4 w-24 rounded bg-slate-200" />
                <div className="h-8 w-24 rounded-xl bg-slate-200" />
              </div>
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}
