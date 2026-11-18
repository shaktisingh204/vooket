export type VendorType = 'restaurant' | 'grocery' | string;
export type VendorStatus = 'pending' | 'approved' | 'rejected' | 'suspended' | string;

export interface ApiEnvelope<T = unknown> {
  success: boolean;
  message: string;
  data: T;
  meta?: Record<string, unknown>;
  errors?: Record<string, string[]>;
}

export interface Paginated<T> {
  data: T[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface Wallet {
  id: number;
  balance: string;
  currency?: string | null;
}

export interface VendorProfile {
  id: number;
  user_id: number;
  business_name: string;
  vendor_type: VendorType;
  owner_name: string | null;
  email: string | null;
  phone: string | null;
  logo?: string | null;
  address?: string | null;
  status: VendorStatus;
  rejection_reason?: string | null;
  commission_rate: string;
  is_active: boolean;
  is_open?: boolean | null;
  is_dark_store?: boolean | null;
  rating?: number | null;
  wallet?: Wallet | null;
}

export interface VendorUser {
  id: number;
  name: string;
  email: string | null;
  phone: string | null;
  user_type: string;
  roles?: { id: number; name: string; slug: string }[];
  vendor: VendorProfile | null;
  /** True for staff accounts (not the owner) operating the store. */
  is_vendor_staff?: boolean;
  is_dark_store_staff?: boolean;
  /** Outlet the panel operates and its open state (owners and staff). */
  store?: { id: number; type: 'store' | 'restaurant'; name: string | null; is_open: boolean; is_dark_store: boolean } | null;
  is_open?: boolean;
}

export interface VendorDashboard {
  counts: {
    today_orders: number;
    pending_orders: number;
    active_orders: number;
    delivered_orders: number;
    cancelled_orders: number;
    today_revenue: number;
    total_revenue: number;
    total_products: number;
    active_products: number;
    out_of_stock: number;
    vendor?: { is_active: boolean; is_open?: boolean };
  };
  recent_orders: {
    id: number;
    order_number: string;
    order_type: string;
    status: string;
    total_amount: number;
    created_at: string;
    user: { id: number; name: string } | null;
  }[];
}

export interface OrderItem {
  id?: number;
  product_name: string;
  quantity: number;
  unit_price?: string;
  total_price?: string;
  variant_name?: string | null;
  special_instructions?: string | null;
}

export interface VendorOrder {
  id: number;
  order_number: string;
  order_type: string;
  status: string;
  payment_status: string;
  payment_method?: string | null;
  subtotal?: string;
  discount_amount?: string;
  tax_amount?: string;
  delivery_fee?: string;
  packaging_fee?: string;
  total_amount: string;
  customer_note?: string | null;
  timing_type?: 'instant' | 'scheduled';
  scheduled_at?: string | null;
  created_at: string;
  cancel_reason?: string | null;
  /**
   * Actions the vendor may take right now, computed by the server
   * (`accepted`, `preparing`, `picking`, `packing`, `packed`, `ready`,
   * `cancelled`). Authoritative: once a partner is assigned the status stays
   * PARTNER_ASSIGNED and only these reveal the next preparation step.
   */
  vendor_actions?: string[];
  user?: { id: number; name: string; phone: string | null } | null;
  deliveryPartner?: { id: number; user?: { name: string; phone: string | null } | null } | null;
  delivery_partner?: { id: number; user?: { name: string; phone: string | null } | null } | null;
  items?: OrderItem[];
  statusHistory?: { id: number; status: string; notes?: string | null; created_at: string }[];
  status_history?: { id: number; status: string; notes?: string | null; created_at: string }[];
}

export interface Inventory {
  quantity: string | number;
  low_stock_threshold?: number;
  track_inventory?: boolean;
}

export interface VendorProduct {
  id: number;
  name: string;
  description?: string | null;
  category_id?: number | null;
  price: string;
  image?: string | null;
  is_veg?: boolean;
  is_active: boolean;
  /** Effective flag: manual_available && in_stock (read-only). */
  is_available: boolean;
  /** The vendor's own on/off switch. */
  manual_available?: boolean;
  /** False when sellable stock has run out. */
  in_stock?: boolean;
  unit_label?: string | null;
  category?: { id: number; name: string } | null;
  inventory?: Inventory | null;
}

export interface Category {
  id: number;
  name: string;
}

export interface EarningsOverview {
  wallet: Wallet | null;
  due_settlement: number;
  total_settled: number;
  pending_payouts: number;
  max_withdrawable_amount?: number;
}

export interface EarningRow {
  order_id: number;
  order_number: string;
  created_at: string;
  subtotal: number | string;
  commission: number | string;
  tax: number | string;
  payout: number | string;
  settlement_status: string;
}

export interface HoursRow {
  day: number;
  open: string;
  close: string;
  closed: boolean;
}

export interface SupportTicket {
  id: number;
  ticket_number?: string;
  subject?: string | null;
  description?: string;
  status: string;
  ticket_type?: string;
  created_at: string;
}
