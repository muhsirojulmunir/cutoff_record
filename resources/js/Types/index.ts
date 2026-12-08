// TypeScript types for the ERP application

export interface Permission {
  id: number;
  name: string;
  description?: string;
}

export interface Role {
  id: number;
  name: string;
  description?: string;
  permissions?: Permission[];
}

export interface AuthUser {
  id: number;
  name: string;
  email: string;
  status: 'active' | 'inactive';
  role: {
    id: number;
    name: string;
  } | null;
  roles?: string[];
  permissions: string[];
  /** Aksi tertentu — seperti hapus massal produk — khusus Super Admin. */
  is_super_admin?: boolean;
}

export type WorkQueueSeverity = 'critical' | 'warning' | 'info';

export type WorkQueueType =
  | 'purchase_order'
  | 'sales_order'
  | 'petty_cash'
  | 'invoice'
  | 'factory_receivable'
  | 'marketplace'
  | 'stock';

export interface WorkQueueItem {
  key: string;
  type: WorkQueueType;
  title: string;
  description: string;
  count: number;
  /** Nilai rupiah terkait (khusus task pembayaran), null bila tidak relevan. */
  amount: number | null;
  href: string;
  severity: WorkQueueSeverity;
}

export interface WorkQueue {
  items: WorkQueueItem[];
  total: number;
  critical: number;
}

export interface InstantOrderAlertItem {
  channel: 'shopee' | 'tiktok';
  order_sn: string;
  buyer_username: string | null;
  shipping_carrier: string;
  sku?: string | null;
  product_summary: string;
  line_items?: Array<{
    sku: string | null;
    name: string;
    variation: string | null;
    qty: number;
  }>;
  total_qty: number;
  order_created_at: string | null;
  ship_by_date: string | null;
  process_url: string;
}

export interface InstantOrderAlerts {
  total: number;
  shopee_count: number;
  tiktok_count: number;
  items: InstantOrderAlertItem[];
}

export interface PageProps {
  auth: {
    user: AuthUser | null;
  };
  flash: {
    success?: string | null;
    error?: string | null;
  };
  workQueue: WorkQueue;
  instantOrders?: InstantOrderAlerts;
  errors?: Record<string, string>;
  [key: string]: unknown;
}
