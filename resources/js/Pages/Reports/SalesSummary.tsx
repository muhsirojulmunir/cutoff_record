import React, { useMemo, useState } from 'react';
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

interface StoreSummaryRow {
  store_name: string;
  total_invoice: number;
  total_quantity: number;
  total_price: number;
  total_discount: number;
  total_hpp: number;
  total_return: number;
  total_hpp_return: number;
  total_fo: number;
  biaya_admin: number;
  total_akhir: number;
  hpp_akhir: number;
  selisih: number;
  margin: number;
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

interface Props {
  filters: Filters;
  summary: Summary;
  storeSummary: StoreSummaryRow[];
  dailyBreakdown: DailyRow[];
  topProducts: TopProductRow[];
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

function formatDecimal(value: number): string {
  return new Intl.NumberFormat('id-ID', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(value || 0);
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
  storeSummary,
  dailyBreakdown,
  topProducts,
}: Props) {
  const [dateFrom, setDateFrom] = useState(filters.date_from);
  const [dateTo, setDateTo] = useState(filters.date_to);
  const [channel, setChannel] = useState(filters.channel || 'ALL');
  const [search, setSearch] = useState(filters.search || '');

  // State DataTable Store Summary (sesuai gambar ke-2)
  const [perPage, setPerPage] = useState<number>(10);
  const [tableSearch, setTableSearch] = useState<string>('');
  const [sortKey, setSortKey] = useState<keyof StoreSummaryRow>('store_name');
  const [sortDir, setSortDir] = useState<'asc' | 'desc'>('asc');
  const [currentPage, setCurrentPage] = useState<number>(1);

  const filteredStores = useMemo(() => {
    const kw = tableSearch.trim().toLowerCase();
    const list = kw
      ? storeSummary.filter((r) => r.store_name.toLowerCase().includes(kw))
      : [...storeSummary];

    list.sort((a, b) => {
      const av = a[sortKey];
      const bv = b[sortKey];
      if (typeof av === 'string' && typeof bv === 'string') {
        return sortDir === 'asc' ? av.localeCompare(bv) : bv.localeCompare(av);
      }
      return sortDir === 'asc' ? Number(av) - Number(bv) : Number(bv) - Number(av);
    });

    return list;
  }, [storeSummary, tableSearch, sortKey, sortDir]);

  const totalEntries = filteredStores.length;
  const totalPages = Math.max(1, Math.ceil(totalEntries / perPage));
  const safePage = Math.min(currentPage, totalPages);
  const startIdx = totalEntries === 0 ? 0 : (safePage - 1) * perPage;
  const endIdx = Math.min(startIdx + perPage, totalEntries);
  const pagedStores = filteredStores.slice(startIdx, endIdx);

  const storeTotals = useMemo(() => {
    const sum = filteredStores.reduce(
      (acc, r) => ({
        total_invoice: acc.total_invoice + r.total_invoice,
        total_quantity: acc.total_quantity + r.total_quantity,
        total_price: acc.total_price + r.total_price,
        total_discount: acc.total_discount + r.total_discount,
        total_hpp: acc.total_hpp + r.total_hpp,
        total_return: acc.total_return + r.total_return,
        total_hpp_return: acc.total_hpp_return + r.total_hpp_return,
        total_fo: acc.total_fo + r.total_fo,
        biaya_admin: acc.biaya_admin + r.biaya_admin,
        total_akhir: acc.total_akhir + r.total_akhir,
        hpp_akhir: acc.hpp_akhir + r.hpp_akhir,
        selisih: acc.selisih + r.selisih,
      }),
      {
        total_invoice: 0,
        total_quantity: 0,
        total_price: 0,
        total_discount: 0,
        total_hpp: 0,
        total_return: 0,
        total_hpp_return: 0,
        total_fo: 0,
        biaya_admin: 0,
        total_akhir: 0,
        hpp_akhir: 0,
        selisih: 0,
      }
    );
    const margin = sum.total_akhir > 0 ? (sum.selisih / sum.total_akhir) * 100 : 0;
    return { ...sum, margin };
  }, [filteredStores]);

  function handleSort(key: keyof StoreSummaryRow) {
    if (sortKey === key) {
      setSortDir((d) => (d === 'asc' ? 'desc' : 'asc'));
    } else {
      setSortKey(key);
      setSortDir(key === 'store_name' ? 'asc' : 'desc');
    }
    setCurrentPage(1);
  }

  function exportStoreExcelCsv() {
    const esc = (v: string | number) => `"${String(v).replace(/"/g, '""')}"`;
    const headers = [
      'STORE NAME',
      'TOTAL INVOICE',
      'TOTAL QUANTITY',
      'TOTAL PRICE',
      'TOTAL DISCOUNT',
      'TOTAL HPP',
      'TOTAL RETURN',
      'TOTAL HPP RETURN',
      'TOTAL FO',
      'BIAYA ADMIN (7%)',
      'TOTAL AKHIR',
      'HPP AKHIR',
      'SELISIH',
      'MARGIN (%)',
    ];
    const rows = filteredStores.map((r) => [
      r.store_name,
      r.total_invoice,
      r.total_quantity,
      r.total_price,
      r.total_discount,
      r.total_hpp,
      r.total_return,
      r.total_hpp_return,
      r.total_fo,
      r.biaya_admin,
      r.total_akhir,
      r.hpp_akhir,
      r.selisih,
      r.margin.toFixed(2),
    ]);
    rows.push([
      'Total',
      storeTotals.total_invoice,
      storeTotals.total_quantity,
      storeTotals.total_price,
      storeTotals.total_discount,
      storeTotals.total_hpp,
      storeTotals.total_return,
      storeTotals.total_hpp_return,
      storeTotals.total_fo,
      storeTotals.biaya_admin,
      storeTotals.total_akhir,
      storeTotals.hpp_akhir,
      storeTotals.selisih,
      storeTotals.margin.toFixed(2),
    ]);
    const csv = [headers.map(esc).join(','), ...rows.map((r) => r.map(esc).join(','))].join('\n');
    const blob = new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `store-sales-summary-${filters.date_from}_sd_${filters.date_to}.csv`;
    link.click();
    URL.revokeObjectURL(url);
  }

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

        {/* Store Sales Summary Table (DataTable Style) */}
        <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-2xs">
          {/* Top Controls: Show entries + PDF/Excel + Search */}
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div className="flex flex-wrap items-center gap-3">
              <div className="flex items-center gap-2 text-sm text-slate-600">
                <span>Show</span>
                <select
                  value={perPage}
                  onChange={(e) => {
                    setPerPage(Number(e.target.value));
                    setCurrentPage(1);
                  }}
                  className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm text-slate-800 focus:border-[#0B132B] focus:outline-none"
                >
                  <option value={10}>10</option>
                  <option value={25}>25</option>
                  <option value={50}>50</option>
                  <option value={100}>100</option>
                </select>
                <span>entries</span>
              </div>

              <div className="inline-flex overflow-hidden rounded-lg border border-slate-300 bg-slate-50">
                <button
                  type="button"
                  onClick={() => window.print()}
                  title="Cetak / Simpan PDF"
                  className="border-r border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-100"
                >
                  <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.8}>
                    <path strokeLinecap="round" strokeLinejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z" />
                  </svg>
                </button>
                <button
                  type="button"
                  onClick={exportStoreExcelCsv}
                  title="Download Excel / CSV"
                  className="px-3 py-1.5 text-slate-700 hover:bg-slate-100"
                >
                  <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.8}>
                    <path strokeLinecap="round" strokeLinejoin="round" d="M3.375 19.5h17.25m-17.25 0a1.125 1.125 0 01-1.125-1.125M3.375 19.5h7.5c.621 0 1.125-.504 1.125-1.125m-9.75 0V5.625m0 12.75v-1.5c0-.621.504-1.125 1.125-1.125m18.375 2.625V5.625m0 12.75c0 .621-.504 1.125-1.125 1.125m1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125m0 3.75h-7.5A1.125 1.125 0 0112 18.375m9.75-12.75c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125m19.5 0v1.5c0 .621-.504 1.125-1.125 1.125M2.25 5.625v1.5c0 .621.504 1.125 1.125 1.125m0 0h17.25m-17.25 0h7.5c.621 0 1.125.504 1.125 1.125M3.375 8.25c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125m17.25-3.75h-7.5c-.621 0-1.125.504-1.125 1.125m8.625-1.125c.621 0 1.125.504 1.125 1.125v1.5c0 .621-.504 1.125-1.125 1.125m-17.25 0h7.5m-7.5 0c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125M12 10.875v-1.5m0 1.5c0 .621-.504 1.125-1.125 1.125M12 10.875c0 .621.504 1.125 1.125 1.125m-2.25 0c.621 0 1.125.504 1.125 1.125M10.875 12h-7.5c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125h7.5m-7.5 0h7.5" />
                  </svg>
                </button>
              </div>
            </div>

