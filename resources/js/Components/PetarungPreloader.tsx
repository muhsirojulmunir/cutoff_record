import React from 'react';

interface PetarungPreloaderProps {
  visible: boolean;
}

const PETARUNG_CSS = `
.petarung-stage {
  position: relative;
  width: min(95vw, 780px);
  aspect-ratio: 680 / 460;
  display: flex;
  align-items: center;
  justify-content: center;
  background: radial-gradient(circle at 50% 52%, rgba(255, 255, 255, 0.72) 0%, rgba(255, 255, 255, 0.28) 54%, transparent 78%);
  border-radius: 9999px;
  filter: drop-shadow(0 16px 36px rgba(8, 32, 70, 0.16));
}
.petarung-svg { width: 100%; height: 100%; display: block; overflow: visible; }
.petarung-svg .anim-part { transform-box: fill-box; will-change: transform, opacity; }
.petarung-svg .joint-pivot { transform-origin: 0 0; will-change: transform; }
.petarung-svg .floor-shadow { transform-origin: 50% 50%; animation: prShadowFootwork 2.8s cubic-bezier(0.4, 0, 0.2, 1) infinite; }
@keyframes prShadowFootwork {
  0%, 100% { transform: translateX(0px) scaleX(1); opacity: 0.24; }
  12% { transform: translateX(6px) scaleX(1.06); opacity: 0.28; }
  24% { transform: translateX(-4px) scaleX(0.96); opacity: 0.20; }
  36% { transform: translateX(8px) scaleX(1.08); opacity: 0.30; }
  50%, 78% { transform: translateX(2px) scaleX(1.02); opacity: 0.25; }
  90% { transform: translateX(-2px) scaleX(0.98); opacity: 0.22; }
}
.petarung-svg .floor-ripple-1 { transform-origin: 50% 50%; animation: prFloorRipple1 2.8s ease-out infinite; }
.petarung-svg .floor-ripple-2 { transform-origin: 50% 50%; animation: prFloorRipple2 2.8s ease-out infinite; }
@keyframes prFloorRipple1 {
  0%, 8% { opacity: 0; transform: scale(0.4); }
  14% { opacity: 0.55; transform: scale(0.75); }
  30% { opacity: 0; transform: scale(1.32); }
  34%, 100% { opacity: 0; transform: scale(0.4); }
}
@keyframes prFloorRipple2 {
  0%, 34% { opacity: 0; transform: scale(0.45); }
  42% { opacity: 0.6; transform: scale(0.8); }
  62% { opacity: 0; transform: scale(1.38); }
  66%, 100% { opacity: 0; transform: scale(0.45); }
}
.petarung-svg .fighter-root { transform-origin: 50% 96%; animation: prFighterFootwork 2.8s cubic-bezier(0.37, 0, 0.22, 1) infinite; }
@keyframes prFighterFootwork {
  0%, 100% { transform: translate(0px, 0px) rotate(0deg); }
  10% { transform: translate(6px, 4px) rotate(1.2deg); }
  20% { transform: translate(-4px, -3px) rotate(-1deg); }
  30% { transform: translate(8px, 3px) rotate(1.8deg); }
  42% { transform: translate(2px, -2px) rotate(-0.8deg); }
  56% { transform: translate(2px, 1px) rotate(0deg); }
  76% { transform: translate(1px, -1px) rotate(-0.4deg); }
  90% { transform: translate(-2px, 2px) rotate(0.5deg); }
}
.petarung-svg .torso-group { transform-origin: 50% 85%; animation: prTorsoDynamic 2.8s cubic-bezier(0.37, 0, 0.22, 1) infinite; }
@keyframes prTorsoDynamic {
  0%, 100% { transform: rotate(0deg) translateY(0px); }
  12% { transform: rotate(3.5deg) translateY(2px); }
  22% { transform: rotate(-2deg) translateY(-1px); }
  32% { transform: rotate(4.2deg) translateY(1px); }
  44%, 78% { transform: rotate(-1.5deg) translateY(-2px); }
  90% { transform: rotate(1deg) translateY(1px); }
}
.petarung-svg .leg-front { animation: prLegFrontFlex 2.8s ease-in-out infinite; }
.petarung-svg .leg-back { animation: prLegBackFlex 2.8s ease-in-out infinite; }
@keyframes prLegFrontFlex {
  0%, 100% { transform: rotate(0deg); }
  12% { transform: rotate(-4deg) translateY(2px); }
  22% { transform: rotate(2deg) translateY(-2px); }
  32% { transform: rotate(-5deg) translateY(2px); }
  44%, 78% { transform: rotate(-1.5deg) translateY(0px); }
}
@keyframes prLegBackFlex {
  0%, 100% { transform: rotate(0deg); }
  12% { transform: rotate(3deg); }
  22% { transform: rotate(-2deg) translateY(-2px); }
  32% { transform: rotate(4deg); }
  44%, 78% { transform: rotate(1deg); }
}
.petarung-svg .lead-arm-upper { animation: prLeadArmUpperAnim 2.8s cubic-bezier(0.22, 1, 0.36, 1) infinite; }
.petarung-svg .lead-arm-forearm { animation: prLeadArmForearmAnim 2.8s cubic-bezier(0.22, 1, 0.36, 1) infinite; }
@keyframes prLeadArmUpperAnim {
  0%, 100% { transform: rotate(0deg); }
  10% { transform: rotate(-38deg) translate(6px, -4px); }
  20% { transform: rotate(4deg); }
  30% { transform: rotate(-44deg) translate(9px, -6px); }
  42%, 80% { transform: rotate(10deg) translate(-2px, 2px); }
  92% { transform: rotate(2deg); }
}
@keyframes prLeadArmForearmAnim {
  0%, 100% { transform: rotate(0deg); }
  10% { transform: rotate(44deg); }
  20% { transform: rotate(-8deg); }
  30% { transform: rotate(48deg); }
  42%, 80% { transform: rotate(-22deg); }
  92% { transform: rotate(-4deg); }
}
.petarung-svg .rear-arm-upper { animation: prRearArmUpperAnim 2.8s cubic-bezier(0.22, 1, 0.36, 1) infinite; }
.petarung-svg .rear-arm-forearm { animation: prRearArmForearmAnim 2.8s cubic-bezier(0.22, 1, 0.36, 1) infinite; }
@keyframes prRearArmUpperAnim {
  0%, 100% { transform: rotate(0deg); }
  12% { transform: rotate(12deg); }
  24% { transform: rotate(-8deg); }
  34% { transform: rotate(14deg); }
  46% { transform: rotate(-48deg) translate(4px, -6px); }
  56% { transform: rotate(-56deg) translate(6px, -8px); }
  68% { transform: rotate(-46deg) translate(4px, -5px); }
  80% { transform: rotate(-44deg) translate(3px, -4px); }
  92% { transform: rotate(-6deg); }
}
@keyframes prRearArmForearmAnim {
  0%, 100% { transform: rotate(0deg); }
  12% { transform: rotate(-10deg); }
  34% { transform: rotate(-12deg); }
  46% { transform: rotate(-24deg); }
  56% { transform: rotate(-30deg); }
  78% { transform: rotate(-22deg); }
  92% { transform: rotate(-4deg); }
}
.petarung-svg .head-group { transform-origin: 50% 88%; animation: prHeadDynamic 2.8s cubic-bezier(0.34, 1.4, 0.64, 1) infinite; }
@keyframes prHeadDynamic {
  0%, 100% { transform: rotate(0deg) translateY(0px); }
  12% { transform: rotate(4deg) translateY(1px); }
  22% { transform: rotate(-2deg) translateY(-1px); }
  32% { transform: rotate(5deg) translateY(1px); }
  45% { transform: rotate(-5deg) translateY(-3px); }
  58% { transform: rotate(-7deg) translateY(-4px); }
  76% { transform: rotate(-4deg) translateY(-2px); }
  90% { transform: rotate(1deg) translateY(0px); }
}
.petarung-svg .hair-tuft-front { transform-origin: 20% 80%; animation: prHairWindFront 1.4s ease-in-out infinite alternate; }
.petarung-svg .hair-tuft-back { transform-origin: 85% 50%; animation: prHairWindBack 1.2s ease-in-out infinite alternate; }
@keyframes prHairWindFront {
  0% { transform: rotate(-3deg) translateY(0px); }
  100% { transform: rotate(5deg) translateY(-1.5px); }
}
@keyframes prHairWindBack {
  0% { transform: rotate(4deg) scaleX(0.98); }
  100% { transform: rotate(-6deg) scaleX(1.04); }
}
.petarung-svg .tie-flutter { transform-origin: 50% 5%; animation: prTieDynamic 2.8s ease-in-out infinite; }
@keyframes prTieDynamic {
  0%, 100% { transform: rotate(-6deg); }
  12% { transform: rotate(-16deg) scaleY(1.02); }
  22% { transform: rotate(4deg); }
  32% { transform: rotate(-18deg) scaleY(1.03); }
  48% { transform: rotate(8deg); }
  62% { transform: rotate(-4deg); }
  78% { transform: rotate(6deg); }
}
.petarung-svg .eyelid-top { transform-origin: 50% 0%; animation: prNaturalBlink 3.6s ease-in-out infinite; }
.petarung-svg .lash-closed { animation: prClosedLashOpacity 3.6s ease-in-out infinite; }
@keyframes prNaturalBlink {
  0%, 46% { transform: scaleY(0.04); }
  48.5% { transform: scaleY(1.08); }
  51.5%, 88% { transform: scaleY(0.04); }
  90.5% { transform: scaleY(1.08); }
  93.5%, 100% { transform: scaleY(0.04); }
}
@keyframes prClosedLashOpacity {
  0%, 47% { opacity: 0; }
  48.5% { opacity: 1; }
  50.5%, 89% { opacity: 0; }
  90.5% { opacity: 1; }
  92.5%, 100% { opacity: 0; }
}
.petarung-svg .mouth-anim { transform-origin: 50% 25%; animation: prMouthTalkSync 2.8s ease-in-out infinite; }
@keyframes prMouthTalkSync {
  0%, 38% { transform: scaleY(0.28) scaleX(0.92); }
  45% { transform: scaleY(1.18) scaleX(1.08); }
  52% { transform: scaleY(0.68) scaleX(0.96); }
  59% { transform: scaleY(1.28) scaleX(1.12); }
  72% { transform: scaleY(1.06) scaleX(1.04); }
  82% { transform: scaleY(0.40) scaleX(0.95); }
  90%, 100% { transform: scaleY(0.28) scaleX(0.92); }
}
.petarung-svg .jab-swoosh-red { transform-origin: 10% 50%; animation: prJabSwoosh1 2.8s ease-out infinite; }
.petarung-svg .jab-swoosh-navy { transform-origin: 10% 50%; animation: prJabSwoosh2 2.8s ease-out infinite; }
@keyframes prJabSwoosh1 {
  0%, 6% { opacity: 0; transform: translateX(-18px) scaleX(0.3); }
  11% { opacity: 0.95; transform: translateX(8px) scaleX(1.08); }
  19%, 100% { opacity: 0; transform: translateX(26px) scaleX(0.6); }
}
@keyframes prJabSwoosh2 {
  0%, 26% { opacity: 0; transform: translateX(-18px) scaleX(0.3); }
  31% { opacity: 0.92; transform: translateX(12px) scaleX(1.12); }
  39%, 100% { opacity: 0; transform: translateX(30px) scaleX(0.6); }
}
.petarung-svg .kinetic-arc-navy { stroke-dasharray: 190 420; animation: prKineticFlowNavy 2.8s cubic-bezier(0.4, 0, 0.2, 1) infinite; }
.petarung-svg .kinetic-arc-red { stroke-dasharray: 140 420; animation: prKineticFlowRed 2.8s cubic-bezier(0.4, 0, 0.2, 1) infinite; }
@keyframes prKineticFlowNavy {
  0% { stroke-dashoffset: 380; opacity: 0.15; }
  35% { stroke-dashoffset: 120; opacity: 0.85; }
  70% { stroke-dashoffset: -120; opacity: 0.45; }
  100% { stroke-dashoffset: -230; opacity: 0.15; }
}
@keyframes prKineticFlowRed {
  0% { stroke-dashoffset: 320; opacity: 0.1; }
  40% { stroke-dashoffset: 60; opacity: 0.9; }
  75% { stroke-dashoffset: -160; opacity: 0.35; }
  100% { stroke-dashoffset: -240; opacity: 0.1; }
}
.petarung-svg .kinetic-word-tunggu { transform-origin: 0% 60%; animation: prKineticTunggu 2.8s cubic-bezier(0.22, 1, 0.36, 1) infinite; }
.petarung-svg .kinetic-word-ya { transform-origin: 0% 60%; animation: prKineticYa 2.8s cubic-bezier(0.22, 1, 0.36, 1) infinite; }
.petarung-svg .kinetic-underline { transform-origin: 0% 50%; animation: prKineticLine 2.8s cubic-bezier(0.22, 1, 0.36, 1) infinite; }
.petarung-svg .sound-wave-1 { transform-origin: 0% 50%; animation: prSoundWave1 2.8s ease-out infinite; }
.petarung-svg .sound-wave-2 { transform-origin: 0% 50%; animation: prSoundWave2 2.8s ease-out infinite; }
.petarung-svg .sound-wave-3 { transform-origin: 0% 50%; animation: prSoundWave3 2.8s ease-out infinite; }
@keyframes prKineticTunggu {
  0%, 40% { opacity: 0; transform: translate(-22px, 10px) scale(0.82) skewX(-6deg); }
  47% { opacity: 1; transform: translate(3px, -2px) scale(1.06) skewX(0deg); }
  53%, 79% { opacity: 1; transform: translate(0px, 0px) scale(1) skewX(0deg); }
  88%, 100% { opacity: 0; transform: translate(12px, -6px) scale(0.92); }
}
@keyframes prKineticYa {
  0%, 46% { opacity: 0; transform: translate(-16px, 12px) scale(0.76) rotate(-5deg); }
  54% { opacity: 1; transform: translate(4px, -3px) scale(1.12) rotate(2deg); }
  60%, 79% { opacity: 1; transform: translate(0px, 0px) scale(1) rotate(0deg); }
  88%, 100% { opacity: 0; transform: translate(14px, -6px) scale(0.92); }
}
@keyframes prKineticLine {
  0%, 43% { opacity: 0; transform: scaleX(0); }
  54% { opacity: 1; transform: scaleX(1.04); }
  60%, 79% { opacity: 1; transform: scaleX(1); }
  88%, 100% { opacity: 0; transform: scaleX(0.3) translateX(40px); }
}
@keyframes prSoundWave1 {
  0%, 42% { opacity: 0; transform: scale(0.5); }
  48% { opacity: 1; transform: scale(1.08); }
  60% { opacity: 0.85; transform: scale(1); }
  82%, 100% { opacity: 0; transform: scale(1.15); }
}
@keyframes prSoundWave2 {
  0%, 45% { opacity: 0; transform: scale(0.5); }
  52% { opacity: 0.95; transform: scale(1.1); }
  64% { opacity: 0.75; transform: scale(1); }
  84%, 100% { opacity: 0; transform: scale(1.2); }
}
@keyframes prSoundWave3 {
  0%, 48% { opacity: 0; transform: scale(0.5); }
  56% { opacity: 0.85; transform: scale(1.12); }
  68% { opacity: 0.6; transform: scale(1); }
  86%, 100% { opacity: 0; transform: scale(1.25); }
}
`;

