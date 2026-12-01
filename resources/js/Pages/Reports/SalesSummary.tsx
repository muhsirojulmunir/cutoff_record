import React, { useState } from 'react';
import { Head, router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';

interface Filters {
  date_from: string;
  date_to: string;
  channel: string;
  search: string;
}

interface Summary {
  total_orders: number;
  total_qty: number;
  total_omset: number;
  total_net_payout: number;
  avg_order_value: number;
  gross_orders: number;
  cancelled_orders: number;
  return_orders: number;
}

interface ChannelRow {
  channel: string;
  orders: number;
  qty: number;
  omset: number;
  net_payout: number;
  share_percent: number;
}

interface DailyRow {
  date: string;
  orders: number;
  qty: number;
  omset: number;
  net_payout: number;
}

interface TopProductRow {
  rank: number;
  sku: string;
  product_name: string;
  orders: number;
  qty: number;
  omset: number;
  net_payout: number;
}

interface CourierRow {
  courier: string;
  orders: number;
  qty: number;
  omset: number;
}

interface Props {
  filters: Filters;
  summary: Summary;
  channelBreakdown: ChannelRow[];
  dailyBreakdown: DailyRow[];
  topProducts: TopProductRow[];
  courierBreakdown: CourierRow[];
}

function formatRupiah(value: number): string {
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0,
  }).format(value || 0);
}

function formatNumber(value: number): string {
  return new Intl.NumberFormat('id-ID').format(value || 0);
}

function formatChannelLabel(code: string): string {
  const up = code.toUpperCase();
  if (up === 'SH') return 'Shopee (SH)';
  if (up === 'TT') return 'TikTok Shop (TT)';
  return code;
}