            <div className="flex items-center gap-2 text-sm text-slate-600">
              <span>Search:</span>
              <input
                type="text"
                value={tableSearch}
                onChange={(e) => {
                  setTableSearch(e.target.value);
                  setCurrentPage(1);
                }}
                placeholder=""
                className="w-48 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm text-slate-800 focus:border-[#0B132B] focus:outline-none"
              />
            </div>
          </div>

          {/* Horizontal Scrollable Table */}
          <div className="mt-4 overflow-x-auto border-y border-slate-200">
            <table className="w-full min-w-[1280px] text-left text-xs">
              <thead>
                <tr className="border-b border-slate-200 bg-white text-[11px] font-bold uppercase tracking-wider text-slate-600">
                  {(
                    [
                      ['store_name', 'STORE NAME', 'left'],
                      ['total_invoice', 'TOTAL INVOICE', 'right'],
                      ['total_quantity', 'TOTAL QUANTITY', 'right'],
                      ['total_price', 'TOTAL PRICE', 'right'],
                      ['total_discount', 'TOTAL DISCOUNT', 'right'],
                      ['total_hpp', 'TOTAL HPP', 'right'],
                      ['total_return', 'TOTAL RETURN', 'right'],
                      ['total_hpp_return', 'TOTAL HPP RETURN', 'right'],
                      ['total_fo', 'TOTAL FO', 'right'],
                      ['biaya_admin', 'BIAYA ADMIN (7%)', 'right'],
                      ['total_akhir', 'TOTAL AKHIR', 'right'],
                      ['hpp_akhir', 'HPP AKHIR', 'right'],
                      ['selisih', 'SELISIH', 'right'],
                      ['margin', 'MARGIN', 'right'],
                    ] as [keyof StoreSummaryRow, string, 'left' | 'right'][]
                  ).map(([key, label, align]) => {
                    const active = sortKey === key;
                    return (
                      <th
                        key={key}
                        onClick={() => handleSort(key)}
                        className={`cursor-pointer select-none px-3 py-3 whitespace-nowrap hover:bg-slate-50 ${
                          align === 'right' ? 'text-right' : 'text-left'
                        }`}
                      >
                        <span className="inline-flex items-center gap-1">
                          {label}
                          <span className={`text-[10px] ${active ? 'text-slate-900' : 'text-slate-300'}`}>
                            {active ? (sortDir === 'asc' ? '▲' : '▼') : '↕'}
                          </span>
                        </span>
                      </th>
                    );
                  })}
                </tr>
              </thead>

