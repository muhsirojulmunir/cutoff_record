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

function isPriorityExpress(courier: string): boolean {
  const c = courier.toLowerCase();
  return c.includes('instant') || c.includes('instan') || c.includes('sameday') || c.includes('same day');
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
          }, 1050);
          timersRef.current.push(tCollapse, tRemove);
        } else {
          next.push(old);
        }
      }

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

  const activeCount = chips.filter((c) => c.state === 'active').length;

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
            <div className="flex items-center gap-2.5 text-xs font-semibold text-emerald-800">
              <span className="flex h-5 w-5 items-center justify-center rounded-full bg-emerald-600 text-white pickup-check-pop">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" className="w-3.5 h-3.5">
                  <path fillRule="evenodd" d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z" clipRule="evenodd" />
                </svg>
              </span>
              <span>Semua paket sudah di-pickup ekspedisi</span>
            </div>
            <span className="text-[11px] font-medium text-emerald-700">Selesai</span>
          </div>
        ) : (
          <div className="bg-white border border-slate-200 rounded-2xl p-3.5 sm:p-4 shadow-xs">
            <div className="flex items-center justify-between gap-3 pb-2.5 mb-3 border-b border-slate-100">
              <div className="flex items-center gap-2">
                <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                  Menunggu Pickup Ekspedisi
                </span>
                <span className="text-slate-300">·</span>
                <span className="text-xs font-semibold text-slate-700 tabular-nums">
                  {totalPending.toLocaleString('id-ID')} paket ({activeCount} kurir)
                </span>
              </div>

              {activeCourier !== 'all' && (
                <button
                  type="button"
                  onClick={() => onSelectCourier('all')}
                  className="text-[11px] font-semibold text-blue-600 hover:text-blue-800 cursor-pointer"
                >
                  Tampilkan Semua
                </button>
              )}
            </div>

            <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-7 gap-2">
              {chips.map((chip) => {
                const isPicked = chip.state === 'picked';
                const isCollapsing = chip.state === 'collapsing';
                const isSelected = activeCourier === chip.courier;
                const isUrgent = isPriorityExpress(chip.courier);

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
                        ? 'Klik untuk tampilkan semua kurir'
                        : `Filter tabel: ${chip.courier}`
                    }
                    className={`group relative flex items-center justify-between gap-2 rounded-xl border px-3 py-2 text-left transition-all duration-300 ease-out cursor-pointer select-none ${
                      isCollapsing
                        ? 'opacity-0 scale-90 -translate-y-1 pointer-events-none'
                        : isPicked
                        ? 'bg-emerald-50 border-emerald-300 text-emerald-800'
                        : isSelected
                        ? 'bg-[#0B132B] border-[#0B132B] text-white shadow-xs pickup-chip-in'
                        : 'bg-slate-50/70 border-slate-200 text-slate-700 hover:bg-white hover:border-slate-300 pickup-chip-in'
                    }`}
                  >
                    {chip.delta !== undefined && chip.delta < 0 && (
                      <span
                        key={`delta-${chip.bumpKey}`}
                        className="pointer-events-none absolute -top-2 right-2 rounded-md bg-emerald-600 px-1.5 py-0.5 text-[10px] font-bold text-white shadow-xs pickup-delta-pop"
                      >
                        {chip.delta}
                      </span>
                    )}

                    <div className="min-w-0 flex items-center gap-1.5">
                      {isUrgent && !isSelected && !isPicked && !isCollapsing && (
                        <span className="h-1.5 w-1.5 rounded-full bg-amber-500 shrink-0" title="Prioritas Instant / Sameday" />
                      )}
                      <span className={`text-xs font-semibold truncate ${isSelected ? 'text-white' : isPicked ? 'text-emerald-800' : 'text-slate-700'}`}>
                        {chip.courier}
                      </span>
                    </div>

                    {isPicked || isCollapsing ? (
                      <span className="inline-flex items-center gap-1 text-[11px] font-bold text-emerald-700 shrink-0 pickup-check-pop">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" className="w-3.5 h-3.5">
                          <path fillRule="evenodd" d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z" clipRule="evenodd" />
                        </svg>
                        <span>Diambil</span>
                      </span>
                    ) : (
                      <span
                        key={`cnt-${chip.bumpKey}`}
                        className={`text-sm font-extrabold tabular-nums shrink-0 pickup-count-bump ${
                          isSelected ? 'text-white' : isUrgent ? 'text-amber-600' : 'text-slate-900'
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
        )}
      </div>
    </div>
  );
}