function toLocalDateStr(d: Date): string {
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

export default function SalesSummary({
  filters,
  summary,
  channelBreakdown,
  dailyBreakdown,
  topProducts,
  courierBreakdown,
}: Props) {
  const [dateFrom, setDateFrom] = useState(filters.date_from);
  const [dateTo, setDateTo] = useState(filters.date_to);
  const [channel, setChannel] = useState(filters.channel || 'ALL');
  const [search, setSearch] = useState(filters.search || '');

  function applyFilters(next?: Partial<Filters>) {
    const params = {
      date_from: next?.date_from ?? dateFrom,
      date_to: next?.date_to ?? dateTo,
      channel: next?.channel ?? channel,
      search: next?.search ?? search,
    };
    router.get('/reports/sales-summary', params, {
      preserveState: true,
      preserveScroll: true,
    });
  }

  function applyPreset(preset: 'today' | '7d' | 'month' | 'last_month') {
    const now = new Date();
    let from = toLocalDateStr(now);
    let to = toLocalDateStr(now);

    if (preset === '7d') {
      const start = new Date(now);
      start.setDate(now.getDate() - 6);
      from = toLocalDateStr(start);
    } else if (preset === 'month') {
      from = toLocalDateStr(new Date(now.getFullYear(), now.getMonth(), 1));
    } else if (preset === 'last_month') {
      from = toLocalDateStr(new Date(now.getFullYear(), now.getMonth() - 1, 1));
      to = toLocalDateStr(new Date(now.getFullYear(), now.getMonth(), 0));
    }

    setDateFrom(from);
    setDateTo(to);
    applyFilters({ date_from: from, date_to: to });
  }

  function exportCsv() {
    const escapeCell = (v: string | number) => `"${String(v).replace(/"/g, '""')}"`;
    const lines: string[] = [
      ['Tanggal', 'Pesanan Valid', 'Qty Terjual', 'Omset (Est. Bersih)', 'Net Payout'].map(escapeCell).join(','),
      ...dailyBreakdown.map((r) =>
        [r.date, r.orders, r.qty, r.omset, r.net_payout].map(escapeCell).join(',')
      ),
      '',
      ['Rank', 'SKU', 'Nama Produk', 'Pesanan', 'Qty Terjual', 'Omset (Est. Bersih)', 'Net Payout']
        .map(escapeCell)
        .join(','),
      ...topProducts.map((p) =>
        [p.rank, p.sku, p.product_name, p.orders, p.qty, p.omset, p.net_payout].map(escapeCell).join(',')
      ),
    ];

    const blob = new Blob(['\uFEFF' + lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `sales-summary-${filters.date_from}_sd_${filters.date_to}.csv`;
    link.click();
    URL.revokeObjectURL(url);
  }

  const maxDailyOmset = Math.max(1, ...dailyBreakdown.map((d) => d.omset));

  return (
    <AppLayout>
      <Head title="Sales Summary — Report" />

      <div className="space-y-6">
        {/* Header & Filter Bar */}
        <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs">
          <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
            <div>
              <div className="inline-flex items-center gap-2 rounded-full bg-slate-100 px-3 py-1 text-[11px] font-bold uppercase tracking-wider text-[#0B132B]">
                <svg className="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
                  <path strokeLinecap="round" strokeLinejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z" />
                </svg>
                Report Super Admin
              </div>
              <h1 className="mt-2 text-2xl font-black tracking-tight text-slate-900">
                Sales Summary
              </h1>
              <p className="mt-0.5 text-sm text-slate-500">
                Ringkasan penjualan real dari pesanan terproses periode{' '}
                <span className="font-semibold text-slate-700">{filters.date_from}</span> s/d{' '}
                <span className="font-semibold text-slate-700">{filters.date_to}</span>
              </p>
            </div>

            <div className="flex flex-wrap items-center gap-2">
              <button
                type="button"
                onClick={() => applyPreset('today')}
                className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
              >
                Hari Ini
              </button>
              <button
                type="button"
                onClick={() => applyPreset('7d')}
                className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
              >
                7 Hari
              </button>
              <button
                type="button"
                onClick={() => applyPreset('month')}
                className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
              >
                Bulan Ini
              </button>
              <button
                type="button"
                onClick={() => applyPreset('last_month')}
                className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
              >
                Bulan Lalu
              </button>
              <button
                type="button"
                onClick={exportCsv}
                className="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-3.5 py-2 text-xs font-bold text-white hover:bg-emerald-700"
              >
                <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
                  <path strokeLinecap="round" strokeLinejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3" />
                </svg>
                Export CSV
              </button>
            </div>
          </div>

          <form
            onSubmit={(e) => {
              e.preventDefault();
              applyFilters();
            }}
            className="mt-5 grid grid-cols-1 gap-3 border-t border-slate-100 pt-4 sm:grid-cols-2 lg:grid-cols-5"
          >
            <div>
              <label className="mb-1 block text-[11px] font-bold uppercase tracking-wider text-slate-500">
                Dari Tanggal
              </label>
              <input
                type="date"
                value={dateFrom}
                onChange={(e) => setDateFrom(e.target.value)}
                className="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-800 focus:border-[#0B132B] focus:bg-white focus:outline-none"
              />
            </div>

            <div>
              <label className="mb-1 block text-[11px] font-bold uppercase tracking-wider text-slate-500">
                Sampai Tanggal
              </label>
              <input
                type="date"
                value={dateTo}
                onChange={(e) => setDateTo(e.target.value)}
                className="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-800 focus:border-[#0B132B] focus:bg-white focus:outline-none"
              />
            </div>

            <div>
              <label className="mb-1 block text-[11px] font-bold uppercase tracking-wider text-slate-500">
                Channel
              </label>
              <select
                value={channel}
                onChange={(e) => {
                  setChannel(e.target.value);
                  applyFilters({ channel: e.target.value });
                }}
                className="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-800 focus:border-[#0B132B] focus:bg-white focus:outline-none"
              >
                <option value="ALL">Semua Channel</option>
                <option value="SH">Shopee (SH)</option>
                <option value="TT">TikTok Shop (TT)</option>
              </select>
            </div>

            <div>
              <label className="mb-1 block text-[11px] font-bold uppercase tracking-wider text-slate-500">
                Cari SKU / Produk
              </label>
              <input
                type="text"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="SKU, nama produk, no pesanan..."
                className="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-800 focus:border-[#0B132B] focus:bg-white focus:outline-none"
              />
            </div>

            <div className="flex items-end gap-2">
              <button
                type="submit"
                className="flex-1 rounded-xl bg-[#0B132B] px-4 py-2 text-sm font-bold text-white hover:bg-slate-800"
              >
                Terapkan
              </button>
            </div>
          </form>
        </div>

        {/* 4 KPI Cards */}
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
              Total Omset (Est. Bersih)
            </span>
            <div className="mt-2 text-2xl font-black text-slate-900">
              {formatRupiah(summary.total_omset)}
            </div>
            <div className="mt-2 text-xs text-slate-500">
              Net Payout tercatat:{' '}
              <span className="font-semibold text-emerald-700">
                {formatRupiah(summary.total_net_payout)}
              </span>
            </div>
          </div>

          <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
              Total Qty Terjual
            </span>
            <div className="mt-2 text-2xl font-black text-slate-900">
              {formatNumber(summary.total_qty)} <span className="text-sm font-semibold text-slate-400">pcs</span>
            </div>
            <div className="mt-2 text-xs text-slate-500">
              Dari <span className="font-semibold text-slate-700">{formatNumber(summary.total_orders)}</span> pesanan valid
            </div>
          </div>

          <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
              Pesanan Valid vs Batal/Retur
            </span>
            <div className="mt-2 text-2xl font-black text-slate-900">
              {formatNumber(summary.total_orders)}
            </div>
            <div className="mt-2 flex items-center gap-3 text-xs">
              <span className="font-semibold text-rose-600">
                Batal: {formatNumber(summary.cancelled_orders)}
              </span>
              <span className="font-semibold text-amber-600">
                Retur/RJ: {formatNumber(summary.return_orders)}
              </span>
            </div>
          </div>

          <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
              Rata-Rata Nilai Order (AOV)
            </span>
            <div className="mt-2 text-2xl font-black text-slate-900">
              {formatRupiah(summary.avg_order_value)}
            </div>
            <div className="mt-2 text-xs text-slate-500">
              Gross order masuk: <span className="font-semibold text-slate-700">{formatNumber(summary.gross_orders)}</span>
            </div>
          </div>
        </div>

        {/* Channel & Ekspedisi Breakdown */}
        <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
          <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs">
            <h2 className="text-base font-bold text-slate-900">Performa per Channel</h2>
            <p className="mt-0.5 text-xs text-slate-500">Kontribusi omset dan unit terjual per marketplace</p>

            <div className="mt-4 space-y-4">
              {channelBreakdown.length === 0 ? (
                <p className="py-6 text-center text-sm text-slate-400">Belum ada data penjualan pada periode ini.</p>
              ) : (
                channelBreakdown.map((ch) => (
                  <div key={ch.channel} className="space-y-1.5">
                    <div className="flex items-center justify-between text-sm">
                      <span className="font-bold text-slate-800">{formatChannelLabel(ch.channel)}</span>
                      <span className="font-bold text-slate-900">
                        {formatRupiah(ch.omset)} ({ch.share_percent}%)
                      </span>
                    </div>
                    <div className="h-2.5 w-full overflow-hidden rounded-full bg-slate-100">
                      <div
                        className={`h-full rounded-full ${ch.channel.toUpperCase() === 'SH' ? 'bg-blue-600' : 'bg-[#0B132B]'}`}
                        style={{ width: `${Math.min(100, Math.max(2, ch.share_percent))}%` }}
                      />
                    </div>
                    <div className="flex items-center justify-between text-xs text-slate-500">
                      <span>{formatNumber(ch.orders)} pesanan</span>
                      <span>{formatNumber(ch.qty)} pcs terjual</span>
                    </div>
                  </div>
                ))
              )}
            </div>
          </div>

          <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs">
            <h2 className="text-base font-bold text-slate-900">Ringkasan Ekspedisi</h2>
            <p className="mt-0.5 text-xs text-slate-500">Distribusi pengiriman berdasarkan kurir</p>

            <div className="mt-4 overflow-x-auto">
              <table className="w-full text-left text-sm">
                <thead>
                  <tr className="border-b border-slate-100 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                    <th className="pb-2">Ekspedisi</th>
                    <th className="pb-2 text-right">Order</th>
                    <th className="pb-2 text-right">Qty</th>
                    <th className="pb-2 text-right">Omset</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {courierBreakdown.length === 0 ? (
                    <tr>
                      <td colSpan={4} className="py-6 text-center text-slate-400">
                        Tidak ada data ekspedisi.
                      </td>
                    </tr>
                  ) : (
                    courierBreakdown.map((c) => (
                      <tr key={c.courier} className="hover:bg-slate-50/70">
                        <td className="py-2.5 font-semibold text-slate-800">{c.courier}</td>
                        <td className="py-2.5 text-right text-slate-700">{formatNumber(c.orders)}</td>
                        <td className="py-2.5 text-right text-slate-700">{formatNumber(c.qty)}</td>
                        <td className="py-2.5 text-right font-semibold text-slate-900">{formatRupiah(c.omset)}</td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>
        </div>

        {/* Daily Breakdown Table */}
        <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs">
          <h2 className="text-base font-bold text-slate-900">Rekap Penjualan Harian</h2>
          <p className="mt-0.5 text-xs text-slate-500">Maksimal 60 hari terakhir dalam rentang filter</p>

          <div className="mt-4 overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead>
                <tr className="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                  <th className="px-3 py-2.5">Tanggal</th>
                  <th className="px-3 py-2.5 text-right">Pesanan</th>
                  <th className="px-3 py-2.5 text-right">Qty</th>
                  <th className="px-3 py-2.5 text-right">Omset</th>
                  <th className="px-3 py-2.5">Grafik</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {dailyBreakdown.length === 0 ? (
                  <tr>
                    <td colSpan={5} className="py-8 text-center text-slate-400">
                      Belum ada transaksi harian pada periode ini.
                    </td>
                  </tr>
                ) : (
                  dailyBreakdown.map((d) => {
                    const widthPct = Math.max(3, Math.round((d.omset / maxDailyOmset) * 100));
                    return (
                      <tr key={d.date} className="hover:bg-slate-50/70">
                        <td className="px-3 py-2.5 font-semibold text-slate-800">{d.date}</td>
                        <td className="px-3 py-2.5 text-right text-slate-700">{formatNumber(d.orders)}</td>
                        <td className="px-3 py-2.5 text-right text-slate-700">{formatNumber(d.qty)}</td>
                        <td className="px-3 py-2.5 text-right font-bold text-slate-900">{formatRupiah(d.omset)}</td>
                        <td className="px-3 py-2.5 w-48">
                          <div className="h-2 w-full rounded-full bg-slate-100">
                            <div
                              className="h-full rounded-full bg-blue-600"
                              style={{ width: `${widthPct}%` }}
                            />
                          </div>
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>
        </div>

        {/* Top 25 SKU Terlaris */}
        <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs">
          <h2 className="text-base font-bold text-slate-900">Top 25 Produk / SKU Terlaris</h2>
          <p className="mt-0.5 text-xs text-slate-500">Diurutkan berdasarkan total qty terjual terbanyak</p>

          <div className="mt-4 overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead>
                <tr className="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                  <th className="px-3 py-2.5">#</th>
                  <th className="px-3 py-2.5">SKU</th>
                  <th className="px-3 py-2.5">Nama Produk</th>
                  <th className="px-3 py-2.5 text-right">Pesanan</th>
                  <th className="px-3 py-2.5 text-right">Qty Terjual</th>
                  <th className="px-3 py-2.5 text-right">Omset</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {topProducts.length === 0 ? (
                  <tr>
                    <td colSpan={6} className="py-8 text-center text-slate-400">
                      Belum ada data SKU terjual pada periode ini.
                    </td>
                  </tr>
                ) : (
                  topProducts.map((p) => (
                    <tr key={p.sku} className="hover:bg-slate-50/70">
                      <td className="px-3 py-2.5 font-bold text-slate-400">{p.rank}</td>
                      <td className="px-3 py-2.5 font-mono text-xs font-semibold text-slate-800">{p.sku}</td>
                      <td className="px-3 py-2.5 text-slate-700">{p.product_name}</td>
                      <td className="px-3 py-2.5 text-right text-slate-700">{formatNumber(p.orders)}</td>
                      <td className="px-3 py-2.5 text-right font-bold text-emerald-700">{formatNumber(p.qty)}</td>
                      <td className="px-3 py-2.5 text-right font-bold text-slate-900">{formatRupiah(p.omset)}</td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </AppLayout>
  );
}