              <tbody className="divide-y divide-slate-100">
                {pagedStores.length === 0 ? (
                  <tr>
                    <td colSpan={14} className="bg-slate-50/70 py-5 text-center text-sm text-slate-500">
                      No data available in table
                    </td>
                  </tr>
                ) : (
                  pagedStores.map((row) => (
                    <tr key={row.store_name} className="hover:bg-slate-50/80">
                      <td className="px-3 py-3 font-semibold text-slate-800 whitespace-nowrap">
                        {row.store_name}
                      </td>
                      <td className="px-3 py-3 text-right tabular-nums text-slate-700">
                        {formatNumber(row.total_invoice)}
                      </td>
                      <td className="px-3 py-3 text-right tabular-nums text-slate-700">
                        {formatNumber(row.total_quantity)}
                      </td>
                      <td className="px-3 py-3 text-right tabular-nums text-slate-700">
                        {formatDecimal(row.total_price)}
                      </td>
                      <td className="px-3 py-3 text-right tabular-nums text-slate-700">
                        {formatDecimal(row.total_discount)}
                      </td>
                      <td className="px-3 py-3 text-right tabular-nums text-slate-700">
                        {formatDecimal(row.total_hpp)}
                      </td>
                      <td className="px-3 py-3 text-right tabular-nums text-rose-600">
                        {formatDecimal(row.total_return)}
                      </td>
                      <td className="px-3 py-3 text-right tabular-nums text-slate-700">
                        {formatDecimal(row.total_hpp_return)}
                      </td>
                      <td className="px-3 py-3 text-right tabular-nums text-slate-700">
                        {formatDecimal(row.total_fo)}
                      </td>
                      <td className="px-3 py-3 text-right tabular-nums text-amber-700">
                        {formatDecimal(row.biaya_admin)}
                      </td>
                      <td className="px-3 py-3 text-right tabular-nums font-semibold text-slate-900">
                        {formatDecimal(row.total_akhir)}
                      </td>
                      <td className="px-3 py-3 text-right tabular-nums text-slate-700">
                        {formatDecimal(row.hpp_akhir)}
                      </td>
                      <td
                        className={`px-3 py-3 text-right tabular-nums font-bold ${
                          row.selisih >= 0 ? 'text-emerald-700' : 'text-rose-600'
                        }`}
                      >
                        {formatDecimal(row.selisih)}
                      </td>
                      <td className="px-3 py-3 text-right tabular-nums font-bold text-slate-800">
                        {formatDecimal(row.margin)}%
                      </td>
                    </tr>
                  ))
                )}
              </tbody>

