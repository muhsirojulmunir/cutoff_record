import React, { useState } from 'react';
import * as XLSX from 'xlsx';
import Modal from '@/Components/Modal';

interface Props {
  show: boolean;
  onClose: () => void;
  carriers: string[];
  currentTab?: string;
  onExportSuccess?: () => void;
}

type DatePreset = 'today' | 'yesterday' | '7days' | '30days' | 'custom';

function formatDateInput(d: Date): string {
  const year = d.getFullYear();
  const month = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

function escapeHtml(val: unknown): string {
  return String(val ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function formatRupiahPlain(val: string | number): string {
  const num = Number(val) || 0;
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0,
  }).format(num);
}

interface ExportApiPayload {
  file_name?: string;
  sheet_name?: string;
  headers: string[];
  rows: string[][];
  total_rows: number;
  total_orders: number;
}

export default function TiktokOrderExportModal({
  show,
  onClose,
  carriers,
  currentTab = 'to_ship',
  onExportSuccess,
}: Props) {
  const todayStr = formatDateInput(new Date());
  const yesterdayDate = new Date();
  yesterdayDate.setDate(yesterdayDate.getDate() - 1);
  const yesterdayStr = formatDateInput(yesterdayDate);

  const sevenDaysAgo = new Date();
  sevenDaysAgo.setDate(sevenDaysAgo.getDate() - 6);
  const sevenDaysStr = formatDateInput(sevenDaysAgo);

  const thirtyDaysAgo = new Date();
  thirtyDaysAgo.setDate(thirtyDaysAgo.getDate() - 29);
  const thirtyDaysStr = formatDateInput(thirtyDaysAgo);

  const [preset, setPreset] = useState<DatePreset>('today');
  const [dateFrom, setDateFrom] = useState<string>(todayStr);
  const [dateTo, setDateTo] = useState<string>(todayStr);
  const [statusTab, setStatusTab] = useState<string>(currentTab === 'to_ship' ? 'to_ship' : 'all');
  const [carrier, setCarrier] = useState<string>('all');
  const [dateType, setDateType] = useState<'created' | 'ship_by' | 'arranged'>('created');
  const [isExporting, setIsExporting] = useState<boolean>(false);
  const [isPrinting, setIsPrinting] = useState<boolean>(false);
  const [error, setError] = useState<string | null>(null);

  const handlePresetSelect = (p: DatePreset) => {
    setPreset(p);
    setError(null);
    if (p === 'today') {
      setDateFrom(todayStr);
      setDateTo(todayStr);
    } else if (p === 'yesterday') {
      setDateFrom(yesterdayStr);
      setDateTo(yesterdayStr);
    } else if (p === '7days') {
      setDateFrom(sevenDaysStr);
      setDateTo(todayStr);
    } else if (p === '30days') {
      setDateFrom(thirtyDaysStr);
      setDateTo(todayStr);
    }
  };

  const fetchExportData = async (): Promise<ExportApiPayload | null> => {
    const params = new URLSearchParams({
      tab: statusTab,
      courier: carrier,
      date_type: dateType,
      date_from: dateFrom,
      date_to: dateTo,
    });

    const res = await fetch(`/tiktok-orders/export-data?${params.toString()}`, {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
    });

    if (!res.ok) {
      const errJson = await res.json().catch(() => ({}));
      throw new Error(errJson.error || 'Gagal mengambil data pesanan dari server.');
    }

    const data: ExportApiPayload = await res.json();
    if (!data.rows || data.rows.length === 0) {
      setError('Tidak ada data pesanan yang ditemukan pada filter dan rentang tanggal ini.');
      return null;
    }

    return data;
  };

  const handleDownload = async () => {
    setIsExporting(true);
    setError(null);

    try {
      const data = await fetchExportData();
      if (!data) {
        return;
      }

      // 1. Bangun workbook Excel persis TikTok Seller Center (Sheet: 'OrderSKUList -', langsung header + rows)
      const wb = XLSX.utils.book_new();
      const sheetData = [data.headers, ...data.rows];
      const wsOrderSKU = XLSX.utils.aoa_to_sheet(sheetData);

      // Pastikan kolom ID panjang tetap terbaca teks di Excel (Order ID, SKU ID, Tracking ID, Package ID)
      const textColIndices = [0, 5, 39, 57];
      for (let r = 1; r < sheetData.length; r++) {
        for (const c of textColIndices) {
          const addr = XLSX.utils.encode_cell({ r, c });
          if (wsOrderSKU[addr]) {
            wsOrderSKU[addr].t = 's';
            wsOrderSKU[addr].z = '@';
          }
        }
      }

      XLSX.utils.book_append_sheet(wb, wsOrderSKU, data.sheet_name || 'OrderSKUList -');

      // 2. Tulis workbook ke Blob format .xlsx
      const buffer = XLSX.write(wb, { bookType: 'xlsx', type: 'array' });
      const blob = new Blob([buffer], {
        type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
      });

      // 3. Trigger Download otomatis di browser
      const fileName = data.file_name || `Untuk Dikirim pesanan-${todayStr}.xlsx`;
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = fileName;
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
      URL.revokeObjectURL(url);

      // 4. Catat file ke Riwayat Download (/export-logs)
      try {
        const form = new FormData();
        form.append('file_name', fileName);
        form.append('module', 'tiktok_orders');
        form.append(
          'description',
          `Export ${data.total_orders} pesanan TikTok (${data.total_rows} baris item produk)`,
        );
        form.append('file', blob, fileName);

        const csrf =
          document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

        await fetch('/export-logs', {
          method: 'POST',
          headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrf,
          },
          credentials: 'same-origin',
          body: form,
        });
      } catch (logErr) {
        console.warn('Peringatan pencatatan riwayat export:', logErr);
      }

      onExportSuccess?.();
      onClose();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Terjadi kesalahan saat mengekspor pesanan.');
    } finally {
      setIsExporting(false);
    }
  };

  const handlePrint = async () => {
    setIsPrinting(true);
    setError(null);

    try {
      const data = await fetchExportData();
      if (!data) {
        return;
      }

      const printWin = window.open('', '_blank', 'width=1180,height=820');
      if (!printWin) {
        setError('Pop-up diblokir browser. Izinkan pop-up untuk mencetak daftar pesanan TikTok.');
        return;
      }

      const totalQty = data.rows.reduce((sum, row) => sum + (parseInt(row[9] || '0', 10) || 0), 0);
      const tableRowsHtml = data.rows
        .map((r, idx) => {
          const orderId = escapeHtml(r[0]);
          const status = escapeHtml(r[1]);
          const substatus = escapeHtml(r[2]);
          const sellerSku = escapeHtml(r[6]);
          const productName = escapeHtml(r[7]);
          const variation = escapeHtml(r[8]);
          const qty = escapeHtml(r[9] || '1');
          const amount = formatRupiahPlain(r[28] || r[15] || '0');
          const createdTime = escapeHtml(r[29]);
          const rtsTime = escapeHtml(r[31]);
          const trackingId = escapeHtml(r[39] || '-');
          const deliveryOpt = escapeHtml(r[40]);
          const carrierName = escapeHtml(r[41] || '-');
          const buyerUser = escapeHtml(r[43]);
          const recipient = escapeHtml(r[44]);
          const city = escapeHtml(r[49]);
          const payment = escapeHtml(r[54]);

          return `
            <tr>
              <td class="num">${idx + 1}</td>
              <td>
                <div class="mono bold">${orderId}</div>
                <div class="muted">${createdTime}${rtsTime ? ` · RTS: ${rtsTime}` : ''}</div>
              </td>
              <td>
                <span class="badge">${status}</span>
                ${substatus ? `<div class="muted">${substatus}</div>` : ''}
              </td>
              <td>
                <div class="bold">${productName}</div>
                <div class="meta">SKU: <span class="mono">${sellerSku || '-'}</span>${variation ? ` · ${variation}` : ''}</div>
              </td>
              <td class="num bold">${qty}</td>
              <td>
                <div class="bold">${carrierName}</div>
                <div class="mono meta">${trackingId}</div>
                ${deliveryOpt ? `<div class="muted">${deliveryOpt}</div>` : ''}
              </td>
              <td>
                <div class="bold">${recipient || buyerUser || '-'}</div>
                <div class="muted">${city || '-'}</div>
              </td>
              <td class="num">
                <div class="bold">${amount}</div>
                <div class="muted">${payment || '-'}</div>
              </td>
            </tr>
          `;
        })
        .join('');

      const html = `<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8" />
  <title>Daftar Pesanan TikTok Shop (${escapeHtml(dateFrom)} s/d ${escapeHtml(dateTo)})</title>
  <style>
    @page { size: A4 landscape; margin: 10mm; }
    * { box-sizing: border-box; }
    body { font-family: Arial, Helvetica, sans-serif; color: #0f172a; margin: 0; padding: 14px; font-size: 11px; }
    .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #0B132B; padding-bottom: 10px; margin-bottom: 12px; }
    .title { font-size: 16px; font-weight: 800; color: #0B132B; margin: 0; }
    .subtitle { font-size: 11px; color: #475569; margin-top: 3px; }
    .stats { text-align: right; font-size: 11px; color: #334155; }
    .stats strong { color: #0B132B; font-size: 12px; }
    table { width: 100%; border-collapse: collapse; }
    th { background: #f1f5f9; color: #334155; font-size: 10px; text-transform: uppercase; letter-spacing: .04em; text-align: left; padding: 7px 8px; border: 1px solid #cbd5e1; }
    td { padding: 6px 8px; border: 1px solid #e2e8f0; vertical-align: top; }
    tr:nth-child(even) td { background: #fafafa; }
    .num { text-align: right; white-space: nowrap; }
    .bold { font-weight: 700; }
    .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 10.5px; }
    .meta { font-size: 10px; color: #334155; margin-top: 2px; }
    .muted { font-size: 9.5px; color: #64748b; margin-top: 2px; }
    .badge { display: inline-block; padding: 2px 6px; border-radius: 4px; background: #fff1f2; color: #be123c; font-weight: 700; font-size: 10px; border: 1px solid #fecdd3; }
    @media print {
      body { padding: 0; }
      .no-print { display: none; }
    }
  </style>
</head>
<body>
  <div class="header">
    <div>
      <h1 class="title">TikTok Shop — Daftar Pesanan (OrderSKUList)</h1>
      <div class="subtitle">Periode: <strong>${escapeHtml(dateFrom)}</strong> s/d <strong>${escapeHtml(dateTo)}</strong> · Status: <strong>${escapeHtml(statusTab)}</strong> · Kurir: <strong>${escapeHtml(carrier)}</strong></div>
    </div>
    <div class="stats">
      <div>Total Pesanan: <strong>${data.total_orders}</strong> · Total Baris SKU: <strong>${data.total_rows}</strong> · Total Qty: <strong>${totalQty} pcs</strong></div>
      <div class="muted">Dicetak: ${escapeHtml(new Date().toLocaleString('id-ID'))}</div>
    </div>
  </div>
  <table>
    <thead>
      <tr>
        <th class="num" style="width:28px;">No</th>
        <th style="width:155px;">Order ID & Waktu</th>
        <th style="width:110px;">Status</th>
        <th>Produk, Variasi & Seller SKU</th>
        <th class="num" style="width:36px;">Qty</th>
        <th style="width:140px;">Kurir & Tracking ID</th>
        <th style="width:130px;">Penerima & Kota</th>
        <th class="num" style="width:105px;">Total & Bayar</th>
      </tr>
    </thead>
    <tbody>${tableRowsHtml}</tbody>
  </table>
  <script>
    window.onload = function () {
      setTimeout(function () { window.print(); }, 250);
    };
  </script>
</body>
</html>`;

      printWin.document.open();
      printWin.document.write(html);
      printWin.document.close();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Terjadi kesalahan saat menyiapkan halaman cetak.');
    } finally {
      setIsPrinting(false);
    }
  };

  return (
    <Modal show={show} onClose={onClose} title="Export Pesanan TikTok" maxWidth="xl">
      <div className="flex flex-col bg-white">
        {/* Modal Subheader Info */}
        <div className="flex items-center gap-3 border-b border-slate-100 bg-slate-50/50 px-6 py-3.5">
          <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-rose-50 text-[#FE2C55]">
            <svg
              xmlns="http://www.w3.org/2000/svg"
              fill="none"
              viewBox="0 0 24 24"
              strokeWidth={1.8}
              stroke="currentColor"
              className="h-5 w-5"
            >
              <path
                strokeLinecap="round"
                strokeLinejoin="round"
                d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3"
              />
            </svg>
          </div>
          <div>
            <p className="text-xs font-bold text-slate-800">
              Format Resmi TikTok Seller Center (65 Kolom · Sheet: OrderSKUList -)
            </p>
            <p className="text-[11px] text-slate-500">
              Format Excel sama persis dengan file download TikTok Shop, atau cetak langsung daftar pesanan siap print.
            </p>
          </div>
        </div>

        {/* Form Body */}
        <div className="space-y-4 px-6 py-5">
          {error && (
            <div className="flex items-start gap-2.5 rounded-xl border border-rose-200 bg-rose-50/90 p-3 text-xs text-rose-700">
              <svg
                xmlns="http://www.w3.org/2000/svg"
                fill="none"
                viewBox="0 0 24 24"
                strokeWidth={1.8}
                stroke="currentColor"
                className="h-4 w-4 shrink-0 mt-0.5 text-rose-600"
              >
                <path
                  strokeLinecap="round"
                  strokeLinejoin="round"
                  d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"
                />
              </svg>
              <span>{error}</span>
            </div>
          )}

          {/* 1. Filter Tab Status */}
          <div>
            <label className="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1.5">
              Status Pesanan
            </label>
            <div className="grid grid-cols-3 sm:grid-cols-6 gap-1.5">
              {[
                { id: 'to_ship', label: 'Perlu Dikirim' },
                { id: 'all', label: 'Semua' },
                { id: 'shipped', label: 'Dikirim' },
                { id: 'completed', label: 'Selesai' },
                { id: 'cancelled', label: 'Dibatalkan' },
                { id: 'unpaid', label: 'Belum Bayar' },
              ].map((tab) => (
                <button
                  key={tab.id}
                  type="button"
                  onClick={() => setStatusTab(tab.id)}
                  className={`rounded-lg border px-2.5 py-1.5 text-xs font-semibold transition-all ${
                    statusTab === tab.id
                      ? 'border-[#FE2C55] bg-rose-50/60 text-[#FE2C55] shadow-xs'
                      : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300 hover:bg-slate-50'
                  }`}
                >
                  {tab.label}
                </button>
              ))}
            </div>
          </div>

          {/* 2. Jenis Tanggal */}
          <div>
            <label className="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1.5">
              Berdasarkan Waktu
            </label>
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
              {[
                { id: 'created', label: 'Waktu Pesanan Dibuat' },
                { id: 'ship_by', label: 'Batas Waktu Pengiriman' },
                { id: 'arranged', label: 'Waktu Pengiriman Diatur' },
              ].map((dt) => (
                <label
                  key={dt.id}
                  className={`flex cursor-pointer items-center gap-2 rounded-xl border p-2.5 text-xs font-medium transition-all ${
                    dateType === dt.id
                      ? 'border-[#FE2C55] bg-rose-50/40 text-slate-900 font-semibold shadow-xs'
                      : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                  }`}
                >
                  <input
                    type="radio"
                    name="tiktok_date_type"
                    checked={dateType === dt.id}
                    onChange={() => setDateType(dt.id as any)}
                    className="text-[#FE2C55] focus:ring-[#FE2C55]"
                  />
                  <span>{dt.label}</span>
                </label>
              ))}
            </div>
          </div>

          {/* 3. Preset Rentang Waktu */}
          <div>
            <div className="flex items-center justify-between mb-1.5">
              <label className="text-xs font-bold uppercase tracking-wider text-slate-600">
                Rentang Waktu
              </label>
              <div className="flex items-center gap-1">
                {[
                  { id: 'today', label: 'Hari Ini' },
                  { id: 'yesterday', label: 'Kemarin' },
                  { id: '7days', label: '7 Hari' },
                  { id: '30days', label: '30 Hari' },
                  { id: 'custom', label: 'Kustom' },
                ].map((p) => (
                  <button
                    key={p.id}
                    type="button"
                    onClick={() => handlePresetSelect(p.id as DatePreset)}
                    className={`rounded-md px-2 py-1 text-[11px] font-semibold transition-all ${
                      preset === p.id
                        ? 'bg-slate-900 text-white'
                        : 'bg-slate-100 text-slate-600 hover:bg-slate-200'
                    }`}
                  >
                    {p.label}
                  </button>
                ))}
              </div>
            </div>

            {/* Input Tanggal From - To */}
            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="block text-[11px] font-semibold text-slate-500 mb-1">Dari</label>
                <input
                  type="date"
                  value={dateFrom}
                  onChange={(e) => {
                    setDateFrom(e.target.value);
                    setPreset('custom');
                  }}
                  className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs text-slate-800 shadow-xs focus:border-[#FE2C55] focus:ring-1 focus:ring-[#FE2C55]"
                />
              </div>
              <div>
                <label className="block text-[11px] font-semibold text-slate-500 mb-1">Sampai</label>
                <input
                  type="date"
                  value={dateTo}
                  onChange={(e) => {
                    setDateTo(e.target.value);
                    setPreset('custom');
                  }}
                  className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs text-slate-800 shadow-xs focus:border-[#FE2C55] focus:ring-1 focus:ring-[#FE2C55]"
                />
              </div>
            </div>
          </div>

          {/* 4. Ekspedisi / Kurir */}
          <div>
            <label className="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1.5">
              Jasa Kirim / Ekspedisi
            </label>
            <select
              value={carrier}
              onChange={(e) => setCarrier(e.target.value)}
              className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs text-slate-800 shadow-xs focus:border-[#FE2C55] focus:ring-1 focus:ring-[#FE2C55]"
            >
              <option value="all">Semua Jasa Kirim</option>
              {carriers.map((c) => (
                <option key={c} value={c}>
                  {c}
                </option>
              ))}
            </select>
          </div>
        </div>

        {/* Modal Actions */}
        <div className="flex items-center justify-between border-t border-slate-200 bg-slate-50 px-6 py-4">
          <p className="text-[11px] text-slate-500">
            Export otomatis diurutkan dari <strong>pesanan paling baru masuk di bagian atas</strong> & tercatat di <strong className="text-slate-700">Riwayat Download</strong>.
          </p>
          <div className="flex items-center gap-2">
            <button
              type="button"
              disabled={isExporting || isPrinting}
              onClick={onClose}
              className="rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-semibold text-slate-700 shadow-xs transition-colors hover:bg-slate-50 disabled:opacity-50"
            >
              Batal
            </button>
            <button
              type="button"
              disabled={isExporting || isPrinting}
              onClick={handlePrint}
              className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-bold text-slate-800 shadow-xs transition-all hover:bg-slate-50 disabled:opacity-50"
            >
              <svg
                xmlns="http://www.w3.org/2000/svg"
                fill="none"
                viewBox="0 0 24 24"
                strokeWidth={2}
                stroke="currentColor"
                className="h-4 w-4 text-slate-700"
              >
                <path
                  strokeLinecap="round"
                  strokeLinejoin="round"
                  d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5zm-3 0h.008v.008H15V10.5z"
                />
              </svg>
              <span>{isPrinting ? 'Menyiapkan Print...' : 'Print Daftar'}</span>
            </button>
            <button
              type="button"
              disabled={isExporting || isPrinting}
              onClick={handleDownload}
              className="inline-flex items-center gap-2 rounded-xl bg-[#0B132B] px-5 py-2 text-xs font-bold text-white shadow-sm transition-all hover:bg-slate-800 disabled:opacity-50"
            >
              {isExporting ? (
                <>
                  <svg
                    className="h-4 w-4 animate-spin text-white"
                    xmlns="http://www.w3.org/2000/svg"
                    fill="none"
                    viewBox="0 0 24 24"
                  >
                    <circle
                      className="opacity-25"
                      cx="12"
                      cy="12"
                      r="10"
                      stroke="currentColor"
                      strokeWidth="4"
                    />
                    <path
                      className="opacity-75"
                      fill="currentColor"
                      d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                    />
                  </svg>
                  <span>Mengekspor Data...</span>
                </>
              ) : (
                <>
                  <svg
                    xmlns="http://www.w3.org/2000/svg"
                    fill="none"
                    viewBox="0 0 24 24"
                    strokeWidth={2}
                    stroke="currentColor"
                    className="h-4 w-4 text-[#FE2C55]"
                  >
                    <path
                      strokeLinecap="round"
                      strokeLinejoin="round"
                      d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3"
                    />
                  </svg>
                  <span>Download Excel (.xlsx)</span>
                </>
              )}
            </button>
          </div>
        </div>
      </div>
    </Modal>
  );
}
