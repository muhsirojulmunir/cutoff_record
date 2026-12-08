import { useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Link } from '@inertiajs/react';

import { InstantOrderAlertItem, InstantOrderAlerts } from '../Types';

interface Props {
  initialSummary?: InstantOrderAlerts | null;
  enabled: boolean;
}

function playInstantChime(): void {
  if (typeof window === 'undefined') return;
  try {
    const AudioCtx =
      window.AudioContext ||
      (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
    if (!AudioCtx) return;

    const ctx = new AudioCtx();
    const notes = [880, 1174.66]; // A5 -> D6 soft alert chime
    notes.forEach((freq, idx) => {
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      const startAt = ctx.currentTime + idx * 0.13;
      osc.type = 'sine';
      osc.frequency.setValueAtTime(freq, startAt);

      gain.gain.setValueAtTime(0.001, startAt);
      gain.gain.exponentialRampToValueAtTime(0.08, startAt + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.001, startAt + 0.28);

      osc.connect(gain);
      gain.connect(ctx.destination);
      osc.start(startAt);
      osc.stop(startAt + 0.3);
    });

    setTimeout(() => {
      void ctx.close().catch(() => undefined);
    }, 900);
  } catch {
    // Abaikan jika browser memblokir autoplay audio sebelum interaksi
  }
}

function formatClockTime(iso: string | null): string | null {
  if (!iso) return null;
  const ms = Date.parse(iso);
  if (Number.isNaN(ms)) return null;
  const d = new Date(ms);
  return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
}

function formatElapsedAgo(iso: string | null, nowMs: number): string {
  if (!iso) return 'Baru masuk';
  const ms = Date.parse(iso);
  if (Number.isNaN(ms)) return 'Baru masuk';
  const diffMin = Math.max(0, Math.floor((nowMs - ms) / 60000));
  if (diffMin < 1) return 'Baru saja';
  if (diffMin < 60) return `${diffMin} mnt lalu`;
  const h = Math.floor(diffMin / 60);
  const m = diffMin % 60;
  return m > 0 ? `${h}j ${m}m lalu` : `${h} jam lalu`;
}

function getDeadlineBadge(shipByIso: string | null, nowMs: number): {
  label: string;
  badgeClass: string;
  isCritical: boolean;
} {
  if (!shipByIso) {
    return {
      label: 'Segera proses',
      badgeClass: 'bg-amber-100 text-amber-900 border-amber-300',
      isCritical: false,
    };
  }

  const targetMs = Date.parse(shipByIso);
  if (Number.isNaN(targetMs)) {
    return {
      label: 'Segera proses',
      badgeClass: 'bg-amber-100 text-amber-900 border-amber-300',
      isCritical: false,
    };
  }

  const deadlineClock = formatClockTime(shipByIso) ?? '';
  const diffMs = targetMs - nowMs;

  if (diffMs <= 0) {
    const overdueMin = Math.max(1, Math.floor(Math.abs(diffMs) / 60000));
    const overdueText =
      overdueMin >= 60 ? `${Math.floor(overdueMin / 60)}j ${overdueMin % 60}m` : `${overdueMin} mnt`;
    return {
      label: `Terlambat ${overdueText} (Batas ${deadlineClock})`,
      badgeClass: 'bg-rose-600 text-white border-rose-700 font-bold',
      isCritical: true,
    };
  }

  const totalSec = Math.floor(diffMs / 1000);
  const hours = Math.floor(totalSec / 3600);
  const mins = Math.floor((totalSec % 3600) / 60);
  const secs = totalSec % 60;

  if (diffMs <= 30 * 60 * 1000) {
    return {
      label: `Batas ${deadlineClock} · Sisa ${String(mins).padStart(2, '0')}m ${String(secs).padStart(2, '0')}d`,
      badgeClass: 'bg-rose-100 text-rose-800 border-rose-300 font-bold',
      isCritical: true,
    };
  }

  const remainStr = hours > 0 ? `${hours}j ${mins}m` : `${mins} mnt`;
  return {
    label: `Batas ${deadlineClock} · Sisa ${remainStr}`,
    badgeClass: 'bg-amber-100 text-amber-900 border-amber-300 font-semibold',
    isCritical: false,
  };
}

const DISMISSED_STORAGE_KEY = 'erp_instant_alert_dismissed_keys';

function readDismissedKeys(): Set<string> {
  if (typeof window === 'undefined') return new Set();
  try {
    const raw = window.sessionStorage.getItem(DISMISSED_STORAGE_KEY);
    if (!raw) return new Set();
    const parsed = JSON.parse(raw);
    return Array.isArray(parsed) ? new Set(parsed.map(String)) : new Set();
  } catch {
    return new Set();
  }
}

function writeDismissedKeys(keys: Set<string>): void {
  if (typeof window === 'undefined') return;
  try {
    window.sessionStorage.setItem(DISMISSED_STORAGE_KEY, JSON.stringify(Array.from(keys)));
  } catch {
    // Abaikan jika sessionStorage penuh
  }
}

export default function InstantOrderAlertBanner({ initialSummary, enabled }: Props) {
  const [summary, setSummary] = useState<InstantOrderAlerts>(
    () =>
      initialSummary ?? {
        total: 0,
        shopee_count: 0,
        tiktok_count: 0,
        items: [],
      }
  );
  const [nowMs, setNowMs] = useState(() => Date.now());
  const [isOpen, setIsOpen] = useState<boolean>(() => {
    const items = initialSummary?.items ?? [];
    if (!initialSummary || initialSummary.total <= 0 || items.length === 0) return false;
    const dismissed = readDismissedKeys();
    return items.some((it) => !dismissed.has(`${it.channel}:${it.order_sn}`));
  });
  const [muted, setMuted] = useState<boolean>(() => {
    if (typeof window === 'undefined') return false;
    return window.localStorage.getItem('erp_instant_alert_muted') === '1';
  });

  const knownSnsRef = useRef<Set<string>>(
    new Set((initialSummary?.items ?? []).map((it) => `${it.channel}:${it.order_sn}`))
  );
  const initializedRef = useRef(false);

  const applySummary = (next: InstantOrderAlerts, allowSound: boolean) => {
    setSummary(next);
    const nextKeys = (next.items ?? []).map((it) => `${it.channel}:${it.order_sn}`);
    const nextSet = new Set(nextKeys);

    // Bersihkan order yang sudah diproses dari daftar dismissed
    const dismissed = readDismissedKeys();
    let dismissedChanged = false;
    dismissed.forEach((k) => {
      if (!nextSet.has(k)) {
        dismissed.delete(k);
        dismissedChanged = true;
      }
    });
    if (dismissedChanged) {
      writeDismissedKeys(dismissed);
    }

    let hasNewArrival = false;
    let hasUnseenItem = false;
    nextKeys.forEach((key) => {
      if (!knownSnsRef.current.has(key)) {
        hasNewArrival = true;
      }
      if (!dismissed.has(key)) {
        hasUnseenItem = true;
      }
    });
    knownSnsRef.current = nextSet;

    if (next.total > 0 && hasUnseenItem) {
      setIsOpen(true);
      if (allowSound && initializedRef.current && hasNewArrival && !muted) {
        playInstantChime();
      }
    } else if (next.total <= 0) {
      setIsOpen(false);
    }
    initializedRef.current = true;
  };

  useEffect(() => {
    if (initialSummary) {
      applySummary(initialSummary, true);
    }
  }, [initialSummary]); // eslint-disable-line react-hooks/exhaustive-deps

  // Background polling ringan tiap 30 detik agar Admin langsung tahu saat ada order Instan baru
  useEffect(() => {
    if (!enabled) return;

    let cancelled = false;
    const poll = async () => {
      if (typeof document !== 'undefined' && document.hidden) return;
      try {
        const res = await fetch('/instant-orders/alerts', {
          method: 'GET',
          credentials: 'same-origin',
          headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
        });
        if (!res.ok || cancelled) return;
        const json = (await res.json()) as InstantOrderAlerts;
        if (!cancelled && typeof json?.total === 'number') {
          applySummary(json, true);
        }
      } catch {
        // Abaikan error jaringan sementara; coba lagi di siklus berikutnya
      }
    };

    const interval = setInterval(() => {
      void poll();
    }, 30000);

    const onVisibilityOrFocus = () => {
      if (!document.hidden) {
        void poll();
      }
    };
    document.addEventListener('visibilitychange', onVisibilityOrFocus);
    window.addEventListener('focus', onVisibilityOrFocus);

    return () => {
      cancelled = true;
      clearInterval(interval);
      document.removeEventListener('visibilitychange', onVisibilityOrFocus);
      window.removeEventListener('focus', onVisibilityOrFocus);
    };
  }, [enabled, muted]); // eslint-disable-line react-hooks/exhaustive-deps

  // Live 1-detik timer untuk hitung mundur batas kirim hanya saat modal tampil
  useEffect(() => {
    if (!enabled || !isOpen || summary.total <= 0) return;
    const tick = setInterval(() => setNowMs(Date.now()), 1000);
    return () => clearInterval(tick);
  }, [enabled, isOpen, summary.total]);

  const handleCloseModal = () => {
    const dismissed = readDismissedKeys();
    (summary.items ?? []).forEach((it) => {
      dismissed.add(`${it.channel}:${it.order_sn}`);
    });
    writeDismissedKeys(dismissed);
    setIsOpen(false);
  };

  // Tutup modal dengan tombol Esc dan kunci scroll latar belakang
  useEffect(() => {
    if (!enabled || !isOpen) return;
    const prevOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';

    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        handleCloseModal();
      }
    };
    window.addEventListener('keydown', onKeyDown);

    return () => {
      document.body.style.overflow = prevOverflow;
      window.removeEventListener('keydown', onKeyDown);
    };
  }, [enabled, isOpen, summary.items]); // eslint-disable-line react-hooks/exhaustive-deps

  const toggleMute = () => {
    const nextMuted = !muted;
    setMuted(nextMuted);
    if (typeof window !== 'undefined') {
      window.localStorage.setItem('erp_instant_alert_muted', nextMuted ? '1' : '0');
    }
  };

  const hasUrgentItem = useMemo(() => {
    return (summary.items ?? []).some((item) => getDeadlineBadge(item.ship_by_date, nowMs).isCritical);
  }, [summary.items, nowMs]);

  if (!enabled || !isOpen || summary.total <= 0 || typeof document === 'undefined') {
    return null;
  }

  const visibleItems: InstantOrderAlertItem[] = Array.isArray(summary.items) ? summary.items.slice(0, 6) : [];
  const hiddenCount = Math.max(0, summary.total - visibleItems.length);

  return createPortal(
    <div
      className="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-slate-950/65 backdrop-blur-md"
      role="dialog"
      aria-modal="true"
      aria-labelledby="instant-order-modal-title"
    >
      <div
        className={`w-full max-w-lg max-h-[88vh] rounded-2xl border bg-white shadow-xl overflow-hidden flex flex-col transition-colors ${
          hasUrgentItem ? 'border-rose-300' : 'border-amber-300'
        }`}
      >
        {/* Header Modal */}
        <div
          className={`px-5 py-3.5 flex items-center justify-between gap-3 border-b shrink-0 ${
            hasUrgentItem
              ? 'bg-rose-50 border-rose-200'
              : 'bg-amber-50 border-amber-200'
          }`}
        >
          <div className="flex items-center gap-3 min-w-0">
            <span
              className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-xl text-white shadow-2xs ${
                hasUrgentItem ? 'bg-rose-600' : 'bg-amber-500'
              }`}
            >
              <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" className="w-5 h-5">
                <path d="M11.983 1.907a.75.75 0 00-1.292-.657l-8.5 9.5A.75.75 0 002.75 12h6.572l-1.305 6.093a.75.75 0 001.292.657l8.5-9.5A.75.75 0 0017.25 8h-6.572l1.305-6.093z" />
              </svg>
            </span>

            <div className="min-w-0">
              <h2 id="instant-order-modal-title" className="text-sm font-extrabold text-slate-900 tracking-tight">
                {summary.total} Pesanan INSTAN Masuk
              </h2>
              <div className="flex flex-wrap items-center gap-1.5 mt-0.5">
                {summary.shopee_count > 0 && (
                  <span className="inline-flex items-center rounded-md bg-white border border-orange-200 px-2 py-0.5 text-[10px] font-bold text-[#EE4D2D] tabular-nums">
                    Shopee: {summary.shopee_count}
                  </span>
                )}
                {summary.tiktok_count > 0 && (
                  <span className="inline-flex items-center rounded-md bg-white border border-slate-200 px-2 py-0.5 text-[10px] font-bold text-slate-900 tabular-nums">
                    TikTok: {summary.tiktok_count}
                  </span>
                )}
              </div>
            </div>
          </div>

          <div className="flex items-center gap-1.5 shrink-0">
            <button
              type="button"
              onClick={toggleMute}
              title={muted ? 'Aktifkan bunyi pengingat pesanan instan baru' : 'Bisukan bunyi pengingat'}
              className="p-2 rounded-xl border border-slate-200 bg-white text-slate-500 hover:text-slate-800 hover:bg-slate-50 transition-colors cursor-pointer"
            >
              {muted ? (
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={1.9} stroke="currentColor" className="w-4 h-4">
                  <path strokeLinecap="round" strokeLinejoin="round" d="M17.25 9.75L19.5 12m0 0l2.25 2.25M19.5 12l2.25-2.25M19.5 12l-2.25 2.25m-10.5-6l4.72-4.72a.75.75 0 011.28.53v15.88a.75.75 0 01-1.28.53l-4.72-4.72H4.51c-.88 0-1.704-.507-1.938-1.354A9.01 9.01 0 012.25 12c0-.83.112-1.633.322-2.396C2.806 8.756 3.63 8.25 4.51 8.25H6.75z" />
                </svg>
              ) : (
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={1.9} stroke="currentColor" className="w-4 h-4 text-amber-600">
                  <path strokeLinecap="round" strokeLinejoin="round" d="M19.114 5.636a9 9 0 010 12.728M16.463 8.288a5.25 5.25 0 010 7.424M6.75 8.25l4.72-4.72a.75.75 0 011.28.53v15.88a.75.75 0 01-1.28.53l-4.72-4.72H4.51c-.88 0-1.704-.507-1.938-1.354A9.01 9.01 0 012.25 12c0-.83.112-1.633.322-2.396C2.806 8.756 3.63 8.25 4.51 8.25H6.75z" />
                </svg>
              )}
            </button>

            <button
              type="button"
              onClick={handleCloseModal}
              aria-label="Tutup pengingat"
              title="Tutup pengingat"
              className="p-2 rounded-xl border border-slate-200 bg-white text-slate-500 hover:text-slate-900 hover:bg-slate-100 transition-colors cursor-pointer"
            >
              <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={2.2} stroke="currentColor" className="w-4 h-4">
                <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>
        </div>

        {/* Daftar Pesanan Instan + Barang & SKU */}
        <div className="overflow-y-auto divide-y divide-slate-100 flex-1">
          {visibleItems.map((item) => {
            const createdClock = formatClockTime(item.order_created_at);
            const elapsedText = formatElapsedAgo(item.order_created_at, nowMs);
            const deadline = getDeadlineBadge(item.ship_by_date, nowMs);
            const lineItems = Array.isArray(item.line_items) && item.line_items.length > 0
              ? item.line_items
              : [{ sku: item.sku ?? null, name: item.product_summary, variation: null, qty: item.total_qty }];

            return (
              <div
                key={`${item.channel}-${item.order_sn}`}
                className="p-4 space-y-2.5 hover:bg-slate-50/70 transition-colors"
              >
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex flex-wrap items-center gap-1.5 text-xs">
                    <span
                      className={`inline-flex items-center px-2 py-0.5 rounded font-bold text-[10px] text-white ${
                        item.channel === 'shopee' ? 'bg-[#EE4D2D]' : 'bg-[#0B132B]'
                      }`}
                    >
                      {item.channel === 'shopee' ? 'Shopee' : 'TikTok'}
                    </span>
                    <span className="font-mono font-bold text-slate-900 select-all">{item.order_sn}</span>
                    {item.buyer_username && (
                      <span className="text-[11px] text-slate-500 font-medium">@{item.buyer_username}</span>
                    )}
                    <span className="inline-flex items-center px-1.5 py-0.5 rounded bg-amber-100 text-amber-900 border border-amber-200 text-[10px] font-bold">
                      {item.shipping_carrier}
                    </span>
                  </div>

                  <span
                    className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-md border text-[11px] whitespace-nowrap tabular-nums ${deadline.badgeClass}`}
                  >
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={2} stroke="currentColor" className="w-3 h-3 shrink-0">
                      <path strokeLinecap="round" strokeLinejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span>{deadline.label}</span>
                  </span>
                </div>

                {/* Detail Barang & SKU Produk */}
                <div className="rounded-xl border border-slate-200 bg-slate-50/80 p-3 space-y-2">
                  {lineItems.map((line, idx) => (
                    <div
                      key={idx}
                      className={idx > 0 ? 'pt-2 border-t border-slate-200/70 space-y-1' : 'space-y-1'}
                    >
                      <div className="flex flex-wrap items-center justify-between gap-1.5">
                        {line.sku ? (
                          <span className="inline-flex items-center px-2 py-0.5 rounded-md bg-blue-50 text-blue-900 border border-blue-200 font-mono text-[11px] font-bold select-all">
                            SKU: {line.sku}
                          </span>
                        ) : (
                          <span className="inline-flex items-center px-2 py-0.5 rounded-md bg-slate-200/70 text-slate-600 text-[10px] font-semibold">
                            Tanpa SKU
                          </span>
                        )}
                        <span className="inline-flex items-center px-2 py-0.5 rounded-md bg-white border border-slate-200 text-slate-800 text-[11px] font-bold tabular-nums">
                          {line.qty} pcs
                        </span>
                      </div>
                      <p className="text-xs font-semibold text-slate-900 leading-snug">
                        {line.name}
                        {line.variation ? (
                          <span className="font-normal text-slate-600"> · {line.variation}</span>
                        ) : null}
                      </p>
                    </div>
                  ))}
                </div>

                <div className="flex items-center justify-between gap-2 pt-0.5">
                  <span className="text-[11px] text-slate-500 whitespace-nowrap tabular-nums">
                    {createdClock ? `Masuk ${createdClock}` : 'Masuk'} ({elapsedText})
                  </span>

                  <Link
                    href={item.process_url}
                    onClick={handleCloseModal}
                    className={`inline-flex items-center justify-center px-4 py-1.5 rounded-xl text-white text-xs font-bold transition-colors shadow-2xs ${
                      item.channel === 'shopee'
                        ? 'bg-[#EE4D2D] hover:bg-[#d63f22]'
                        : 'bg-[#0B132B] hover:bg-[#1E3A8A]'
                    }`}
                  >
                    Lihat
                  </Link>
                </div>
              </div>
            );
          })}

          {hiddenCount > 0 && (
            <div className="px-4 py-2 bg-slate-50 text-[11px] text-slate-500 text-center font-medium">
              +{hiddenCount} pesanan instan lainnya tersedia di halaman pesanan.
            </div>
          )}
        </div>

        {/* Footer Modal */}
        {(summary.shopee_count > 0 || summary.tiktok_count > 0) && (
          <div className="px-5 py-3 bg-slate-50 border-t border-slate-200 flex flex-wrap items-center justify-between gap-2 shrink-0">
            <span className="text-[11px] text-slate-500">
              Total <strong className="text-slate-800">{summary.total}</strong> pesanan instan menunggu pengiriman
            </span>
            <div className="flex items-center gap-2">
              {summary.shopee_count > 0 && (
                <Link
                  href="/shopee-orders?tab=to_ship&sub_tab=unprocessed&order_type=instant"
                  onClick={handleCloseModal}
                  className="inline-flex items-center px-3 py-1.5 rounded-xl bg-[#EE4D2D] hover:bg-[#d63f22] text-white text-xs font-bold transition-colors"
                >
                  Lihat Shopee ({summary.shopee_count})
                </Link>
              )}
              {summary.tiktok_count > 0 && (
                <Link
                  href="/tiktok-orders?tab=to_ship&sub_tab=unprocessed&order_type=instant"
                  onClick={handleCloseModal}
                  className="inline-flex items-center px-3 py-1.5 rounded-xl bg-[#0B132B] hover:bg-[#1E3A8A] text-white text-xs font-bold transition-colors"
                >
                  Lihat TikTok ({summary.tiktok_count})
                </Link>
              )}
            </div>
          </div>
        )}
      </div>
    </div>,
    document.body
  );
}
