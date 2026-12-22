import { Head, router, usePage } from '@inertiajs/react';
import { Fragment, useState } from 'react';
import * as XLSX from 'xlsx';
import AppLayout from '../../Layouts/AppLayout';
import { PageProps } from '../../Types';
import { parseKartuPiutangDetailed, SkippedPiutangRow } from '../../Utils/parseKartuPiutang';

interface PiutangPreviewItem {
  order_number: string;
  current_jl: string | null;
  new_jl: string;
  new_gift_jl?: string | null;
  debet?: number | null;
  gift_debet?: number | null;
  is_changed: boolean;
}

interface PiutangUnmatchedItem {
  order_number: string;
  jl_number: string;
  debet?: number | null;
  reason: string;
}

interface PiutangPreviewData {
  total_excel: number;
  total_matched: number;
  total_unmatched: number;
  total_changed: number;
  matched: PiutangPreviewItem[];
  unmatched: PiutangUnmatchedItem[];
  skipped: SkippedPiutangRow[];
}

interface SettlementRow {
  id: number;
  transaction_at: string;
  transaction_type: string;
  description: string | null;
  order_number: string | null;
  jl_number: string | null;
  bruto: number | null;
  bruto_revisi: number | null;
  transaction_kind: string | null;
  amount: number;
  status: string | null;
  ending_balance: number;
  is_withdrawal: boolean;
  batch_sum: number | null;
  batch_bruto: number | null;
  batch_count: number | null;
  batch_diff: number | null;
  batch_start: string | null;
}

interface Props extends PageProps {
  settlements: {
    data: SettlementRow[];
    current_page: number;
    last_page: number;
    total: number;
    links: { url: string | null; label: string; active: boolean }[];
  };
  summary: {
    total_rows: number;
    total_inflow: number;
    total_withdrawals: number;
    unwithdrawn_sum: number;
    unwithdrawn_bruto: number;
    unwithdrawn_count: number;
    missing_jl_count: number;
    missing_bruto_count: number;
  };
  filters: {
    search: string;
    type: string;
    date_from: string;
    date_to: string;
  };
}

const fmtRp = (val: number | null | undefined) => {
  if (val === null || val === undefined) return '—';
  const rounded = Math.round(val);
  const sign = rounded < 0 ? '-' : '';
  return `${sign}Rp ${Math.abs(rounded).toLocaleString('id-ID')}`;
};

const fmtNum = (val: number | null | undefined) => {
  if (val === null || val === undefined) return '—';
  return Math.round(val).toLocaleString('id-ID');
};