              <tfoot>
                <tr className="border-t-2 border-slate-200 bg-slate-50/70 font-bold text-slate-800">
                  <td className="px-3 py-3">Total</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatNumber(storeTotals.total_invoice)}</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatNumber(storeTotals.total_quantity)}</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatDecimal(storeTotals.total_price)}</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatDecimal(storeTotals.total_discount)}</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatDecimal(storeTotals.total_hpp)}</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatDecimal(storeTotals.total_return)}</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatDecimal(storeTotals.total_hpp_return)}</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatDecimal(storeTotals.total_fo)}</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatDecimal(storeTotals.biaya_admin)}</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatDecimal(storeTotals.total_akhir)}</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatDecimal(storeTotals.hpp_akhir)}</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatDecimal(storeTotals.selisih)}</td>
                  <td className="px-3 py-3 text-right tabular-nums">{formatDecimal(storeTotals.margin)}%</td>
                </tr>
              </tfoot>
            </table>
          </div>

          {/* Bottom Pagination */}
          <div className="mt-4 flex flex-col gap-2 text-sm text-slate-600 sm:flex-row sm:items-center sm:justify-between">
            <div>
              Showing {totalEntries === 0 ? 0 : startIdx + 1} to {endIdx} of {totalEntries} entries
            </div>
            <div className="flex items-center gap-4">
              <button
                type="button"
                disabled={safePage <= 1}
                onClick={() => setCurrentPage((p) => Math.max(1, p - 1))}
                className="font-medium text-slate-600 hover:text-slate-900 disabled:cursor-not-allowed disabled:text-slate-300"
              >
                Previous
              </button>
              <button
                type="button"
                disabled={safePage >= totalPages}
                onClick={() => setCurrentPage((p) => Math.min(totalPages, p + 1))}
                className="font-medium text-slate-600 hover:text-slate-900 disabled:cursor-not-allowed disabled:text-slate-300"
              >
                Next
              </button>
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
