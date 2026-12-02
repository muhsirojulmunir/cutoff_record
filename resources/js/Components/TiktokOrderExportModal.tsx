import React, { useState } from 'react';
import * as XLSX from 'xlsx';
import Modal from '@/Components/Modal';

export interface TiktokExportFilters {
  tab: string;
  sub_tab?: string;
  order_type?: string;
  print_status?: string;
  logistics_status?: string;
  search?: string;
  courier?: string;
  date_from?: string;
  date_to?: string;
}

interface Props {
  show: boolean;
  onClose: () => void;
  currentFilters: TiktokExportFilters;
  filteredCount: number;
  toShipCount: number;
  currentTabCount: number;
  onExportSuccess?: () => void;
}

type ExportScope = 'filtered' | 'to_ship' | 'current_tab';
type DownloadFormat = 'csv' | 'excel';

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
  currentFilters,
  filteredCount,
  toShipCount,
  currentTabCount,
  onExportSuccess,
}: Props) {
  const [scope, setScope] = useState<ExportScope>('filtered');
  const [format, setFormat] = useState<DownloadFormat>('excel');
  const [isExporting, setIsExporting] = useState<boolean>(false);
  const [isPrinting, setIsPrinting] = useState<boolean>(false);
  const [error, setError] = useState<string | null>(null);

  const buildQueryParams = (): URLSearchParams => {
    if (scope === 'to_ship') {
      return new URLSearchParams({ tab: 'to_ship' });
    }
    if (scope === 'current_tab') {
      return new URLSearchParams({ tab: currentFilters.tab || 'all' });
    }

    const params = new URLSearchParams({
      tab: currentFilters.tab || 'all',
    });
    if (currentFilters.sub_tab && currentFilters.sub_tab !== 'all') {
      params.set('sub_tab', currentFilters.sub_tab);
    }
    if (currentFilters.order_type && currentFilters.order_type !== 'all') {
      params.set('order_type', currentFilters.order_type);
    }
    if (currentFilters.print_status && currentFilters.print_status !== 'all') {
      params.set('print_status', currentFilters.print_status);
    }
    if (currentFilters.logistics_status && currentFilters.logistics_status !== 'all') {
      params.set('logistics_status', currentFilters.logistics_status);
    }
    if (currentFilters.courier) {
      params.set('courier', currentFilters.courier);
    }
    if (currentFilters.search) {
      params.set('search', currentFilters.search);
    }
    if (currentFilters.date_from) {
      params.set('date_from', currentFilters.date_from);
    }
    if (currentFilters.date_to) {
      params.set('date_to', currentFilters.date_to);
    }
    return params;
  };

  const fetchExportData = async (): Promise<ExportApiPayload | null> => {
    const params = buildQueryParams();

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
      setError('Tidak ada data pesanan yang ditemukan untuk pilihan ekspor ini.');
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

      const baseFileName = (data.file_name || 'pesanan-tiktok.xlsx').replace(/\.xlsx$/i, '');
      let blob: Blob;
      let fileName: string;

      if (format === 'csv') {
        const csvContent = '\uFEFF' + XLSX.utils.sheet_to_csv(wsOrderSKU);
        blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
        fileName = `${baseFileName}.csv`;
      } else {
        const buffer = XLSX.write(wb, { bookType: 'xlsx', type: 'array' });
        blob = new Blob([buffer], {
          type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        });
        fileName = `${baseFileName}.xlsx`;
      }

      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = fileName;
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
      URL.revokeObjectURL(url);

      // Catat file ke Riwayat Download (/export-logs)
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

      const scopeLabel =
        scope === 'to_ship'
          ? 'Semua pesanan yang menunggu dikirim'
          : scope === 'current_tab'
            ? `Semua pesanan di tab (${currentFilters.tab})`
            : 'Pesanan yang difilter';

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
  <title>Daftar Pesanan TikTok Shop</title>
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
    }
  </style>
</head>
<body>
  <div class="header">
    <div>
      <h1 class="title">TikTok Shop — Daftar Pesanan (OrderSKUList)</h1>
      <div class="subtitle">Cakupan: <strong>${escapeHtml(scopeLabel)}</strong></div>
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
    <Modal show={show} onClose={onClose} title="Ekspor pesanan" maxWidth="md">
      <div className="flex flex-col bg-white px-6 py-5 space-y-5">
        {/* Info Banner Persis TikTok Seller Center */}
        <div className="flex items-start gap-2.5 rounded-xl bg-slate-100 px-3.5 py-3 text-xs text-slate-700 leading-relaxed">
          <svg
            xmlns="http://www.w3.org/2000/svg"
            viewBox="0 0 20 20"
            fill="currentColor"
            className="h-4 w-4 shrink-0 mt-0.5 text-slate-500"
          >
            <path
              fillRule="evenodd"
              d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a.75.75 0 000 1.5h.253a.25.25 0 01.244.304l-.459 2.066A1.75 1.75 0 0010.747 15H11a.75.75 0 000-1.5h-.253a.25.25 0 01-.244-.304l.459-2.066A1.75 1.75 0 009.253 9H9z"
              clipRule="evenodd"
            />
          </svg>
          <span>
            Maksimal 200.000 pesanan dapat diekspor sekaligus. Sebaiknya filter pesanan di halaman utama sebelum mengekspor.
          </span>
        </div>

        {error && (
          <div className="flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2.5 text-xs text-rose-700">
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

        {/* Rentang pesanan ekspor */}
        <div className="space-y-2.5">
          <label className="block text-sm font-bold text-slate-900">
            Rentang pesanan ekspor
          </label>
          <div className="space-y-2.5">
            {[
              {
                id: 'filtered' as ExportScope,
                label: `Pesanan yang difilter (${filteredCount.toLocaleString('id-ID')} pesanan)`,
              },
              {
                id: 'to_ship' as ExportScope,
                label: `Semua pesanan yang menunggu dikirim (${toShipCount.toLocaleString('id-ID')} pesanan)`,
              },
              {
                id: 'current_tab' as ExportScope,
                label: `Semua pesanan di tab saat ini (${currentTabCount.toLocaleString('id-ID')} pesanan)`,
              },
            ].map((opt) => (
              <label
                key={opt.id}
                className="flex cursor-pointer items-center gap-2.5 text-sm text-slate-800 select-none"
              >
                <input
                  type="radio"
                  name="tiktok_export_scope"
                  checked={scope === opt.id}
                  onChange={() => {
                    setScope(opt.id);
                    setError(null);
                  }}
                  className="h-4 w-4 text-teal-600 focus:ring-teal-600 border-slate-300"
                />
                <span>{opt.label}</span>
              </label>
            ))}
          </div>
        </div>

        {/* Format Unduh */}
        <div className="space-y-2.5">
          <label className="block text-sm font-bold text-slate-900">
            Format Unduh
          </label>
          <div className="flex items-center gap-8">
            {[
              { id: 'csv' as DownloadFormat, label: 'CSV' },
              { id: 'excel' as DownloadFormat, label: 'Excel' },
            ].map((fmt) => (
              <label
                key={fmt.id}
                className="flex cursor-pointer items-center gap-2.5 text-sm text-slate-800 select-none"
              >
                <input
                  type="radio"
                  name="tiktok_export_format"
                  checked={format === fmt.id}
                  onChange={() => setFormat(fmt.id)}
                  className="h-4 w-4 text-teal-600 focus:ring-teal-600 border-slate-300"
                />
                <span>{fmt.label}</span>
              </label>
            ))}
          </div>
        </div>

        {/* Tombol Unduh & Print */}
        <div className="pt-1 flex items-center gap-2.5">
          <button
            type="button"
            disabled={isExporting || isPrinting}
            onClick={handlePrint}
            className="inline-flex items-center justify-center gap-1.5 rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-800 transition-colors hover:bg-slate-50 disabled:opacity-50"
          >
            <svg
              xmlns="http://www.w3.org/2000/svg"
              fill="none"
              viewBox="0 0 24 24"
              strokeWidth={1.8}
              stroke="currentColor"
              className="h-4 w-4 text-slate-700"
            >
              <path
                strokeLinecap="round"
                strokeLinejoin="round"
                d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5zm-3 0h.008v.008H15V10.5z"
              />
            </svg>
            <span>{isPrinting ? 'Menyiapkan...' : 'Print Daftar'}</span>
          </button>

          <button
            type="button"
            disabled={isExporting || isPrinting}
            onClick={handleDownload}
            className="flex-1 rounded-xl bg-[#009995] px-5 py-2.5 text-sm font-bold text-white shadow-xs transition-all hover:bg-[#00827f] disabled:opacity-50"
          >
            {isExporting ? 'Mengunduh...' : 'Unduh'}
          </button>
        </div>
      </div>
    </Modal>
  );
}
