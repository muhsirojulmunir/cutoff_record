import React, { useEffect, useMemo, useRef, useState } from 'react';

export interface PickupQueueItem {
  courier: string;
  count: number;
}

interface ChipEntry {
  courier: string;
  count: number;
  state: 'active' | 'picked' | 'collapsing';
  delta?: number;
  bumpKey: number;
}

interface CourierPickupBarProps {
  items: PickupQueueItem[];
  activeCourier?: string;
  onSelectCourier: (courier: string) => void;
}

function getCourierTone(courier: string): {
  chipClass: string;
  badgeClass: string;
  isExpress: boolean;
} {
  const c = courier.toLowerCase();
  if (c.includes('instant') || c.includes('instan') || c.includes('sameday') || c.includes('same day')) {
    return {
      chipClass: 'bg-amber-50/90 border-amber-300 text-amber-950 hover:bg-amber-100/80',
      badgeClass: 'bg-amber-500 text-white',
      isExpress: true,
    };
  }
  if (c.includes('hemat') || c.includes('economy') || c.includes('halu')) {
    return {
      chipClass: 'bg-emerald-50/80 border-emerald-200 text-emerald-950 hover:bg-emerald-100/70',
      badgeClass: 'bg-emerald-600 text-white',
      isExpress: false,
    };
  }
  return {
    chipClass: 'bg-slate-50 border-slate-200 text-slate-800 hover:border-blue-400 hover:bg-blue-50/60',
    badgeClass: 'bg-[#0B132B] text-white',
    isExpress: false,
  };
}