export function PetarungPreloader({ visible }: PetarungPreloaderProps) {
  if (!visible) return null;

  return (
    <div
      role="status"
      aria-live="polite"
      aria-label="Memuat halaman..."
      className="fixed inset-0 z-[9999] flex items-center justify-center bg-slate-900/20 backdrop-blur-md p-4 select-none pointer-events-auto"
    >
      <style>{PETARUNG_CSS}</style>
      <div className="petarung-stage">
        <svg
          className="petarung-svg"
          viewBox="0 0 680 460"
          xmlns="http://www.w3.org/2000/svg"
          role="img"
          aria-label="Animasi Preloader Petarung Record"
        >
          <defs>
            <clipPath id="prEyeClipFar">
              <ellipse cx="268" cy="146" rx="6.2" ry="8.2" />
            </clipPath>
            <clipPath id="prEyeClipNear">
              <ellipse cx="239" cy="147" rx="7.6" ry="8.8" />
            </clipPath>
            <radialGradient id="prSkinFace3D" cx="55%" cy="38%" r="62%">
              <stop offset="0%" stopColor="#FFE4CD" />
              <stop offset="62%" stopColor="#F6C19A" />
              <stop offset="100%" stopColor="#DA986F" />
            </radialGradient>
            <linearGradient id="prSkinLimb3D" x1="0%" y1="0%" x2="100%" y2="100%">
              <stop offset="0%" stopColor="#FFE0C6" />
              <stop offset="60%" stopColor="#F3BA92" />
              <stop offset="100%" stopColor="#D49066" />
            </linearGradient>
            <linearGradient id="prHairVolumeGrad" x1="15%" y1="0%" x2="85%" y2="100%">
              <stop offset="0%" stopColor="#2A3B58" />
              <stop offset="42%" stopColor="#141F33" />
              <stop offset="100%" stopColor="#090F1B" />
            </linearGradient>
            <linearGradient id="prBlazerNavyGrad" x1="10%" y1="0%" x2="90%" y2="100%">
              <stop offset="0%" stopColor="#183C78" />
              <stop offset="45%" stopColor="#102A5C" />
              <stop offset="100%" stopColor="#082046" />
            </linearGradient>
            <linearGradient id="prBlazerShadowGrad" x1="0%" y1="0%" x2="100%" y2="100%">
              <stop offset="0%" stopColor="#0D244D" />
              <stop offset="100%" stopColor="#05142E" />
            </linearGradient>
            <linearGradient id="prPantsNavyGrad" x1="20%" y1="0%" x2="80%" y2="100%">
              <stop offset="0%" stopColor="#13336B" />
              <stop offset="55%" stopColor="#0B224A" />
              <stop offset="100%" stopColor="#06142E" />
            </linearGradient>
            <linearGradient id="prShirtWhiteGrad" x1="0%" y1="0%" x2="0%" y2="100%">
              <stop offset="0%" stopColor="#FFFFFF" />
              <stop offset="100%" stopColor="#E4ECF7" />
            </linearGradient>
            <linearGradient id="prTieRecordGrad" x1="0%" y1="0%" x2="100%" y2="100%">
              <stop offset="0%" stopColor="#F21D2F" />
              <stop offset="60%" stopColor="#CC0010" />
              <stop offset="100%" stopColor="#8C000B" />
            </linearGradient>
            <linearGradient id="prSneakerNavyGrad" x1="0%" y1="0%" x2="100%" y2="100%">
              <stop offset="0%" stopColor="#1A4182" />
              <stop offset="60%" stopColor="#0B224A" />
              <stop offset="100%" stopColor="#06142E" />
            </linearGradient>
            <radialGradient id="prFloorShadowSoft" cx="50%" cy="50%" r="50%">
              <stop offset="0%" stopColor="#082046" stopOpacity="0.65" />
              <stop offset="65%" stopColor="#102A5C" stopOpacity="0.25" />
              <stop offset="100%" stopColor="#102A5C" stopOpacity="0" />
            </radialGradient>
            <linearGradient id="prSwooshRedGrad" x1="0%" y1="50%" x2="100%" y2="50%">
              <stop offset="0%" stopColor="#E60012" stopOpacity="0" />
              <stop offset="65%" stopColor="#E60012" stopOpacity="0.85" />
              <stop offset="100%" stopColor="#FF3B4B" stopOpacity="0.95" />
            </linearGradient>
            <linearGradient id="prSwooshNavyGrad" x1="0%" y1="50%" x2="100%" y2="50%">
              <stop offset="0%" stopColor="#082046" stopOpacity="0" />
              <stop offset="65%" stopColor="#102A5C" stopOpacity="0.8" />
              <stop offset="100%" stopColor="#1E4B94" stopOpacity="0.9" />
            </linearGradient>
          </defs>

          <ellipse className="anim-part floor-ripple-1" cx="242" cy="404" rx="108" ry="16" fill="none" stroke="#102A5C" strokeWidth="1.8" />
          <ellipse className="anim-part floor-ripple-2" cx="242" cy="404" rx="116" ry="18" fill="none" stroke="#E60012" strokeWidth="1.6" />
          <ellipse className="anim-part floor-shadow" cx="242" cy="404" rx="96" ry="14" fill="url(#prFloorShadowSoft)" />

          <path className="kinetic-arc-navy" d="M112 318 C92 220, 148 112, 260 88 C338 72, 384 114, 396 170" fill="none" stroke="#082046" strokeWidth="3" strokeLinecap="round" opacity="0.7" />
          <path className="kinetic-arc-red" d="M128 346 C118 250, 174 148, 286 122 C356 106, 392 146, 398 198" fill="none" stroke="#E60012" strokeWidth="2.4" strokeLinecap="round" opacity="0.75" />

          <g className="anim-part fighter-root">
            <g transform="translate(274, 212)">
              <g className="joint-pivot lead-arm-upper">
                <path d="M-4 -8 L38 14 L26 32 L-12 12 Z" fill="url(#prBlazerShadowGrad)" stroke="#06142E" strokeWidth="2" strokeLinejoin="round" />
                <g transform="translate(30, 22)">
                  <g className="joint-pivot lead-arm-forearm">
                    <path d="M-2 -7 L8 -11 L13 3 L3 7 Z" fill="#FFFFFF" stroke="#06142E" strokeWidth="1.6" />
                    <path d="M4 -8 L36 -20 L42 -5 L10 8 Z" fill="url(#prSkinLimb3D)" stroke="#06142E" strokeWidth="2" strokeLinejoin="round" />
                    <path d="M26 -16 L35 -19 L40 -6 L31 -2 Z" fill="#082046" stroke="#06142E" strokeWidth="1.6" />
                    <line x1="30" y1="-17" x2="35" y2="-4" stroke="#E60012" strokeWidth="2.4" />
                    <ellipse cx="47" cy="-14" rx="12" ry="10.5" fill="url(#prSkinLimb3D)" stroke="#06142E" strokeWidth="2" />
                    <path d="M42 -19 Q49 -21 54 -16 M43 -13 Q50 -14 54 -10" fill="none" stroke="#8C5332" strokeWidth="1.5" strokeLinecap="round" />
                  </g>
                </g>
              </g>
            </g>

            <g transform="translate(212, 294)">
              <g className="joint-pivot leg-back">
                <path d="M-12 0 L-36 78 L-8 82 L14 14 Z" fill="url(#prPantsNavyGrad)" stroke="#06142E" strokeWidth="2" strokeLinejoin="round" />
                <path d="M-6 8 L-24 72" fill="none" stroke="#1E4B94" strokeWidth="1.8" opacity="0.45" strokeLinecap="round" />
                <path d="M-33 77 L-36 89 L-12 91 L-11 80 Z" fill="#FFFFFF" stroke="#06142E" strokeWidth="1.8" />
                <path d="M-37 87 L-42 98 C-43 104, -36 108, -22 108 L4 106 C10 105, 10 97, 2 92 L-12 87 Z" fill="url(#prSneakerNavyGrad)" stroke="#06142E" strokeWidth="2" strokeLinejoin="round" />
                <path d="M-32 95 L-8 97" stroke="#E60012" strokeWidth="2.6" strokeLinecap="round" />
                <path d="M-41 102 C-40 107, -33 108, -22 108 L4 106 C7 105, 8 103, 7 101 L-40 101 Z" fill="#FFFFFF" stroke="#06142E" strokeWidth="1.6" />
              </g>
            </g>

            <g transform="translate(254, 294)">
              <g className="joint-pivot leg-front">
                <path d="M-10 0 L18 78 L46 74 L18 6 Z" fill="url(#prPantsNavyGrad)" stroke="#06142E" strokeWidth="2" strokeLinejoin="round" />
                <path d="M4 10 L26 70" fill="none" stroke="#2659A8" strokeWidth="2" opacity="0.5" strokeLinecap="round" />
                <path d="M21 76 L24 88 L46 85 L43 74 Z" fill="#FFFFFF" stroke="#06142E" strokeWidth="1.8" />
                <path d="M22 86 L20 99 C20 105, 28 108, 46 108 L68 105 C74 103, 73 95, 63 91 L46 84 Z" fill="url(#prSneakerNavyGrad)" stroke="#06142E" strokeWidth="2" strokeLinejoin="round" />
                <path d="M32 95 L56 96" stroke="#E60012" strokeWidth="2.8" strokeLinecap="round" />
                <path d="M46 88 L54 91 M49 92 L57 94" stroke="#FFFFFF" strokeWidth="1.8" strokeLinecap="round" />
                <path d="M21 101 C22 106, 30 108, 46 108 L68 105 C71 104, 72 102, 71 99 L21 100 Z" fill="#FFFFFF" stroke="#06142E" strokeWidth="1.6" />
              </g>
            </g>

            <g className="anim-part torso-group">
              <g>
                <path d="M202 198 Q240 188 278 200 L282 296 Q244 306 198 294 Z" fill="url(#prBlazerNavyGrad)" stroke="#06142E" strokeWidth="2.2" strokeLinejoin="round" />
                <path d="M202 198 L220 195 L218 295 L198 294 Z" fill="#06142E" opacity="0.45" />
                <path d="M238 228 L236 296" stroke="#06142E" strokeWidth="1.8" opacity="0.6" />
                <path d="M226 192 L248 228 L266 194 Z" fill="url(#prShirtWhiteGrad)" stroke="#06142E" strokeWidth="1.8" strokeLinejoin="round" />
                <path d="M218 195 L246 232 L235 238 L210 206 Z" fill="#14356E" stroke="#06142E" strokeWidth="1.8" strokeLinejoin="round" />
                <path d="M270 197 L250 232 L259 236 L276 206 Z" fill="#183F82" stroke="#06142E" strokeWidth="1.8" strokeLinejoin="round" />
                <path d="M227 192 L247 207 L237 216 L221 199 Z" fill="#FFFFFF" stroke="#06142E" strokeWidth="1.6" strokeLinejoin="round" />
                <path d="M265 194 L249 207 L257 215 L269 200 Z" fill="#FFFFFF" stroke="#06142E" strokeWidth="1.6" strokeLinejoin="round" />

                <g>
                  <g className="anim-part tie-flutter">
                    <path d="M244 208 L252 208 L256 250 L248 263 L240 250 Z" fill="url(#prTieRecordGrad)" stroke="#06142E" strokeWidth="1.8" strokeLinejoin="round" />
                    <path d="M243 222 L253 217 M242 234 L254 229 M242 246 L254 241" stroke="#082046" strokeWidth="2" strokeLinecap="round" />
                  </g>
                  <path d="M242 202 L254 202 L251 210 L245 210 Z" fill="#E60012" stroke="#06142E" strokeWidth="1.8" strokeLinejoin="round" />
                </g>

                <circle cx="243" cy="264" r="2.4" fill="#CBD5E1" stroke="#06142E" strokeWidth="1.2" />
                <circle cx="243" cy="280" r="2.4" fill="#CBD5E1" stroke="#06142E" strokeWidth="1.2" />

                <g transform="translate(263, 240)">
                  <rect x="-21" y="-10" width="42" height="20" rx="5" fill="#FFFFFF" stroke="#082046" strokeWidth="1.5" />
                  <g transform="translate(-18.5, -4.8) scale(0.28)">
                    <path d="M2 32 C10 10, 30 2, 54 2 C38 6, 22 14, 15 32 Z" fill="#082046" />
                    <path d="M24 22 C30 10, 42 5, 56 3 C46 10, 42 15, 40 19 C49 21, 53 27, 56 32 L38 32 C35 25, 30 22, 24 22 Z" fill="#E60012" />
                  </g>
                  <text
                    x="-1.5"
                    y="2.8"
                    fontFamily="'Segoe UI', system-ui, -apple-system, sans-serif"
                    fontWeight="900"
                    fontSize="6.8"
                    letterSpacing="-0.25"
                    fill="#082046"
                  >
                    Record
                  </text>
                </g>
              </g>

              <g className="anim-part head-group">
                <path d="M232 178 L252 178 L254 198 L230 198 Z" fill="#DF9E74" stroke="#06142E" strokeWidth="2" />
                <path d="M232 182 Q242 188 252 182" fill="none" stroke="#B8764E" strokeWidth="3" opacity="0.55" />
                <path className="anim-part hair-tuft-back" d="M206 138 C192 146, 188 164, 198 176 L212 168 L204 182 L222 174 Z" fill="url(#prHairVolumeGrad)" stroke="#06142E" strokeWidth="1.8" strokeLinejoin="round" />
                <ellipse cx="206" cy="153" rx="7.5" ry="10.5" fill="url(#prSkinLimb3D)" stroke="#06142E" strokeWidth="2" />
                <path d="M204 149 Q208 153 205 157" fill="none" stroke="#B8764E" strokeWidth="1.6" strokeLinecap="round" />
                <path d="M208 124 C208 106, 228 98, 250 100 C272 102, 282 118, 281 142 C281 162, 275 178, 256 184 C236 189, 212 178, 208 156 Z" fill="url(#prSkinFace3D)" stroke="#06142E" strokeWidth="2.2" strokeLinejoin="round" />
                <path d="M214 166 Q234 182 260 180" fill="none" stroke="#CE8B62" strokeWidth="3" strokeLinecap="round" opacity="0.5" />
                <path d="M229 134 Q239 129 248 133" fill="none" stroke="#0B1320" strokeWidth="2.8" strokeLinecap="round" />
                <path d="M261 133 Q269 129 276 133" fill="none" stroke="#0B1320" strokeWidth="2.6" strokeLinecap="round" />

                <g>
                  <g clipPath="url(#prEyeClipNear)">
                    <ellipse cx="239" cy="147" rx="7.6" ry="8.8" fill="#FFFFFF" />
                    <rect x="230" y="138" width="18" height="3.2" fill="#CBD5E1" opacity="0.5" />
                    <circle cx="241" cy="147.2" r="5" fill="#3B2316" />
                    <circle cx="241.3" cy="147.2" r="2.5" fill="#090F1B" />
                    <circle cx="238.8" cy="144.4" r="1.8" fill="#FFFFFF" />
                    <circle cx="243.2" cy="149.6" r="0.9" fill="#FFFFFF" />
                    <rect className="anim-part eyelid-top" x="229" y="136" width="20" height="22" fill="#F3BA92" stroke="#06142E" strokeWidth="2" />
                  </g>
                  <ellipse cx="239" cy="147" rx="7.6" ry="8.8" fill="none" stroke="#06142E" strokeWidth="2" />
                  <path className="anim-part lash-closed" d="M231.5 148 Q239 153 246.5 148" fill="none" stroke="#06142E" strokeWidth="2.5" strokeLinecap="round" />
                </g>

                <g>
                  <g clipPath="url(#prEyeClipFar)">
                    <ellipse cx="268" cy="146" rx="6.2" ry="8.2" fill="#FFFFFF" />
                    <rect x="260" y="137" width="16" height="3" fill="#CBD5E1" opacity="0.5" />
                    <circle cx="269.5" cy="146.2" r="4.4" fill="#3B2316" />
                    <circle cx="269.8" cy="146.2" r="2.2" fill="#090F1B" />
                    <circle cx="267.8" cy="143.6" r="1.6" fill="#FFFFFF" />
                    <circle cx="271.2" cy="148.6" r="0.8" fill="#FFFFFF" />
                    <rect className="anim-part eyelid-top" x="260" y="135" width="16" height="21" fill="#F3BA92" stroke="#06142E" strokeWidth="2" />
                  </g>
                  <ellipse cx="268" cy="146" rx="6.2" ry="8.2" fill="none" stroke="#06142E" strokeWidth="2" />
                  <path className="anim-part lash-closed" d="M262 147 Q268 152 274 147" fill="none" stroke="#06142E" strokeWidth="2.4" strokeLinecap="round" />
                </g>

                <path d="M256 149 L261 157 L255 159" fill="none" stroke="#06142E" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" />
                <ellipse cx="231" cy="159" rx="6.5" ry="3.2" fill="#EC7F72" opacity="0.42" />
                <ellipse cx="273" cy="158" rx="4.5" ry="2.8" fill="#EC7F72" opacity="0.42" />

                <g className="anim-part mouth-anim">
                  <path d="M242 164 Q256 162 269 164 Q270 179 255 180 Q241 179 242 164 Z" fill="#6B1B23" stroke="#06142E" strokeWidth="2.2" strokeLinejoin="round" />
                  <path d="M244 164.5 Q256 163 267 164.5 L266 168.5 Q256 167.5 245 168.5 Z" fill="#FFFFFF" />
                  <path d="M247 175 Q255 170 264 175 Q255 179 247 175 Z" fill="#E65F6B" />
                </g>

                <path d="M202 146 C196 116, 212 90, 242 86 C264 83, 284 96, 288 118 L280 124 C276 112, 266 108, 254 112 L242 104 L232 118 L218 114 L212 136 Z" fill="url(#prHairVolumeGrad)" stroke="#06142E" strokeWidth="2" strokeLinejoin="round" />
                <path className="anim-part hair-tuft-front" d="M236 92 C254 80, 276 86, 290 100 C276 98, 266 102, 256 110 C252 100, 244 96, 236 92 Z" fill="url(#prHairVolumeGrad)" stroke="#06142E" strokeWidth="1.8" strokeLinejoin="round" />
                <path d="M218 106 Q238 94 260 98" fill="none" stroke="#4D6A99" strokeWidth="2.6" strokeLinecap="round" opacity="0.6" />
                <path d="M262 102 Q272 104 278 110" fill="none" stroke="#4D6A99" strokeWidth="2" strokeLinecap="round" opacity="0.45" />
              </g>

              <g transform="translate(208, 212)">
                <g className="joint-pivot rear-arm-upper">
                  <path d="M-8 -8 L-20 42 L2 46 L12 -2 Z" fill="url(#prBlazerNavyGrad)" stroke="#06142E" strokeWidth="2.2" strokeLinejoin="round" />
                  <path d="M-2 2 L-10 34" fill="none" stroke="#285CA8" strokeWidth="2.2" strokeLinecap="round" opacity="0.55" />
                  <g transform="translate(-8, 42)">
                    <g className="joint-pivot rear-arm-forearm">
                      <path d="M-9 -2 L8 -6 L11 4 L-6 8 Z" fill="#FFFFFF" stroke="#06142E" strokeWidth="1.8" />
                      <path d="M-6 4 L28 16 L34 2 L4 -8 Z" fill="url(#prSkinLimb3D)" stroke="#06142E" strokeWidth="2.1" strokeLinejoin="round" />
                      <path d="M18 12 L27 16 L32 3 L23 -1 Z" fill="#082046" stroke="#06142E" strokeWidth="1.8" />
                      <line x1="22" y1="13" x2="27" y2="1" stroke="#E60012" strokeWidth="2.6" />
                      <ellipse cx="38" cy="11" rx="12.5" ry="11" fill="url(#prSkinLimb3D)" stroke="#06142E" strokeWidth="2.1" />
                      <path d="M33 6 Q40 4 45 9 M34 12 Q41 11 45 15" fill="none" stroke="#8C5332" strokeWidth="1.6" strokeLinecap="round" />
                    </g>
                  </g>
                </g>
              </g>
            </g>
          </g>

          <g className="anim-part jab-swoosh-red">
            <path d="M326 196 Q362 184 396 192 Q364 198 326 205 Z" fill="url(#prSwooshRedGrad)" />
            <path d="M336 212 Q366 206 388 210" fill="none" stroke="#E60012" strokeWidth="2.5" strokeLinecap="round" opacity="0.8" />
          </g>
          <g className="anim-part jab-swoosh-navy">
            <path d="M332 182 Q372 168 412 178 Q376 186 332 192 Z" fill="url(#prSwooshNavyGrad)" />
            <path d="M346 168 Q378 160 402 166" fill="none" stroke="#082046" strokeWidth="2.4" strokeLinecap="round" opacity="0.75" />
          </g>

          <g transform="translate(362, 108)">
            <g fill="none" strokeLinecap="round">
              <path className="anim-part sound-wave-1" d="M-24 12 Q-18 0 -24 -12" stroke="#E60012" strokeWidth="3.2" />
              <path className="anim-part sound-wave-2" d="M-14 18 Q-6 0 -14 -18" stroke="#082046" strokeWidth="2.8" />
              <path className="anim-part sound-wave-3" d="M-4 22 Q5 0 -4 -22" stroke="#E60012" strokeWidth="2.2" opacity="0.8" />
            </g>
            <text
              className="anim-part kinetic-word-tunggu"
              x="14"
              y="10"
              fontFamily="'Segoe UI', system-ui, -apple-system, sans-serif"
              fontWeight="900"
              fontSize="38"
              letterSpacing="-0.8"
              fill="#082046"
            >
              Tunggu
            </text>
            <text
              className="anim-part kinetic-word-ya"
              x="162"
              y="10"
              fontFamily="'Segoe UI', system-ui, -apple-system, sans-serif"
              fontWeight="900"
              fontSize="38"
              letterSpacing="-0.4"
              fill="#E60012"
            >
              ya!
            </text>
            <g className="anim-part kinetic-underline">
              <rect x="14" y="20" width="138" height="4" rx="2" fill="#082046" />
              <rect x="158" y="20" width="60" height="4" rx="2" fill="#E60012" />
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
