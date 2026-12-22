import * as XLSX from 'xlsx';

export interface JlExcelRow {
  order_number: string;
  jl_number: string;
  debet?: number | null;
  gift_jl_number?: string | null;
  gift_debet?: number | null;
}

export interface SkippedPiutangRow {
  row_num: number;
  jl_number: string;
  uraian: string;
  debet?: number | null;
  reason: string;
}

export interface ParsedKartuPiutangResult {
  items: JlExcelRow[];
  skippedRows: SkippedPiutangRow[];
}

/**
 * Parse Excel Kartu Piutang menjadi daftar pasangan No. Pesanan, No. JL Utama, Debet, dan No. JL Gift,
 * sekaligus mencatat baris JL yang tidak memiliki No. Pesanan valid agar terlihat di preview.
 */
export function parseKartuPiutangDetailed(buffer: ArrayBuffer): ParsedKartuPiutangResult {
  const workbook = XLSX.read(buffer, { type: 'array' });
  const sheetName = workbook.SheetNames[0];
  const sheet = workbook.Sheets[sheetName];
  const rows: any[][] = XLSX.utils.sheet_to_json(sheet, { header: 1, raw: false, defval: '' });

  let headerRowIdx = -1;
  let headerOrderIdx = -1;
  let headerJlIdx = -1;
  let headerDebetIdx = -1;

  for (let r = 0; r < Math.min(25, rows.length); r++) {
    const row = rows[r];
    if (!row || !Array.isArray(row)) continue;
    let rowOrderIdx = -1;
    let rowJlIdx = -1;
    for (let c = 0; c < row.length; c++) {
      const cellVal = String(row[c] ?? '').toLowerCase().trim();
      if (!cellVal) continue;
      if (/^(no\.?|nomor)?\s*(pesanan|order|order_number|order_sn|referensi)\b/i.test(cellVal)) {
        rowOrderIdx = c;
      }
      if (/^(no\.?|nomor|data)?\s*(jl|jl_number|bukti|nomor_bukti|faktur)\b/i.test(cellVal)) {
        rowJlIdx = c;
      }
      if (headerDebetIdx === -1 && /^(debet|debit)\b/i.test(cellVal)) {
        headerDebetIdx = c;
      }
    }
    if (rowOrderIdx !== -1 && rowJlIdx !== -1) {
      headerRowIdx = r;
      headerOrderIdx = rowOrderIdx;
      headerJlIdx = rowJlIdx;
      break;
    }
  }

  const parsePiutangDebet = (rawVal: unknown): number | null => {
    if (typeof rawVal === 'number' && !Number.isNaN(rawVal)) return rawVal;
    const s = String(rawVal ?? '').replace(/\s+/g, '').trim();
    if (!s) return null;
    let cleaned = s;
    if (/,\d{2}$/.test(cleaned)) {
      cleaned = cleaned.replace(/\./g, '').replace(',', '.');
    } else if (/\.\d{2}$/.test(cleaned)) {
      cleaned = cleaned.replace(/,/g, '');
    } else {
      cleaned = cleaned.replace(/[.,]/g, '');
    }
    const num = parseFloat(cleaned);
    return Number.isNaN(num) ? null : num;
  };

  const normalizeParsedOrderNo = (rawToken: string): string => {
    let cleaned = rawToken.replace(/KOL$/i, '').trim();
    if (/^2\d{16,}$/.test(cleaned)) {
      cleaned = `2-${cleaned.slice(1)}`;
    }
    return cleaned;
  };

  const extracted: JlExcelRow[] = [];
  const skippedRows: SkippedPiutangRow[] = [];

  for (let r = 0; r < rows.length; r++) {
    const row = rows[r];
    if (!row || !Array.isArray(row)) continue;

    let jl: string | null = null;
    let orderNumber: string | null = null;

    if (headerOrderIdx !== -1 && headerJlIdx !== -1 && r > headerRowIdx) {
      const rawJl = String(row[headerJlIdx] ?? '').trim();
      const rawOrder = String(row[headerOrderIdx] ?? '').trim();
      if (/^(JL|RJ)[\/\-_]?\d+/i.test(rawJl) && rawOrder.length >= 8) {
        const rawToken = rawOrder.replace(/\([0-9\-\.]+\)/g, '').trim().split(/\s+/)[0];
        const cleanOrder = rawToken ? normalizeParsedOrderNo(rawToken) : '';
        if (
          cleanOrder &&
          cleanOrder.length >= 8 &&
          !/^(JL|RJ|DPP)[\/\-_]/i.test(cleanOrder) &&
          !cleanOrder.toUpperCase().includes('DPP')
        ) {
          jl = rawJl;
          orderNumber = cleanOrder;
        }
      }
    }

    if (!jl || !orderNumber) {
      for (let c = 0; c < row.length; c++) {
        const rawCell = row[c];
        if (rawCell === null || rawCell === undefined || rawCell === '') continue;
        const val = String(rawCell).trim();
        if (!val) continue;

        if (/^JL[\/\-_]?[0-9]+/i.test(val)) {
          jl = val;
          continue;
        }

        if (/^(JL|RJ|DPP)[\/\-_]/i.test(val) || /^\d{1,4}[-\/]\d{1,2}[-\/]\d{1,4}$/.test(val)) {
          continue;
        }

        if (val.includes('(1-') || /^[0-9A-Za-z]{10,25}$/.test(val)) {
          const stripped = val.replace(/\([0-9\-\.]+\)/g, '').trim();
          const rawToken = stripped.split(/\s+/)[0];
          const token = rawToken ? normalizeParsedOrderNo(rawToken) : '';
          if (
            token &&
            token.length >= 10 &&
            !/^(JL|RJ|DPP)/i.test(token) &&
            !token.toUpperCase().includes('DPP') &&
            !token.toUpperCase().includes('SALDO') &&
            !token.toUpperCase().includes('SHOPEE') &&
            !token.toUpperCase().includes('TIKTOK')
          ) {
            orderNumber = token;
          }
        }
      }
    }

    const debetVal = headerDebetIdx !== -1 ? parsePiutangDebet(row[headerDebetIdx]) : null;
    if (jl && orderNumber) {
      extracted.push({ order_number: orderNumber, jl_number: jl, debet: debetVal });
    } else if (jl) {
      const uraianText = row.map((v) => String(v ?? '').trim()).filter(Boolean).join(' | ');
      skippedRows.push({
        row_num: r + 1,
        jl_number: jl,
        uraian: uraianText,
        debet: debetVal,
        reason: 'Baris JL tidak memiliki No. Pesanan di kolom Uraian',
      });
    }
  }

  const uniqueMap = new Map<string, JlExcelRow>();
  for (const item of extracted) {
    const key = item.order_number.trim().toUpperCase();
    const existing = uniqueMap.get(key);
    if (!existing) {
      uniqueMap.set(key, { ...item, gift_jl_number: null, gift_debet: null });
    } else if (existing.jl_number.trim().toUpperCase() !== item.jl_number.trim().toUpperCase()) {
      existing.gift_jl_number = item.jl_number;
      existing.gift_debet = item.debet ?? null;
    }
  }

  return {
    items: Array.from(uniqueMap.values()),
    skippedRows,
  };
}

export function parseKartuPiutangBuffer(buffer: ArrayBuffer): JlExcelRow[] {
  return parseKartuPiutangDetailed(buffer).items;
}
