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
  /** Set once an admin approved the store (kept through a suspension). */
  approved_at?: string | null;
  rejection_reason?: string | null;
  /** Tax, licence and payout details; revealed to the owner by GET /vendor/me. */
  gst_number?: string | null;
  pan_number?: string | null;
  fssai_number?: string | null;
  bank_account_name?: string | null;
  bank_name?: string | null;
  bank_account_number?: string | null;
  bank_ifsc?: string | null;
  commission_rate: string;
  is_active: boolean;
  is_open?: boolean | null;
  is_dark_store?: boolean | null;
  rating?: number | null;
  wallet?: Wallet | null;
  /** R4 onboarding fee lifecycle (pending → prepaid | emi_active → completed). */
  onboarding_fee_status?: 'pending' | 'prepaid' | 'emi_active' | 'completed' | null;
  onboarding_fee_mode?: 'prepay' | 'emi' | null;
  onboarding_fee_total?: string | number | null;
  onboarding_fee_paid?: string | number | null;
  onboarding_fee_per_installment?: string | number | null;
  onboarding_fee_emi_months?: number | null;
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

/** A customer-chosen option or add-on, normalised by the backend. */
export interface OrderItemCustomization {
  group_name: string | null;
  option_name: string;
  /** Extra charge per unit; already included in `unit_price`. */
  price: number;
  kind: 'option' | 'addon';
}

export interface OrderItem {
  id?: number;
  product_name: string;
  quantity: number;
  unit_price?: string;
  /** The vendor's own price per unit on a markup-priced line (null on legacy-priced lines). */
  vendor_unit_price?: string | null;
  /** Server-priced total for the line (unit price incl. options × quantity). */
  line_total?: string | null;
  /** Refund already issued for this line (grocery adjustments). */
  refunded_amount?: string | null;
  variant_name?: string | null;
  customizations?: OrderItemCustomization[];
  selected_options?: unknown;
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
  /** On-hand quantity minus what open orders have reserved (server-computed). */
  available_quantity?: number;
  low_stock_threshold?: number;
  track_inventory?: boolean;
}

export interface VendorProduct {
  id: number;
  name: string;
  description?: string | null;
  category_id?: number | null;
  /** Customer price (vendor price + platform markup, whole rupees). */
  price: string;
  /** The vendor's own price as entered. */
  vendor_price?: string | null;
  /** Markup on this product; null = older pricing where price is the vendor's price. */
  markup_rate?: string | null;
  markup_capped_at_mrp?: boolean;
  image?: string | null;
  is_veg?: boolean;
  /** Food: meals the dish fits (breakfast / lunch / snacks / dinner); null = none matched yet. */
  meal_times?: string[] | null;
  /** True when meal_times were picked from the dish name rather than by the vendor. */
  meal_times_inferred?: boolean;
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
  /** MRP shown struck through next to the selling price. */
  compare_at_price?: string | null;
  /** Free-form product flags; `coupon_eligible: false` keeps the item out of coupon discounts. */
  meta?: { coupon_eligible?: boolean | null; [key: string]: unknown } | null;
  unit_type?: ProductUnitType | null;
  unit_value?: string | number | null;
  min_order_qty?: number | null;
  max_order_qty?: number | null;
  preparation_time_min?: string | number | null;
  /** The vendor's own menu section. */
  vendor_category_id?: number | null;
  vendor_category?: { id: number; name: string } | null;
  product_type?: 'simple' | 'variable' | null;
  option_groups_count?: number;
  /** Size / add-on option groups (only on the detail endpoint). */
  variation_options?: ProductOptionGroup[];
}

/** Values accepted by products.unit_type on the server. */
export type ProductUnitType = 'item' | 'piece' | 'g' | 'kg' | 'ml' | 'l' | 'pack' | 'dozen';

export interface ProductOptionValue {
  id: number;
  name: string;
  /** Customer price of the option. */
  price_adjustment?: string | number | null;
  /** The vendor's own amount for the option. */
  vendor_price_adjustment?: string | number | null;
  is_available?: boolean;
  sort_order?: number;
}

export interface ProductOptionGroup {
  id: number;
  name: string;
  type?: string | null;
  selection_type?: string | null;
  is_multi_select?: boolean;
  is_required?: boolean;
  is_active?: boolean;
  min_select?: number | null;
  max_select?: number | null;
  sort_order?: number;
  values?: ProductOptionValue[];
}

export interface Category {
  id: number;
  name: string;
  parent_id?: number | null;
}

/** A vendor-owned menu section (vendor_categories). */
export interface MenuSection {
  id: number;
  name: string;
  description?: string | null;
  parent_id?: number | null;
  sort_order: number;
  is_active: boolean;
  products_count?: number;
  children_count?: number;
  deleted_at?: string | null;
}

export interface PlatformCategories {
  service_type: string;
  categories: (Category & { is_active?: boolean })[];
  selected_category_ids: number[];
  outlet: { id: number; type: string; name: string } | null;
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
  coupon_code?: string | null;
  /** Whole coupon discount on the order. */
  discount?: number | string;
  /** Part of the coupon deducted from this payout. */
  vendor_discount?: number | string;
  /** Part of the coupon funded by the platform (not deducted). */
  platform_discount?: number | string;
  commission: number | string;
  /** GST already included in the subtotal; informational, never deducted. */
  tax: number | string;
  tax_included?: boolean;
  adjustment?: number | string;
  payout: number | string;
  settlement_status: string;
}

/** One weekday's hours (day 0 = Sunday). Up to three slots, or closed (holiday). */
export interface HoursRow {
  day: number;
  open: string | null;
  close: string | null;
  closed: boolean;
  slots?: { open: string; close: string }[];
}

/** A vendor change waiting for (or decided by) an admin. */
export interface VendorChangeRequestSummary {
  id: number;
  type: 'opening_hours' | 'bank_details';
  status: 'pending' | 'approved' | 'rejected';
  submitted_at: string | null;
  reviewed_at: string | null;
  review_note: string | null;
  requested: {
    hours?: HoursRow[];
    bank_account_name?: string | null;
    bank_account_number?: string | null;
    bank_ifsc?: string | null;
    bank_name?: string | null;
  };
}

/** GET/PUT /vendor/hours: approved hours plus any change waiting for an admin. */
export interface HoursResponse {
  vendor_type?: string;
  hours: HoursRow[];
  max_slots_per_day?: number;
  pending_change?: VendorChangeRequestSummary | null;
  last_rejected_change?: VendorChangeRequestSummary | null;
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