export default function PelunasanShIndex({ settlements, summary, filters }: Props) {
  const { flash } = usePage<PageProps>().props;
  const [search, setSearch] = useState(filters.search || '');
  const [dateFrom, setDateFrom] = useState(filters.date_from || '');
  const [dateTo, setDateTo] = useState(filters.date_to || '');
  const [uploading, setUploading] = useState(false);
  const [editingRow, setEditingRow] = useState<SettlementRow | null>(null);
  const [editDesc, setEditDesc] = useState('');
  const [editBrutoRevisi, setEditBrutoRevisi] = useState('');
  const [savingEdit, setSavingEdit] = useState(false);
  const [parsingPiutang, setParsingPiutang] = useState(false);
  const [piutangPreview, setPiutangPreview] = useState<PiutangPreviewData | null>(null);
  const [previewTab, setPreviewTab] = useState<'matched' | 'unmatched'>('matched');
  const [savingPiutang, setSavingPiutang] = useState(false);

  function applyFilters(nextType = filters.type, nextSearch = search, nextFrom = dateFrom, nextTo = dateTo) {
    router.get(
      '/pelunasan-sh',
      { type: nextType, search: nextSearch, date_from: nextFrom, date_to: nextTo },
      { preserveState: true, replace: true }
    );
  }

  function handleUploadShopeeExcel(file: File) {
    setUploading(true);
    const reader = new FileReader();
    reader.onload = (e) => {
      try {
        const buffer = e.target?.result;
        if (!buffer) throw new Error('File kosong atau gagal dibaca.');
        const wb = XLSX.read(buffer, { type: 'array' });
        const ws = wb.Sheets[wb.SheetNames[0]];
        const rows: any[][] = XLSX.utils.sheet_to_json(ws, { header: 1, raw: true, defval: '' });

        let headerIdx = -1;
        let idxTgl = 0;
        let idxTipe = 1;
        let idxDesc = 2;
        let idxOrder = 3;
        let idxJenis = 4;
        let idxJumlah = 5;
        let idxStatus = 6;
        let idxSaldo = 7;

        for (let r = 0; r < Math.min(35, rows.length); r++) {
          const row = rows[r];
          if (!Array.isArray(row)) continue;
          const lower = row.map((c) => String(c ?? '').trim().toLowerCase());
          const tglCol = lower.findIndex((c) => c.includes('tanggal transaksi'));
          const tipeCol = lower.findIndex((c) => c.includes('tipe transaksi'));
          if (tglCol !== -1 && tipeCol !== -1) {
            headerIdx = r;
            idxTgl = tglCol;
            idxTipe = tipeCol;
            idxDesc = lower.findIndex((c) => c.includes('deskripsi'));
            idxOrder = lower.findIndex((c) => c.includes('no. pesanan') || c.includes('no pesanan'));
            idxJenis = lower.findIndex((c) => c.includes('jenis transaksi'));
            idxJumlah = lower.findIndex((c) => c === 'jumlah');
            idxStatus = lower.findIndex((c) => c === 'status');
            idxSaldo = lower.findIndex((c) => c.includes('saldo akhir'));
            break;
          }
        }

        if (headerIdx === -1) {
          alert('Header "Tanggal Transaksi" & "Tipe Transaksi" tidak ditemukan. Pastikan upload file my_balance_transaction_report.shopee.*.xlsx.');
          setUploading(false);
          return;
        }

        const parsed: any[] = [];
        for (let r = headerIdx + 1; r < rows.length; r++) {
          const row = rows[r];
          if (!Array.isArray(row)) continue;
          const rawTgl = String(row[idxTgl] ?? '').trim();
          const rawTipe = String(row[idxTipe] ?? '').trim();
          if (!rawTgl || !rawTipe) continue;

          const amount = Number(row[idxJumlah]);
          const endingBal = Number(row[idxSaldo]);
          if (Number.isNaN(amount) || Number.isNaN(endingBal)) continue;

          parsed.push({
            transaction_at: rawTgl,
            transaction_type: rawTipe,
            description: idxDesc !== -1 ? String(row[idxDesc] ?? '').trim() : '',
            order_number: idxOrder !== -1 ? String(row[idxOrder] ?? '').trim() : '',
            transaction_kind: idxJenis !== -1 ? String(row[idxJenis] ?? '').trim() : '',
            amount,
            status: idxStatus !== -1 ? String(row[idxStatus] ?? '').trim() : '',
            ending_balance: endingBal,
          });
        }

        if (parsed.length === 0) {
          alert('Tidak ada baris transaksi valid ditemukan di Excel ini.');
          setUploading(false);
          return;
        }

        router.post(
          '/pelunasan-sh/import',
          { rows: parsed },
          {
            preserveScroll: true,
            onFinish: () => setUploading(false),
          }
        );
      } catch (err: any) {
        alert(err?.message || 'Gagal membaca file Excel.');
        setUploading(false);
      }
    };
    reader.readAsArrayBuffer(file);
  }

  function handleUploadKartuPiutang(file: File) {
    setParsingPiutang(true);
    const reader = new FileReader();
    reader.onload = async (e) => {
      try {
        const buffer = e.target?.result;
        if (!buffer) throw new Error('File kosong atau gagal dibaca.');
        const parsed = parseKartuPiutangDetailed(buffer as ArrayBuffer);
        if (parsed.items.length === 0) {
          alert('Tidak ditemukan pasangan Nomor JL & Nomor Pesanan di file Excel ini.');
          return;
        }
        const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
        const res = await fetch('/cut-off-orders/import-jl/preview', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken,
          },
          body: JSON.stringify({ items: parsed.items }),
        });
        const data = await res.json();
        if (!res.ok || !data?.success) {
          alert(data?.message || 'Gagal mencocokkan Kartu Piutang dengan data ERP.');
          return;
        }
        const sortedMatched: PiutangPreviewItem[] = [...(data.matched || [])].sort(
          (a, b) => Number(b.is_changed) - Number(a.is_changed)
        );
        setPreviewTab('matched');
        setPiutangPreview({
          total_excel: data.total_excel,
          total_matched: data.total_matched,
          total_unmatched: data.total_unmatched,
          total_changed: data.total_changed,
          matched: sortedMatched,
          unmatched: data.unmatched || [],
          skipped: parsed.skippedRows,
        });
      } catch (err: any) {
        alert(err?.message || 'Gagal membaca file Excel Kartu Piutang.');
      } finally {
        setParsingPiutang(false);
      }
    };
    reader.readAsArrayBuffer(file);
  }

  function handleSwapPiutangPair(orderNumber: string) {
    if (!piutangPreview) return;
    setPiutangPreview({
      ...piutangPreview,
      matched: piutangPreview.matched.map((m) => {
        if (m.order_number !== orderNumber || !m.new_gift_jl) return m;
        return {
          ...m,
          new_jl: m.new_gift_jl,
          new_gift_jl: m.new_jl,
          debet: m.gift_debet ?? null,
          gift_debet: m.debet ?? null,
        };
      }),
    });
  }

  function handleConfirmPiutang() {
    if (!piutangPreview) return;
    const toSave = piutangPreview.matched.filter((m) => m.is_changed);
    if (toSave.length === 0) return;
    setSavingPiutang(true);
    router.post(
      '/cut-off-orders/import-jl',
      {
        items: toSave.map((m) => ({
          order_number: m.order_number,
          jl_number: m.new_jl,
          debet: m.debet ?? null,
          gift_jl_number: m.new_gift_jl ?? null,
        })),
      },
      {
        preserveScroll: true,
        onSuccess: () => setPiutangPreview(null),
        onFinish: () => setSavingPiutang(false),
      }
    );
  }

  function openEditModal(row: SettlementRow) {
    setEditingRow(row);
    setEditDesc(row.description || '');
    setEditBrutoRevisi(row.bruto_revisi !== null && row.bruto_revisi !== undefined ? String(row.bruto_revisi) : '');
  }

  function handleSaveEdit(e: React.FormEvent) {
    e.preventDefault();
    if (!editingRow) return;
    setSavingEdit(true);
    router.put(
      `/pelunasan-sh/${editingRow.id}`,
      {
        description: editDesc.trim() || null,
        bruto_revisi: editBrutoRevisi.trim() !== '' ? Number(editBrutoRevisi) : null,
      },
      {
        preserveScroll: true,
        onSuccess: () => setEditingRow(null),
        onFinish: () => setSavingEdit(false),
      }
    );
  }

  return (
    <AppLayout title="Pelunasan SH Utama">
      <Head title="Pelunasan SH Utama" />

      <div className="space-y-5">
        {/* Header */}
        <div className="rounded-2xl border border-slate-200 bg-white p-5 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
          <div>
            <h1 className="text-lg font-bold text-slate-900">Pelunasan SH Utama (Penghasilan Shopee)</h1>
            <p className="text-xs text-slate-500 mt-0.5">
              Upload laporan <span className="font-mono font-semibold text-slate-700">my_balance_transaction_report.shopee.*.xlsx</span>. Kolom <strong>JL</strong> &amp; <strong>BRUTO (Debet Kartu Piutang)</strong> otomatis terhubung dari data upload admin di Pesanan Cut Off.
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-2.5 shrink-0">
            <label className="cursor-pointer inline-flex items-center gap-2 px-3.5 py-2 rounded-xl border border-blue-600 bg-blue-50 hover:bg-blue-100 text-blue-700 text-xs font-bold">
              <span>{parsingPiutang ? 'Membaca...' : 'Import No. JL & Bruto'}</span>
              <input
                type="file"
                accept=".xlsx,.xls"
                disabled={parsingPiutang}
                onChange={(e) => {
                  const f = e.target.files?.[0];
                  if (f) handleUploadKartuPiutang(f);
                  e.target.value = '';
                }}
                className="hidden"
              />
            </label>

            <label className="cursor-pointer inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-[#0B132B] hover:bg-slate-800 text-white text-xs font-bold shadow-xs">
              <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={2} stroke="currentColor" className="w-4 h-4">
                <path strokeLinecap="round" strokeLinejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5m-13.5-9L12 3m0 0l4.5 4.5M12 3v13.5" />
              </svg>
              <span>{uploading ? 'Mengimport...' : 'Import Excel Shopee'}</span>
              <input
                type="file"
                accept=".xlsx,.xls"
                disabled={uploading}
                onChange={(e) => {
                  const f = e.target.files?.[0];
                  if (f) handleUploadShopeeExcel(f);
                  e.target.value = '';
                }}
                className="hidden"
              />
            </label>
          </div>
        </div>

        {(summary.missing_jl_count > 0 || summary.missing_bruto_count > 0) && (
          <div className="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs text-amber-900 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
            <div>
              <strong>Perhatian:</strong> Admin belum mengupload Kartu Piutang untuk semua transaksi (Belum JL: <strong>{summary.missing_jl_count}</strong>, Belum Bruto: <strong>{summary.missing_bruto_count}</strong>). Anda bisa klik <strong>Import No. JL &amp; Bruto</strong> di atas untuk mengisi langsung dari Excel Kartu Piutang.
            </div>
          </div>
        )}

        {flash?.success && (
          <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-800">
            {flash.success}
          </div>
        )}
        {flash?.error && (
          <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs font-medium text-rose-800">
            {flash.error}
          </div>
        )}

        {/* KPI Cards */}
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <div className="rounded-2xl border border-slate-200 bg-white p-4">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Saldo Berjalan (Belum Ditarik)</span>
            <p className="text-xl font-bold text-blue-700 mt-1">{fmtRp(summary.unwithdrawn_sum)}</p>
            <span className="text-[11px] text-slate-500">{summary.unwithdrawn_count} transaksi sejak penarikan terakhir</span>
          </div>

          <div className="rounded-2xl border border-slate-200 bg-white p-4">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Total Penarikan Dana</span>
            <p className="text-xl font-bold text-slate-900 mt-1">{fmtRp(summary.total_withdrawals)}</p>
            <span className="text-[11px] text-slate-500">Akumulasi penarikan dari {summary.total_rows} baris</span>
          </div>

          <button
            type="button"
            onClick={() => applyFilters('missing_jl')}
            className="text-left rounded-2xl border border-slate-200 bg-white p-4 hover:border-amber-300 transition-colors"
          >
            <span className="text-[11px] font-bold uppercase tracking-wider text-amber-700">Pesanan Belum Ada JL</span>
            <p className="text-xl font-bold text-slate-900 mt-1">{summary.missing_jl_count}</p>
            <span className="text-[11px] text-slate-500">Klik untuk filter pesanan tanpa No. JL</span>
          </button>

          <button
            type="button"
            onClick={() => applyFilters('missing_bruto')}
            className="text-left rounded-2xl border border-slate-200 bg-white p-4 hover:border-rose-300 transition-colors"
          >
            <span className="text-[11px] font-bold uppercase tracking-wider text-rose-700">Pesanan Belum Ada Bruto</span>
            <p className="text-xl font-bold text-slate-900 mt-1">{summary.missing_bruto_count}</p>
            <span className="text-[11px] text-slate-500">Menunggu upload Kartu Piutang admin</span>
          </button>
        </div>

        {/* Filter & Table */}
        <div className="rounded-2xl border border-slate-200 bg-white overflow-hidden">
          <div className="p-4 border-b border-slate-100 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
            <div className="inline-flex flex-wrap rounded-xl bg-slate-100 p-1 text-xs">
              {[
                { key: 'all', label: 'Semua' },
                { key: 'withdrawal', label: 'Penarikan Dana' },
                { key: 'missing_jl', label: `Belum JL (${summary.missing_jl_count})` },
                { key: 'missing_bruto', label: `Belum Bruto (${summary.missing_bruto_count})` },
              ].map((t) => (
                <button
                  key={t.key}
                  type="button"
                  onClick={() => applyFilters(t.key)}
                  className={`px-3 py-1.5 rounded-lg font-semibold transition-colors ${
                    filters.type === t.key ? 'bg-white text-slate-900 shadow-2xs' : 'text-slate-600 hover:text-slate-900'
                  }`}
                >
                  {t.label}
                </button>
              ))}
            </div>

            <form
              onSubmit={(e) => {
                e.preventDefault();
                applyFilters(filters.type, search, dateFrom, dateTo);
              }}
              className="flex flex-wrap items-center gap-2"
            >
              <input
                type="date"
                value={dateFrom}
                onChange={(e) => setDateFrom(e.target.value)}
                className="px-2.5 py-1.5 rounded-xl bg-slate-50 border border-slate-200 text-xs text-slate-700"
              />
              <span className="text-xs text-slate-400">s/d</span>
              <input
                type="date"
                value={dateTo}
                onChange={(e) => setDateTo(e.target.value)}
                className="px-2.5 py-1.5 rounded-xl bg-slate-50 border border-slate-200 text-xs text-slate-700"
              />
              <input
                type="text"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Cari no. pesanan, JL, deskripsi..."
                className="px-3 py-1.5 rounded-xl bg-slate-50 border border-slate-200 text-xs text-slate-700 w-52"
              />
              <button type="submit" className="px-3 py-1.5 rounded-xl bg-[#0B132B] text-white text-xs font-semibold">
                Cari
              </button>
            </form>
          </div>

          <div className="overflow-x-auto">
            <table className="w-full text-left border-collapse text-xs">
              <thead className="bg-amber-300/60 text-[11px] font-bold uppercase tracking-wider text-slate-900 border-b border-slate-200">
                <tr>
                  <th className="py-2.5 px-3">TGL</th>
                  <th className="py-2.5 px-3">Tipe Transaksi</th>
                  <th className="py-2.5 px-3">Deskripsi</th>
                  <th className="py-2.5 px-3">No. Pesanan</th>
                  <th className="py-2.5 px-3">JL</th>
                  <th className="py-2.5 px-3 text-right">BRUTO</th>
                  <th className="py-2.5 px-3 text-right">Bruto Revisi</th>
                  <th className="py-2.5 px-3">Jenis</th>
                  <th className="py-2.5 px-3 text-right">Jumlah</th>
                  <th className="py-2.5 px-3">Status</th>
                  <th className="py-2.5 px-3 text-right">Saldo Akhir</th>
                  <th className="py-2.5 px-3 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {settlements.data.length === 0 ? (
                  <tr>
                    <td colSpan={12} className="py-12 text-center text-slate-400">
                      Belum ada data pelunasan. Klik <strong>Import Excel Shopee</strong> untuk mengunggah laporan.
                    </td>
                  </tr>
                ) : (
                  settlements.data.map((row) => (
                    <Fragment key={row.id}>
                      {row.is_withdrawal && (
                        <tr className="bg-slate-100/70">
                          <td colSpan={12} className="py-1.5 px-3 text-[11px] font-semibold text-slate-600">
                            Penarikan Dana — Hitung Bawah → Atas ({row.batch_count ?? 0} transaksi
                            {row.batch_start ? ` sejak ${row.batch_start}` : ''}): Total ={' '}
                            <span className="text-slate-900 font-bold">{fmtRp(row.batch_sum)}</span>
                            {row.batch_diff !== null && row.batch_diff !== 0 && (
                              <span className="ml-2 text-rose-600 font-bold">(Selisih: {fmtRp(row.batch_diff)})</span>
                            )}
                          </td>
                        </tr>
                      )}
                      <tr className={row.is_withdrawal ? 'bg-amber-50/40 font-semibold' : 'hover:bg-slate-50/70'}>
                        <td className="py-2 px-3 whitespace-nowrap font-mono text-[11px] text-slate-700">
                          {new Date(row.transaction_at).toLocaleString('sv-SE', { timeZone: 'Asia/Jakarta' })}
                        </td>
                        <td className="py-2 px-3 whitespace-nowrap text-slate-800">{row.transaction_type}</td>
                        <td className="py-2 px-3 text-slate-700 max-w-[230px] truncate" title={row.description || ''}>
                          {row.description || '—'}
                        </td>
                        <td className="py-2 px-3 whitespace-nowrap font-mono text-slate-900">{row.order_number || '-'}</td>
                        <td className="py-2 px-3 whitespace-nowrap font-mono">
                          {row.jl_number ? (
                            <span className="text-slate-900 font-semibold">{row.jl_number}</span>
                          ) : row.order_number ? (
                            <span className="text-rose-500 text-[11px]">#N/A</span>
                          ) : (
                            <span className="text-slate-400">—</span>
                          )}
                        </td>
                        <td className="py-2 px-3 whitespace-nowrap text-right font-mono text-slate-800">
                          {row.bruto !== null ? fmtNum(row.bruto) : ''}
                        </td>
                        <td className="py-2 px-3 whitespace-nowrap text-right font-mono text-blue-700">
                          {row.bruto_revisi !== null ? fmtNum(row.bruto_revisi) : ''}
                        </td>
                        <td className="py-2 px-3 whitespace-nowrap text-slate-600">{row.transaction_kind || '—'}</td>
                        <td
                          className={`py-2 px-3 whitespace-nowrap text-right font-mono ${
                            row.is_withdrawal
                              ? 'bg-[#FFFF00] text-slate-950 font-black text-base'
                              : row.amount < 0
                              ? 'text-rose-600'
                              : 'text-slate-900'
                          }`}
                        >
                          {fmtNum(row.amount)}
                        </td>
                        <td className="py-2 px-3 whitespace-nowrap text-slate-600">{row.status || '—'}</td>
                        <td className="py-2 px-3 whitespace-nowrap text-right font-mono text-slate-700">
                          {fmtNum(row.ending_balance)}
                        </td>
                        <td className="py-2 px-3 whitespace-nowrap text-right">
                          <button
                            type="button"
                            onClick={() => openEditModal(row)}
                            className="px-2 py-1 rounded-lg border border-slate-200 hover:bg-slate-100 text-[11px] font-semibold text-slate-700"
                          >
                            Edit
                          </button>
                        </td>
                      </tr>
                    </Fragment>
                  ))
                )}
              </tbody>
            </table>
          </div>

          {settlements.last_page > 1 && (
            <div className="p-4 border-t border-slate-100 flex items-center justify-between text-xs text-slate-500">
              <span>
                Halaman {settlements.current_page} dari {settlements.last_page} (Total {settlements.total})
              </span>
              <div className="flex items-center gap-1">
                {settlements.links.map((link, idx) => (
                  <button
                    key={idx}
                    type="button"
                    disabled={!link.url || link.active}
                    onClick={() => link.url && router.visit(link.url, { preserveState: true })}
                    className={`px-2.5 py-1 rounded-lg border text-xs ${
                      link.active
                        ? 'bg-[#0B132B] text-white border-[#0B132B]'
                        : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50 disabled:opacity-40'
                    }`}
                    dangerouslySetInnerHTML={{ __html: link.label }}
                  />
                ))}
              </div>
            </div>
          )}
        </div>
      </div>

      {/* Modal Edit Deskripsi / Bruto Revisi */}
      {editingRow && (
        <div
          className="fixed inset-0 z-[9999] bg-slate-950/50 backdrop-blur-xs flex items-center justify-center p-4"
          onClick={() => !savingEdit && setEditingRow(null)}
        >
          <form
            onSubmit={handleSaveEdit}
            onClick={(e) => e.stopPropagation()}
            className="w-full max-w-md rounded-2xl bg-white border border-slate-200 p-5 space-y-4 shadow-xl"
          >
            <h3 className="font-bold text-slate-900 text-sm">
              Edit Baris Pelunasan ({editingRow.order_number || editingRow.transaction_type})
            </h3>
            <div>
              <label className="block text-xs font-semibold text-slate-700 mb-1">Deskripsi (misal kode BBM Penarikan Dana)</label>
              <input
                type="text"
                value={editDesc}
                onChange={(e) => setEditDesc(e.target.value)}
                className="w-full px-3 py-2 rounded-xl border border-slate-300 text-xs"
              />
            </div>
            <div>
              <label className="block text-xs font-semibold text-slate-700 mb-1">Bruto Revisi (opsional)</label>
              <input
                type="number"
                value={editBrutoRevisi}
                onChange={(e) => setEditBrutoRevisi(e.target.value)}
                placeholder="Kosongkan jika tidak ada revisi"
                className="w-full px-3 py-2 rounded-xl border border-slate-300 text-xs"
              />
            </div>
            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setEditingRow(null)}
                disabled={savingEdit}
                className="px-3.5 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-600"
              >
                Batal
              </button>
              <button
                type="submit"
                disabled={savingEdit}
                className="px-4 py-2 rounded-xl bg-[#0B132B] text-white text-xs font-bold"
              >
                {savingEdit ? 'Menyimpan...' : 'Simpan'}
              </button>
            </div>
          </form>
        </div>
      )}
      {/* Modal Preview Import No. JL & Bruto (Kartu Piutang) */}
      {piutangPreview && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
          <div className="w-full max-w-4xl rounded-2xl bg-white shadow-xl border border-slate-200 flex flex-col max-h-[85vh]">
            <div className="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
              <div>
                <h3 className="text-sm font-bold text-slate-900">Preview Import No. JL &amp; Bruto (Kartu Piutang)</h3>
                <p className="text-xs text-slate-500 mt-0.5">
                  Terbaca: <strong>{piutangPreview.total_excel}</strong> | Sukses/Cocok: <strong className="text-emerald-700">{piutangPreview.total_matched}</strong> | Berubah: <strong className="text-blue-700">{piutangPreview.total_changed}</strong> | Tidak Cocok/Dilewati: <strong className="text-rose-700">{piutangPreview.total_unmatched + piutangPreview.skipped.length}</strong>
                </p>
              </div>
              <button
                type="button"
                onClick={() => setPiutangPreview(null)}
                disabled={savingPiutang}
                className="text-xs font-semibold text-slate-500 hover:text-slate-700"
              >
                Tutup
              </button>
            </div>
            <div className="px-5 py-2.5 bg-blue-50 border-b border-blue-100 flex flex-wrap items-center justify-between gap-2 text-[11px] text-blue-800">
              <span>
                Aturan default: <strong>Baris atas = No. JL Utama</strong> (Debet masuk BRUTO) &amp; <strong>Baris bawah = No. JL Gift</strong>.
              </span>
              <div className="flex gap-1.5">
                <button
                  type="button"
                  onClick={() => setPreviewTab('matched')}
                  className={`px-2.5 py-1 rounded-lg font-bold ${previewTab === 'matched' ? 'bg-emerald-600 text-white' : 'bg-white text-slate-700 border border-slate-200'}`}
                >
                  Sukses / Siap Import ({piutangPreview.matched.length})
                </button>
                <button
                  type="button"
                  onClick={() => setPreviewTab('unmatched')}
                  className={`px-2.5 py-1 rounded-lg font-bold ${previewTab === 'unmatched' ? 'bg-rose-600 text-white' : 'bg-white text-slate-700 border border-slate-200'}`}
                >
                  Tidak Cocok / Dilewati ({piutangPreview.unmatched.length + piutangPreview.skipped.length})
                </button>
              </div>
            </div>
            <div className="overflow-auto flex-1">
              {previewTab === 'matched' ? (
                <table className="w-full text-left border-collapse">
                  <thead className="sticky top-0 bg-slate-50 text-[10px] font-bold uppercase text-slate-500 border-b border-slate-200">
                    <tr>
                      <th className="px-4 py-2">No. Pesanan</th>
                      <th className="px-4 py-2">Status</th>
                      <th className="px-4 py-2">JL Sebelumnya</th>
                      <th className="px-4 py-2">JL Utama Baru</th>
                      <th className="px-4 py-2 text-right">Debet (Bruto)</th>
                      <th className="px-4 py-2">JL Gift</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100 text-xs">
                    {piutangPreview.matched.map((item) => (
                      <tr key={item.order_number} className={item.is_changed ? 'bg-blue-50/40 hover:bg-blue-50' : 'hover:bg-slate-50 opacity-75'}>
                        <td className="px-4 py-2 font-mono font-semibold text-slate-800">{item.order_number}</td>
                        <td className="px-4 py-2">
                          <span className={`inline-block px-2 py-0.5 rounded-full text-[10px] font-bold ${item.is_changed ? 'bg-blue-100 text-blue-800' : 'bg-slate-100 text-slate-600'}`}>
                            {item.is_changed ? 'Baru / Update' : 'Sudah Sama'}
                          </span>
                        </td>
                        <td className="px-4 py-2 font-mono text-slate-500">{item.current_jl || '—'}</td>
                        <td className="px-4 py-2 font-mono font-bold text-blue-700">{item.new_jl}</td>
                        <td className="px-4 py-2 font-mono text-right text-slate-800">{fmtNum(item.debet)}</td>
                        <td className="px-4 py-2 font-mono text-slate-600">
                          {item.new_gift_jl ? (
                            <span className="inline-flex items-center gap-1.5">
                              <span>{item.new_gift_jl}</span>
                              <button
                                type="button"
                                onClick={() => handleSwapPiutangPair(item.order_number)}
                                className="px-1.5 py-0.5 rounded border border-amber-300 bg-amber-50 text-[10px] font-sans font-semibold text-amber-800 hover:bg-amber-100"
                              >
                                Tukar
                              </button>
                            </span>
                          ) : '—'}
                        </td>
                      </tr>
                    ))}
                    {piutangPreview.matched.length === 0 && (
                      <tr>
                        <td colSpan={6} className="px-4 py-8 text-center text-slate-500">
                          Tidak ada nomor pesanan yang cocok dengan database ERP / Pelunasan SH.
                        </td>
                      </tr>
                    )}
                  </tbody>
                </table>
              ) : (
                <table className="w-full text-left border-collapse">
                  <thead className="sticky top-0 bg-slate-50 text-[10px] font-bold uppercase text-slate-500 border-b border-slate-200">
                    <tr>
                      <th className="px-4 py-2">No. Pesanan / Baris</th>
                      <th className="px-4 py-2">No. JL</th>
                      <th className="px-4 py-2 text-right">Debet</th>
                      <th className="px-4 py-2">Keterangan / Alasan</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100 text-xs">
                    {piutangPreview.skipped.map((s) => (
                      <tr key={`skip-${s.row_num}-${s.jl_number}`} className="bg-amber-50/40">
                        <td className="px-4 py-2 font-mono text-slate-600">Baris #{s.row_num}</td>
                        <td className="px-4 py-2 font-mono font-semibold text-slate-800">{s.jl_number}</td>
                        <td className="px-4 py-2 font-mono text-right text-slate-800">{fmtNum(s.debet)}</td>
                        <td className="px-4 py-2 text-rose-700">{s.reason} ({s.uraian})</td>
                      </tr>
                    ))}
                    {piutangPreview.unmatched.map((u) => (
                      <tr key={`unm-${u.order_number}-${u.jl_number}`}>
                        <td className="px-4 py-2 font-mono font-semibold text-slate-800">{u.order_number}</td>
                        <td className="px-4 py-2 font-mono text-slate-700">{u.jl_number}</td>
                        <td className="px-4 py-2 font-mono text-right text-slate-800">{fmtNum(u.debet)}</td>
                        <td className="px-4 py-2 text-rose-700">{u.reason}</td>
                      </tr>
                    ))}
                    {piutangPreview.unmatched.length === 0 && piutangPreview.skipped.length === 0 && (
                      <tr>
                        <td colSpan={4} className="px-4 py-8 text-center text-emerald-700 font-medium">
                          Semua baris Kartu Piutang cocok 100%!
                        </td>
                      </tr>
                    )}
                  </tbody>
                </table>
              )}
            </div>
            <div className="px-5 py-3.5 border-t border-slate-200 flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setPiutangPreview(null)}
                disabled={savingPiutang}
                className="px-3.5 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-600"
              >
                Batal
              </button>
              <button
                type="button"
                onClick={handleConfirmPiutang}
                disabled={savingPiutang || piutangPreview.total_changed === 0}
                className="px-4 py-2 rounded-xl bg-[#0B132B] hover:bg-slate-800 text-white text-xs font-bold disabled:opacity-50"
              >
                {savingPiutang
                  ? 'Menyimpan...'
                  : piutangPreview.total_changed > 0
                    ? `Simpan Baru/Update (${piutangPreview.total_changed})`
                    : 'Semua Sudah Sama (0 Perubahan)'}
              </button>
            </div>
          </div>
        </div>
      )}
    </AppLayout>
  );
}