export default function CourierPickupBar({
  items,
  activeCourier = 'all',
  onSelectCourier,
}: CourierPickupBarProps) {
  const [chips, setChips] = useState<ChipEntry[]>(() =>
    items.map((it) => ({
      courier: it.courier,
      count: it.count,
      state: 'active',
      bumpKey: 0,
    }))
  );
  const [bannerPhase, setBannerPhase] = useState<'idle' | 'all_done' | 'closing'>('idle');
  const hadItemsRef = useRef(items.length > 0);
  const timersRef = useRef<ReturnType<typeof setTimeout>[]>([]);

  useEffect(() => {
    return () => {
      timersRef.current.forEach(clearTimeout);
      timersRef.current = [];
    };
  }, []);

  useEffect(() => {
    const incomingMap = new Map<string, number>();
    items.forEach((it) => incomingMap.set(it.courier, it.count));

    if (items.length > 0) {
      hadItemsRef.current = true;
      setBannerPhase('idle');
    }

    setChips((prev) => {
      const next: ChipEntry[] = [];
      const seen = new Set<string>();

      // Update existing chips or start exit animation for those picked up
      for (const old of prev) {
        const incomingCount = incomingMap.get(old.courier);
        seen.add(old.courier);

        if (incomingCount !== undefined && incomingCount > 0) {
          const diff = incomingCount - old.count;
          const decreased = old.state === 'active' && diff < 0;
          next.push({
            courier: old.courier,
            count: incomingCount,
            state: 'active',
            delta: decreased ? diff : undefined,
            bumpKey: decreased ? old.bumpKey + 1 : old.bumpKey,
          });

          if (decreased) {
            const targetCourier = old.courier;
            const tDelta = setTimeout(() => {
              setChips((cur) =>
                cur.map((c) => (c.courier === targetCourier ? { ...c, delta: undefined } : c))
              );
            }, 1500);
            timersRef.current.push(tDelta);
          }
        } else if (old.state === 'active') {
          // Courier just finished pickup -> play "Diambil ✓" then collapse
          next.push({
            ...old,
            count: 0,
            state: 'picked',
            delta: undefined,
          });

          const targetCourier = old.courier;
          const tCollapse = setTimeout(() => {
            setChips((cur) =>
              cur.map((c) => (c.courier === targetCourier ? { ...c, state: 'collapsing' } : c))
            );
          }, 700);
          const tRemove = setTimeout(() => {
            setChips((cur) => cur.filter((c) => c.courier !== targetCourier));
          }, 1100);
          timersRef.current.push(tCollapse, tRemove);
        } else {
          // Already in 'picked' or 'collapsing' phase
          next.push(old);
        }
      }

      // Append any newly appeared couriers
      for (const it of items) {
        if (!seen.has(it.courier) && it.count > 0) {
          next.push({
            courier: it.courier,
            count: it.count,
            state: 'active',
            bumpKey: 0,
          });
        }
      }

      return next;
    });
  }, [items]);

  // Trigger celebratory collapse when last courier exits cleanly
  useEffect(() => {
    if (items.length === 0 && chips.length === 0 && hadItemsRef.current && bannerPhase === 'idle') {
      setBannerPhase('all_done');
      const tClose = setTimeout(() => setBannerPhase('closing'), 2200);
      const tReset = setTimeout(() => {
        hadItemsRef.current = false;
        setBannerPhase('idle');
      }, 2700);
      timersRef.current.push(tClose, tReset);
    }
  }, [items.length, chips.length, bannerPhase]);

  const totalPending = useMemo(
    () => items.reduce((sum, it) => sum + Math.max(0, it.count), 0),
    [items]
  );

  const isVisible = chips.length > 0 || bannerPhase !== 'idle';
  if (!isVisible) {
    return null;
  }

  return (
    <div
      className={`grid transition-all duration-500 ease-out ${
        bannerPhase === 'closing'
          ? 'grid-rows-[0fr] opacity-0 -my-2 pointer-events-none'
          : 'grid-rows-[1fr] opacity-100'
      }`}
    >
      <div className="overflow-hidden">
        {bannerPhase !== 'idle' && chips.length === 0 ? (
          <div className="bg-emerald-50 border border-emerald-200 rounded-2xl px-4 py-3 flex items-center justify-between gap-3 pickup-chip-in">
            <div className="flex items-center gap-2.5 text-xs font-bold text-emerald-800">
              <span className="flex h-6 w-6 items-center justify-center rounded-full bg-emerald-600 text-white pickup-check-pop">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" className="w-3.5 h-3.5">
                  <path fillRule="evenodd" d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z" clipRule="evenodd" />
                </svg>
              </span>
              <span>Semua pesanan sudah di-pickup ekspedisi!</span>
            </div>
            <span className="text-[11px] font-semibold text-emerald-700">Antrian bersih ✓</span>
          </div>
        ) : (
          <div className="bg-white border border-slate-200 rounded-2xl px-4 py-3 shadow-xs">
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
              <div className="flex items-center gap-2 shrink-0">
                <span className="relative flex h-2.5 w-2.5 shrink-0">
                  <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-blue-500 opacity-75" />
                  <span className="relative inline-flex rounded-full h-2.5 w-2.5 bg-blue-600" />
                </span>
                <span className="text-[11px] font-bold uppercase tracking-wider text-slate-600">
                  Menunggu Pickup Ekspedisi
                </span>
                <span className="inline-flex items-center rounded-full bg-blue-50 border border-blue-200 px-2 py-0.5 text-[11px] font-bold text-blue-700 tabular-nums">
                  {totalPending.toLocaleString('id-ID')} paket
                </span>
              </div>

              <div className="flex flex-wrap items-center gap-2">
                {chips.map((chip) => {
                  const isPicked = chip.state === 'picked';
                  const isCollapsing = chip.state === 'collapsing';
                  const isSelected = activeCourier === chip.courier;
                  const tone = getCourierTone(chip.courier);

                  return (
                    <button
                      key={chip.courier}
                      type="button"
                      disabled={isPicked || isCollapsing}
                      onClick={() => onSelectCourier(isSelected ? 'all' : chip.courier)}
                      title={
                        isPicked || isCollapsing
                          ? `${chip.courier} sudah di-pickup`
                          : isSelected
                          ? `Tampilkan semua kurir`
                          : `Filter tabel: ${chip.courier}`
                      }
                      className={`relative inline-flex items-center gap-2 rounded-xl border text-xs font-semibold transition-all duration-350 ease-out cursor-pointer select-none ${
                        isCollapsing
                          ? 'max-w-0 px-0 py-1.5 border-0 opacity-0 scale-75 translate-x-4 overflow-hidden pointer-events-none'
                          : isPicked
                          ? 'max-w-[260px] px-3 py-1.5 bg-emerald-500 border-emerald-600 text-white shadow-sm scale-[1.02]'
                          : isSelected
                          ? 'max-w-[260px] px-3 py-1.5 bg-blue-50 border-blue-500 text-blue-950 ring-2 ring-blue-500/40 pickup-chip-in'
                          : `max-w-[260px] px-3 py-1.5 pickup-chip-in ${tone.chipClass}`
                      }`}
                    >
                      {/* Floating delta badge when count drops */}
                      {chip.delta !== undefined && chip.delta < 0 && (
                        <span
                          key={`delta-${chip.bumpKey}`}
                          className="pointer-events-none absolute -top-2.5 right-1.5 rounded-full bg-emerald-600 px-1.5 py-0.5 text-[10px] font-extrabold text-white shadow-xs pickup-delta-pop"
                        >
                          {chip.delta}
                        </span>
                      )}

                      {/* Icon */}
                      {isPicked || isCollapsing ? (
                        <span className="relative flex h-4 w-4 items-center justify-center shrink-0">
                          <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" className="w-4 h-4 text-white pickup-check-pop">
                            <path fillRule="evenodd" d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z" clipRule="evenodd" />
                          </svg>
                        </span>
                      ) : tone.isExpress ? (
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" className="w-3.5 h-3.5 text-amber-600 shrink-0">
                          <path d="M11.983 1.907a.75.75 0 00-1.292-.657l-8.5 9.5A.75.75 0 002.75 12h6.572l-1.305 6.093a.75.75 0 001.292.657l8.5-9.5A.75.75 0 0017.25 8h-6.572l1.305-6.093z" />
                        </svg>
                      ) : (
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={1.9} stroke="currentColor" className="w-3.5 h-3.5 shrink-0 opacity-75">
                          <path strokeLinecap="round" strokeLinejoin="round" d="M8.25 18.75a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 01-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 00-3.213-9.193 2.056 2.056 0 00-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 00-10.026 0 1.106 1.106 0 00-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12" />
                        </svg>
                      )}

                      <span className="truncate">{chip.courier}</span>

                      {isPicked || isCollapsing ? (
                        <span className="inline-flex items-center rounded-md bg-white/20 px-1.5 py-0.5 text-[10px] font-bold text-white whitespace-nowrap pickup-truck-leave">
                          Diambil
                        </span>
                      ) : (
                        <span
                          key={`cnt-${chip.bumpKey}`}
                          className={`inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 rounded-full text-[11px] font-extrabold tabular-nums pickup-count-bump ${
                            isSelected ? 'bg-blue-600 text-white' : tone.badgeClass
                          }`}
                        >
                          {chip.count}
                        </span>
                      )}
                    </button>
                  );
                })}
              </div>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}
