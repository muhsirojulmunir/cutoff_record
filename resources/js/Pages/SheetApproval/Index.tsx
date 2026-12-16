import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '../../Layouts/AppLayout';
import { PageProps } from '../../Types';

interface DiffItem {
  field: string;
  label: string;
  col: string;
  old: string | number | null;
  new: string | number | null;
}

interface ApprovalRow {
  id: number;
  cut_off_order_id: number | null;
  order_number: string;
  channel: string | null;
  order_date: string | null;
  action_type: 'create' | 'update';
  edited_column: string | null;
  source: string;
  payload: Record<string, any>;
  diff: Record<string, DiffItem> | null;
  status: 'pending' | 'approved' | 'rejected';
  reviewer?: { id: number; name: string } | null;
  reviewed_at: string | null;
  review_note: string | null;
  updated_at: string;
}

interface PaginatedApprovals {
  data: ApprovalRow[];
  current_page: number;
  last_page: number;
  total: number;
  links: { url: string | null; label: string; active: boolean }[];
}

interface Props extends PageProps {
  approvals: PaginatedApprovals;
  summary: {
    pending: number;
    approved: number;
    rejected: number;
  };
  filters: {
    status: string;
    search: string;
  };
}

export default function SheetApprovalIndex({ approvals, summary, filters }: Props) {
  const { flash } = usePage<PageProps>().props;
  const [search, setSearch] = useState(filters.search || '');
  const [selectedIds, setSelectedIds] = useState<number[]>([]);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [bulkBusy, setBulkBusy] = useState(false);

  const pendingOnPage = approvals.data.filter((r) => r.status === 'pending').map((r) => r.id);
  const allPendingSelected = pendingOnPage.length > 0 && pendingOnPage.every((id) => selectedIds.includes(id));

  function applyFilter(nextStatus: string, nextSearch = search) {
    setSelectedIds([]);
    router.get(
      '/sheet-approvals',
      { status: nextStatus, search: nextSearch },
      { preserveState: true, replace: true }
    );
  }

  function handleApprove(id: number) {
    setBusyId(id);
    router.post(
      `/sheet-approvals/${id}/approve`,
      {},
      {
        preserveScroll: true,
        onFinish: () => {
          setBusyId(null);
          setSelectedIds((prev) => prev.filter((x) => x !== id));
        },
      }
    );
  }

  function handleReject(id: number) {
    setBusyId(id);
    router.post(
      `/sheet-approvals/${id}/reject`,
      {},
      {
        preserveScroll: true,
        onFinish: () => {
          setBusyId(null);
          setSelectedIds((prev) => prev.filter((x) => x !== id));
        },
      }
    );
  }

  function handleApproveBulk() {
    if (selectedIds.length === 0) return;
    setBulkBusy(true);
    router.post(
      '/sheet-approvals/approve-bulk',
      { ids: selectedIds },
      {
        preserveScroll: true,
        onSuccess: () => setSelectedIds([]),
        onFinish: () => setBulkBusy(false),
      }
    );
  }

  function toggleSelect(id: number) {
    setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
  }

  function toggleSelectAll() {
    if (allPendingSelected) {
      setSelectedIds((prev) => prev.filter((id) => !pendingOnPage.includes(id)));
    } else {
      setSelectedIds((prev) => Array.from(new Set([...prev, ...pendingOnPage])));
    }
  }

  return (
    <AppLayout title="Approval Perubahan Spreadsheet">
      <Head title="Approval Sheet" />

      <div className="space-y-5">
        {/* Header */}
        <div className="rounded-2xl border border-slate-200 bg-white p-5 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
          <div>
            <div className="flex items-center gap-2.5">
              <span className="inline-flex items-center justify-center w-9 h-9 rounded-xl bg-[#0B132B] text-white">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={1.8} stroke="currentColor" className="w-5 h-5">
                  <path strokeLinecap="round" strokeLinejoin="round" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z" />
                </svg>
              </span>
              <div>
                <h1 className="text-lg font-bold text-slate-900">Approval Perubahan Google Sheets</h1>
                <p className="text-xs text-slate-500">
                  Menampung input atau edit manual admin pada Kolom B–T di Spreadsheet (seperti OOS, SKU Pengganti, atau input KOL manual) agar tidak langsung menimpa data Pesanan Cut Off.
                </p>
              </div>
            </div>
          </div>

          {selectedIds.length > 0 && (
            <button
              type="button"
              onClick={handleApproveBulk}
              disabled={bulkBusy}
              className="px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-xs disabled:opacity-50 transition-colors shrink-0"
            >
              {bulkBusy ? 'Memproses...' : `Setujui Terpilih (${selectedIds.length})`}
            </button>
          )}
        </div>

        {/* Flash message */}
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

        {/* Summary KPI */}
        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
          <button
            type="button"
            onClick={() => applyFilter('pending')}
            className={`text-left rounded-2xl border p-4 transition-all ${
              filters.status === 'pending'
                ? 'border-amber-400 bg-amber-50/60 ring-1 ring-amber-400'
                : 'border-slate-200 bg-white hover:border-slate-300'
            }`}
          >
            <span className="text-[11px] font-bold uppercase tracking-wider text-amber-700">Menunggu Approval</span>
            <p className="text-2xl font-bold text-slate-900 mt-1">{summary.pending}</p>
            <span className="text-[11px] text-slate-500">Perubahan manual Kolom B–T belum diterapkan</span>
          </button>

          <button
            type="button"
            onClick={() => applyFilter('approved')}
            className={`text-left rounded-2xl border p-4 transition-all ${
              filters.status === 'approved'
                ? 'border-emerald-500 bg-emerald-50/50 ring-1 ring-emerald-500'
                : 'border-slate-200 bg-white hover:border-slate-300'
            }`}
          >
            <span className="text-[11px] font-bold uppercase tracking-wider text-emerald-700">Sudah Disetujui</span>
            <p className="text-2xl font-bold text-slate-900 mt-1">{summary.approved}</p>
            <span className="text-[11px] text-slate-500">Sudah masuk ke Pesanan Cut Off</span>
          </button>

          <button
            type="button"
            onClick={() => applyFilter('rejected')}
            className={`text-left rounded-2xl border p-4 transition-all ${
              filters.status === 'rejected'
                ? 'border-rose-400 bg-rose-50/50 ring-1 ring-rose-400'
                : 'border-slate-200 bg-white hover:border-slate-300'
            }`}
          >
            <span className="text-[11px] font-bold uppercase tracking-wider text-rose-700">Ditolak</span>
            <p className="text-2xl font-bold text-slate-900 mt-1">{summary.rejected}</p>
            <span className="text-[11px] text-slate-500">Diabaikan agar tidak menimpa data web</span>
          </button>
        </div>

        {/* Filter & Table */}
        <div className="rounded-2xl border border-slate-200 bg-white overflow-hidden">
          <div className="p-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div className="inline-flex rounded-xl bg-slate-100 p-1 text-xs">
              {[
                { key: 'pending', label: `Pending (${summary.pending})` },
                { key: 'approved', label: 'Disetujui' },
                { key: 'rejected', label: 'Ditolak' },
                { key: 'all', label: 'Semua' },
              ].map((tab) => (
                <button
                  key={tab.key}
                  type="button"
                  onClick={() => applyFilter(tab.key)}
                  className={`px-3 py-1.5 rounded-lg font-semibold transition-colors ${
                    filters.status === tab.key ? 'bg-white text-slate-900 shadow-2xs' : 'text-slate-600 hover:text-slate-900'
                  }`}
                >
                  {tab.label}
                </button>
              ))}
            </div>

            <form
              onSubmit={(e) => {
                e.preventDefault();
                applyFilter(filters.status, search);
              }}
              className="flex items-center gap-2"
            >
              <input
                type="text"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Cari no. pesanan, toko, kolom..."
                className="px-3 py-1.5 rounded-xl bg-slate-50 border border-slate-200 text-xs text-slate-700 focus:outline-none focus:border-blue-600 w-60"
              />
              <button
                type="submit"
                className="px-3 py-1.5 rounded-xl bg-[#0B132B] text-white text-xs font-semibold hover:bg-slate-800"
              >
                Cari
              </button>
            </form>
          </div>

          <div className="overflow-x-auto">
            <table className="w-full text-left border-collapse text-xs">
              <thead className="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500 border-b border-slate-200">
                <tr>
                  <th className="py-3 px-4 w-10">
                    <input
                      type="checkbox"
                      checked={allPendingSelected}
                      onChange={toggleSelectAll}
                      disabled={pendingOnPage.length === 0}
                      className="rounded border-slate-300"
                    />
                  </th>
                  <th className="py-3 px-4">Pesanan & Jenis</th>
                  <th className="py-3 px-4">Kolom</th>
                  <th className="py-3 px-4">Detail Perubahan (Web ERP → Spreadsheet)</th>
                  <th className="py-3 px-4">Status</th>
                  <th className="py-3 px-4 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {approvals.data.length === 0 ? (
                  <tr>
                    <td colSpan={6} className="py-12 text-center text-slate-400">
                      Tidak ada antrean approval untuk filter saat ini.
                    </td>
                  </tr>
                ) : (
                  approvals.data.map((row) => {
                    const diffItems = row.diff ? Object.values(row.diff) : [];
                    return (
                      <tr key={row.id} className="hover:bg-slate-50/70 align-top">
                        <td className="py-3.5 px-4">
                          {row.status === 'pending' && (
                            <input
                              type="checkbox"
                              checked={selectedIds.includes(row.id)}
                              onChange={() => toggleSelect(row.id)}
                              className="rounded border-slate-300 mt-0.5"
                            />
                          )}
                        </td>
                        <td className="py-3.5 px-4 whitespace-nowrap">
                          <div className="flex items-center gap-2">
                            <span className="font-mono font-bold text-slate-900">{row.order_number}</span>
                            {row.channel && (
                              <span className="px-2 py-0.5 rounded bg-slate-900 text-white font-bold text-[10px]">
                                {row.channel}
                              </span>
                            )}
                          </div>
                          <div className="mt-1 flex items-center gap-2">
                            <span
                              className={`inline-block px-2 py-0.5 rounded text-[10px] font-bold ${
                                row.action_type === 'create'
                                  ? 'bg-blue-50 text-blue-700 border border-blue-200'
                                  : 'bg-amber-50 text-amber-800 border border-amber-200'
                              }`}
                            >
                              {row.action_type === 'create' ? 'Pesanan Baru (Manual/KOL)' : 'Edit Baris'}
                            </span>
                            <span className="text-[11px] text-slate-400">
                              {new Date(row.updated_at).toLocaleString('id-ID', { dateStyle: 'short', timeStyle: 'short' })}
                            </span>
                          </div>
                        </td>
                        <td className="py-3.5 px-4 whitespace-nowrap">
                          <span className="inline-flex items-center px-2 py-1 rounded-lg bg-slate-100 font-mono font-bold text-slate-700">
                            Kol {row.edited_column || 'B–T'}
                          </span>
                        </td>
                        <td className="py-3.5 px-4 min-w-[280px]">
                          {diffItems.length === 0 ? (
                            <span className="text-slate-400 italic">Data baru tanpa ringkasan diff</span>
                          ) : (
                            <div className="space-y-1.5">
                              {diffItems.map((d, idx) => (
                                <div key={idx} className="flex flex-wrap items-center gap-1.5 text-xs">
                                  <span className="font-semibold text-slate-700">{d.label}:</span>
                                  {row.action_type === 'update' && (
                                    <>
                                      <span className="px-1.5 py-0.5 rounded bg-slate-100 text-slate-500 line-through">
                                        {d.old !== null && d.old !== '' ? String(d.old) : 'Kosong'}
                                      </span>
                                      <span className="text-slate-400">→</span>
                                    </>
                                  )}
                                  <span className="px-1.5 py-0.5 rounded bg-blue-50 text-blue-800 font-semibold border border-blue-200">
                                    {d.new !== null && d.new !== '' ? String(d.new) : 'Dikosongkan'}
                                  </span>
                                </div>
                              ))}
                            </div>
                          )}
                        </td>
                        <td className="py-3.5 px-4 whitespace-nowrap">
                          {row.status === 'pending' && (
                            <span className="inline-block px-2.5 py-1 rounded-full text-[10px] font-bold bg-amber-100 text-amber-800">
                              Pending
                            </span>
                          )}
                          {row.status === 'approved' && (
                            <div>
                              <span className="inline-block px-2.5 py-1 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800">
                                Disetujui
                              </span>
                              {row.reviewer && (
                                <p className="text-[10px] text-slate-400 mt-1">oleh {row.reviewer.name}</p>
                              )}
                            </div>
                          )}
                          {row.status === 'rejected' && (
                            <div>
                              <span className="inline-block px-2.5 py-1 rounded-full text-[10px] font-bold bg-rose-100 text-rose-800">
                                Ditolak
                              </span>
                              {row.reviewer && (
                                <p className="text-[10px] text-slate-400 mt-1">oleh {row.reviewer.name}</p>
                              )}
                            </div>
                          )}
                        </td>
                        <td className="py-3.5 px-4 text-right whitespace-nowrap">
                          {row.status === 'pending' ? (
                            <div className="inline-flex items-center gap-2">
                              <button
                                type="button"
                                onClick={() => handleApprove(row.id)}
                                disabled={busyId === row.id}
                                className="px-3 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-semibold disabled:opacity-50"
                              >
                                Approve
                              </button>
                              <button
                                type="button"
                                onClick={() => handleReject(row.id)}
                                disabled={busyId === row.id}
                                className="px-3 py-1.5 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 font-semibold disabled:opacity-50"
                              >
                                Tolak
                              </button>
                            </div>
                          ) : (
                            <span className="text-[11px] text-slate-400">Selesai</span>
                          )}
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>

          {approvals.last_page > 1 && (
            <div className="p-4 border-t border-slate-100 flex items-center justify-between text-xs text-slate-500">
              <span>
                Halaman {approvals.current_page} dari {approvals.last_page} (Total {approvals.total})
              </span>
              <div className="flex items-center gap-1">
                {approvals.links.map((link, idx) => (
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
    </AppLayout>
  );
}
