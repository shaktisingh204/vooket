/** Admin operations types (C11): rides, payments, refunds, SOS, audit, live boards. */

export interface AdminRidePerson {
  id: number;
  name: string | null;
  email?: string | null;
  phone?: string | null;
}

export interface AdminRide {
  id: number;
  ride_number: string;
  status: string;
  payment_status: string;
  payment_method: string | null;
  estimated_fare: string;
  final_fare: string | null;
  total_amount: string;
  distance_km: number | null;
  duration_min: number | null;
  fare_breakdown: Record<string, string>;
  driver_earning: string | null;
  admin_commission: string | null;
  created_at: string;
  updated_at?: string | null;
  completed_at: string | null;
  user: AdminRidePerson | null;
  driver: (AdminRidePerson & { vehicle_number?: string | null }) | null;
  vehicle_type: string | null;
  pickup: { address: string | null; latitude: number | null; longitude: number | null };
  drop: { address: string | null; latitude: number | null; longitude: number | null };
}

export interface AdminRideDetail extends AdminRide {
  cancel_reason: string | null;
  cancelled_by_type: string | null;
  cancelled_at: string | null;
  otp_verified: boolean;
  cash_collected: boolean;
  status_history: { status: string; notes: string | null; changed_by: number | null; created_at: string | null }[];
  payments: {
    id: number;
    payment_number: string;
    amount: string;
    method: string | null;
    gateway: string | null;
    status: string;
    failure_reason: string | null;
    created_at: string | null;
  }[];
}

export interface AdminPayment {
  id: number;
  /** Unique across ledger sources, e.g. "gateway:12", "wallet:5", "cash:3". */
  ledger_key?: string;
  /** gateway payment row, customer wallet debit, or cash collected at the door. */
  source?: 'gateway' | 'wallet' | 'cash';
  /** Order or ride number the money was paid for. */
  reference_number?: string | null;
  payment_number: string;
  amount: string;
  currency: string;
  method: string | null;
  gateway: string | null;
  provider_reference: string | null;
  status: string;
  failure_reason: string | null;
  payable_type: string | null;
  payable_id: number | null;
  /** food | grocery | ride | wallet (top-up) */
  service?: string | null;
  paid_at: string | null;
  failed_at: string | null;
  created_at: string | null;
  user: AdminRidePerson | null;
}

export interface AdminRefundRow {
  id: number;
  refund_number: string;
  amount: string;
  currency?: string;
  reason: string | null;
  notes: string | null;
  status: string;
  refundable_type: string | null;
  refundable_id: number | null;
  approved_at: string | null;
  processed_at: string | null;
  created_at: string;
  user?: { id: number; name: string | null; phone?: string | null } | null;
  payment?: { id: number; payment_number: string; gateway: string | null } | null;
}

export interface AdminSosIncident {
  id: number;
  ride_id: number | null;
  status: 'open' | 'acknowledged' | 'resolved' | string;
  ride_status: string | null;
  latitude: number | null;
  longitude: number | null;
  message: string | null;
  admin_notes: string | null;
  acknowledged_at: string | null;
  resolved_at: string | null;
  created_at: string;
  ride?: { id: number; ride_number: string; status: string; pickup_address: string | null; destination_address: string | null } | null;
  user?: { id: number; name: string | null; phone: string | null } | null;
  driver?: { id: number; user?: { id: number; name: string | null; phone: string | null } | null } | null;
}

export interface AdminAuditLog {
  id: number;
  action: string;
  entity_type: string | null;
  entity_id: number | null;
  description: string | null;
  level: string | null;
  role: string | null;
  ip_address: string | null;
  old_values: Record<string, unknown> | null;
  new_values: Record<string, unknown> | null;
  created_at: string | null;
  user: { id: number; name: string; email: string | null } | null;
}

export interface AdminLiveOrder {
  id: number;
  order_number: string;
  order_type: string;
  status: string;
  total_amount: number;
  created_at: string | null;
  updated_at: string | null;
  user: { id: number; name: string | null } | null;
  vendor: { id: number; business_name: string } | null;
}

export interface AdminLiveRide {
  id: number;
  ride_number: string;
  status: string;
  estimated_fare: number;
  pickup_address: string | null;
  destination_address: string | null;
  vehicle_type: string | null;
  created_at: string | null;
  updated_at: string | null;
  user: { id: number; name: string | null } | null;
  driver: { id: number; name: string | null } | null;
}

export interface AdminLiveSnapshot {
  active_orders: number;
  active_rides: number;
  online_partners: number;
  online_drivers: number;
  orders: AdminLiveOrder[];
  rides: AdminLiveRide[];
  generated_at?: string;
}
