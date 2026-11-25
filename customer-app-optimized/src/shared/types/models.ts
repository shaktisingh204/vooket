import type { Address, DeliveryEta, Product, ProductVariant, Restaurant, Store } from './catalog';
import type { ServiceClosure } from './api';

export type ServiceType = 'food' | 'grocery' | 'rides';

export interface SelectedOption {
  group_id: number;
  group_name: string;
  selection_type?: 'SINGLE' | 'MULTIPLE' | 'single' | 'multiple';
  group_is_active?: boolean;
  option_id: number;
  option_name: string;
  price?: number;
  option_price?: string | number;
  option_price_label?: string | null;
  option_is_available?: boolean;
}

export interface CartItem {
  id: number;
  cart_id: number;
  product_id: number;
  product_variant_id: number | null;
  unit_price: string;
  quantity: number;
  line_total: string;
  selected_options: SelectedOption[] | null;
  selected_addons: Record<string, unknown> | null;
  special_instructions: string | null;
  product?: Product | null;
  product_variant?: ProductVariant | null;
}

/** Subset of the backend cart quote the checkout reads. */
export interface CartPricingQuote {
  /** Set while the outlet's service is paused in its zone (zone closure). */
  service_closure?: ServiceClosure | null;
  distance_km?: number | null;
  extra_distance_km?: number;
  /** False when the outlet is beyond the maximum delivery distance. */
  deliverable?: boolean;
  undeliverable_message?: string | null;
  /** False when cash on delivery is not allowed at this distance. */
  cod_available?: boolean;
  cod_unavailable_message?: string | null;
  /** True when the admin option puts the weather surcharge in the delivery GST base. */
  weather_surcharge_gst_included?: boolean;
  /** Customer rank member discount line ("Silver member discount"). */
  rank_benefit?: { label?: string; rank_name?: string; free_delivery?: boolean } | null;
}

export interface Cart {
  id: number;
  user_id: number | null;
  session_id: string | null;
  cart_type: 'food' | 'grocery';
  vendor_id: number | null;
  address_id: number | null;
  delivery_mode?: 'instant' | 'scheduled';
  /** Food: the delivery slot this cart is booked for (ISO), null = deliver now. */
  scheduled_for?: string | null;
  /** Food: the server's wording of `scheduled_for` ("Tomorrow, 7:30 PM"). */
  scheduled_for_label?: string | null;
  subtotal: string;
  discount: string;
  /** Vooket Gold: the separate "Gold discount" bill line (items % off + free delivery). */
  gold_discount?: string;
  /** Customer rank member discount line (items % off + free delivery). */
  rank_discount?: string;
  tax: string;
  delivery_fee: string;
  delivery_gst_percent: string;
  delivery_gst_amount: string;
  packaging_fee?: string;
  handling_fee?: string;
  /** Extra per-km charge beyond the zone's base delivery distance. */
  extra_distance_fee?: string;
  /** Added while the delivery zone is in a weather mode (Admin). */
  weather_surcharge?: string;
  delivery_distance_km?: string | null;
  /** Backend quote; carries the delivery distance rule decisions. */
  pricing_quote?: CartPricingQuote | null;
  total: string;
  coupon_code: string | null;
  items_count: number;
  expires_at?: string | null;
  items: CartItem[];
  /** Server distance/ETA quote from the outlet to the cart's delivery address (GET /cart). */
  delivery_eta?: DeliveryEta | null;
}

export type OrderType = 'food' | 'grocery';

export type OrderStatus =
  | 'PLACED' | 'PENDING' | 'SCHEDULED' | 'ACCEPTED' | 'CONFIRMED' | 'PREPARING'
  | 'PICKING' | 'PROCESSING' | 'PACKING' | 'PACKED'
  | 'READY' | 'PARTNER_ASSIGNED' | 'PICKED_UP' | 'OUT_FOR_DELIVERY' | 'ARRIVED'
  | 'DELIVERED' | 'CANCELLED';

export type OrderPaymentStatus =
  | 'pending' | 'partial_paid' | 'paid' | 'failed' | 'refunded' | 'partially_refunded'
  | 'PENDING' | 'PAID' | 'FAILED' | 'REFUNDED' | 'PARTIALLY_REFUNDED';

export type ProductType = 'simple' | 'variable';

export interface OrderItem {
  id: number;
  order_id: number;
  product_id: number;
  product_variant_id: number | null;
  product_name: string;
  product_image: string | null;
  sku?: string | null;
  unit_price: string;
  price_snapshot?: string;
  quantity: number;
  line_total: string;
  selected_options?: SelectedOption[] | null;
  selected_addons?: Record<string, unknown> | null;
  special_instructions?: string | null;
  meta?: Record<string, unknown> | null;
  status: string;
}

export interface OrderStatusHistory {
  id: number;
  order_id: number;
  status: string;
  notes: string | null;
  changed_by: number | null;
  changed_by_type: string | null;
  meta: Record<string, unknown> | null;
  created_at: string;
}

export interface Order {
  id: number;
  order_number: string;
  user_id: number;
  vendor_id: number | null;
  restaurant_id: number | null;
  store_id: number | null;
  order_type: OrderType;
  status: OrderStatus;
  payment_status: OrderPaymentStatus;
  help_available?: boolean;
  /** Backend: a delivery-partner tip can still be added/changed (live, unpaid COD order). */
  tip_allowed?: boolean;
  tip_max_amount?: number;
  payment_method: 'wallet' | 'online' | 'cash_on_delivery' | 'upi' | 'card' | null;
  address_id: number | null;
  delivery_address_snapshot?: Address | null;
  subtotal: string;
  discount_amount: string;
  tax_amount: string;
  delivery_fee: string;
  delivery_gst_percent: string;
  delivery_gst_amount: string;
  packaging_fee: string;
  handling_fee: string;
  extra_distance_fee?: string;
  weather_surcharge?: string;
  platform_fee: string;
  total_amount: string;
  wallet_used: string;
  coupon_discount: string;
  coupon_code: string | null;
  /** Vooket Gold discount line (separate from the coupon discount). */
  gold_discount?: string;
  /** Customer rank member discount line; label in meta.rank_benefit. */
  rank_discount?: string;
  tip_amount: string;
  round_off?: string;
  customer_note: string | null;
  delivery_slot_id?: number | null;
  meta?: Record<string, unknown> | null;
  delivery_otp_verified_at?: string | null;
  delivery_payment_collected_at?: string | null;
  delivery_payment_collected_via?: string | null;
  delivery_payment_settled_at?: string | null;
  timing_type: 'instant' | 'scheduled';
  scheduled_at: string | null;
  refund_amount?: string;
  refund_status?: string | null;
  refunded_at?: string | null;
  /** Food kitchen stamp (kept even while a partner holds the order). */
  preparing_at?: string | null;
  /** Grocery preparation stamps (kept even while a partner holds the order). */
  picking_at?: string | null;
  packing_at?: string | null;
  packed_at?: string | null;
  ready_at?: string | null;
  created_at: string;
  updated_at?: string;
  items?: OrderItem[];
  statusHistory?: OrderStatusHistory[];
  status_history?: OrderStatusHistory[];
  restaurant?: Restaurant | null;
  store?: Store | null;
}

export interface PreparationInstructionOption {
  key: string;
  label: string;
  emoji: string;
}

export interface SelectedPreparationInstruction {
  key: string;
  label: string;
  emoji: string;
}

export interface PreparationInstructions {
  selected: SelectedPreparationInstruction[];
  note: string | null;
  restaurant_note: string | null;
  send_cutlery: boolean | null;
  updated_at: string | null;
}

export interface OrderItemPreparationInstructions extends PreparationInstructions {
  order_item_id: number;
}

export interface PreparationInstructionsPayload {
  service: OrderType;
  options: PreparationInstructionOption[];
  editable: boolean;
  editable_statuses: string[];
  max_note_length: number;
  instructions: PreparationInstructions;
  items: OrderItemPreparationInstructions[];
}

export interface UpdatePreparationInstructionsInput {
  selected: string[];
  note?: string | null;
  items?: { order_item_id: number; selected: string[]; note?: string | null }[];
}

export interface PaymentCheckoutPayload {
  payment_number: string;
  provider_order_id: string | null;
  amount_paise: number;
  amount: number;
  currency: string;
  method: string;
  key_id: string | null;
  mock: boolean;
  /** Gateway customer for saved cards; null when saved cards are off. */
  customer_id?: string | null;
}

/** One row of the combined payment history (GET /payments/history). */
export interface PaymentHistoryEntry {
  id: string;
  source: 'order' | 'ride' | 'wallet';
  source_id: number;
  service: string | null;
  reference: string | null;
  title: string;
  amount: number;
  direction: 'credit' | 'debit';
  payment_method: string | null;
  payment_status: string | null;
  status: string | null;
  occurred_at: string | null;
}

export interface SavedCard {
  id: string;
  network: string | null;
  issuer: string | null;
  last4: string | null;
  type: string | null;
  expiry_month: number | null;
  expiry_year: number | null;
  created_at: number | null;
}

export interface PaymentVerifyResult {
  status: 'SUCCESS' | 'FAILED' | string;
  already_processed: boolean;
  payment_number: string;
  paid_at: string | null;
}

export type CouponType = 'percentage' | 'fixed' | 'shipping';
export type CouponService = 'food' | 'grocery' | 'ride' | 'all' | null;

export interface Coupon {
  id: number;
  code: string;
  name: string;
  description: string | null;
  type: CouponType;
  value: string;
  max_discount: string | null;
  min_order_amount: string;
  service: CouponService;
  starts_at: string | null;
  expires_at: string | null;
  first_order_only: boolean;
  is_active: boolean;
  status: string;
}

export type RideStatus =
  | 'REQUESTING' | 'REQUESTED' | 'SEARCHING_DRIVER' | 'DRIVER_ASSIGNED'
  | 'DRIVER_ARRIVING' | 'DRIVER_ARRIVED' | 'TRIP_STARTED' | 'TRIP_IN_PROGRESS'
  | 'IN_PROGRESS' | 'TRIP_COMPLETED' | 'COMPLETED' | 'CANCELLED' | 'NO_DRIVER_FOUND';

export interface VehicleType {
  id: number;
  name: string;
  code: string;
  icon: string | null;
  description: string | null;
  capacity: number;
  ac: boolean;
  is_active: boolean;
  sort_order: number;
}

export interface RideEstimate {
  vehicle_type: VehicleType;
  distance_km: number;
  duration_min: number;
  base_fare: string;
  distance_charge: string;
  time_charge: string;
  booking_fee: string;
  platform_fee: string;
  tax_amount: string;
  estimated_fare: string;
  fare_rule_id: number;
  discount_amount?: string | number;
  /** Present when the estimate was requested with a coupon code. */
  coupon?: RideCouponPreview;
}

export interface RideCouponPreview {
  code: string;
  applied: boolean;
  discount: number;
  message: string | null;
}

/** What the customer still owes on a ride, or got credited back. */
export interface RidePaymentSummary {
  fare: number;
  /** Unpaid part of the final fare (0 once covered). */
  amount_due: number;
  /** Paid above the final fare and credited to the wallet. */
  excess_credited: number;
  /** True for a completed ride with an amount due: show "Pay now". */
  payable_now: boolean;
}

export interface Ride {
  id: number;
  ride_number: string;
  user_id: number;
  driver_id: number | null;
  vehicle_id: number | null;
  vehicle_type_id: number | null;
  status: RideStatus;
  pickup_address: string | null;
  pickup_latitude: string;
  pickup_longitude: string;
  destination_address: string | null;
  destination_latitude: string;
  destination_longitude: string;
  distance_km: string | null;
  duration_min: number | null;
  base_fare: string;
  distance_charge: string;
  time_charge: string;
  booking_fee: string;
  platform_fee: string;
  surge_multiplier?: string;
  surge_amount?: string;
  waiting_charge?: string;
  tip_amount?: string;
  discount_amount?: string;
  tax_amount?: string;
  estimated_fare: string;
  final_fare: string | null;
  coupon_code: string | null;
  wallet_used?: string;
  payment_method: string | null;
  payment_status: string;
  cash_collected?: boolean;
  cash_collected_amount?: string | null;
  cash_collected_at?: string | null;
  cash_collected_via?: string | null;
  cash_settled?: boolean;
  cash_settled_at?: string | null;
  otp?: string;
  otp_verified?: boolean;
  is_scheduled?: boolean;
  scheduled_at: string | null;
  driver_assigned_at: string | null;
  driver_arriving_at: string | null;
  driver_arrived_at: string | null;
  trip_started_at: string | null;
  trip_completed_at: string | null;
  cancelled_at: string | null;
  cancel_reason: string | null;
  created_at: string;
  /** Server-computed money position against the final fare (see RidePaymentService). */
  payment_summary?: RidePaymentSummary;
  vehicle_type?: VehicleType | null;
  driver?: {
    id: number;
    name?: string;
    phone?: string | null;
    rating?: string | null;
    photo?: string | null;
    vehicle_number?: string | null;
    vehicle_model?: string | null;
    vehicle_color?: string | null;
    vehicle_type?: { id: number; name: string } | null;
    latitude?: string | null;
    longitude?: string | null;
    last_location_at?: string | null;
    user?: { id: number; name: string; phone?: string | null; avatar?: string | null } | null;
  } | null;
}

export interface AppConfig {
  maps: { enabled: boolean; provider: string | null; public_key: string | null };
  delivery?: { per_km_fee: number; free_delivery_above: number | null; free_delivery_km: number | null };
  captcha?: { enabled: boolean; site_key?: string | null };
  analytics?: { enabled: boolean; key?: string | null };
  media?: { enabled: boolean; cloud_name?: string | null };
  payments?: {
    enabled?: boolean;
    provider?: string | null;
    mode?: string | null;
    key_id?: string | null;
    /** False when no real payment gateway is configured: hide card/UPI checkout and top-ups. */
    online_available?: boolean;
  };
  google?: { enabled?: boolean; provider?: string | null; client_id?: string | null };
  otp?: {
    enabled?: boolean;
    /** Server switch AUTH_REGISTRATION_REQUIRE_OTP. Only an explicit false skips the sign-up OTP step. */
    registration_required?: boolean;
  };
  branding?: {
    name?: string;
    logo?: string | null;
    currency?: string;
    support_phone?: string | null;
    support_email?: string | null;
  };
}

export interface PlaceResult {
  id: string;
  place_id?: string | null;
  name?: string | null;
  provider?: string | null;
  main: string;
  text: string;
  secondary: string | null;
  formatted_address?: string | null;
  address?: string | null;
  latitude: number | null;
  longitude: number | null;
  city?: string | null;
  state?: string | null;
  postal_code?: string | null;
  country?: string | null;
}

export interface SearchPlacesResponse {
  results: PlaceResult[];
  provider?: string | null;
  fallback?: boolean;
  correlation_id?: string | null;
}

export interface PlaceDetails {
  latitude: number;
  longitude: number;
  address: string;
  place_id?: string | null;
  name?: string | null;
  provider?: string | null;
  formatted_address?: string | null;
  city?: string | null;
  state?: string | null;
  postal_code?: string | null;
  country?: string | null;
}

export interface ReverseGeocode {
  latitude: number;
  longitude: number;
  address: string;
  formatted_address?: string | null;
  provider?: string | null;
  street: string | null;
  city: string | null;
  state: string | null;
  postal_code: string | null;
  country: string | null;
  locality?: string | null;
  area?: string | null;
}

export interface RideRoute {
  distance_km: number;
  duration_min: number;
  polyline: string | null;
  source: string;
  status: string;
}

export interface NearbyDriver {
  id: number;
  vehicle_type_id: number;
  vehicle_type_name: string | null;
  latitude: number;
  longitude: number;
  distance_km: number;
  eta_min: number;
  rating: number;
}

export interface OrderTrackingPickup {
  latitude: number;
  longitude: number;
  name: string;
  address: string | null;
}

export interface OrderTrackingDropoff {
  latitude: number;
  longitude: number;
  address: string;
}

export interface OrderTrackingOrder {
  id: number;
  order_number: string;
  service_type?: OrderType;
  status: string;
  status_label?: string;
  pickup: OrderTrackingPickup | null;
  dropoff: OrderTrackingDropoff | null;
  timestamps?: Record<string, string>;
  cancel_reason?: string | null;
}

export interface OrderTrackingPartner {
  id: number;
  name: string;
  phone: string | null;
  vehicle_type?: string | null;
  vehicle_number: string | null;
  photo?: string | null;
  rating?: number | null;
}

export interface OrderTrackingLocation {
  lat: number | null;
  lng: number | null;
  heading: number | null;
  speed: number | null;
  accuracy: number | null;
  recorded_at: string | null;
  is_stale: boolean;
}

export interface OrderTrackingRoute {
  polyline: string | null;
  distance_km: number | null;
  duration_min: number | null;
  status: string;
}

export interface OrderTrackingStatus {
  enabled: boolean;
  in_progress: boolean;
  source: 'realtime' | 'polling';
  last_updated_at: string | null;
  location_stale: boolean;
}

export interface OrderTracking {
  order: OrderTrackingOrder;
  partner: OrderTrackingPartner | null;
  location: OrderTrackingLocation | null;
  route: OrderTrackingRoute;
  eta: number | null;
  tracking: OrderTrackingStatus;
}
/** C6 reorder response. Older backends answered with a placed order instead. */
export interface ReorderUnavailableItem {
  product_id?: number | null;
  name?: string | null;
  product_name?: string | null;
  reason?: string | null;
}

export interface ReorderResult {
  cart?: (Partial<Cart> & { cart_type?: 'food' | 'grocery' | string | null }) | null;
  unavailable_items?: ReorderUnavailableItem[];
  /** Legacy shape fields (an Order). */
  order_type?: OrderType;
  id?: number;
}

/** GET /rides/{id}/tracking snapshot. */
export interface RideTracking {
  ride?: {
    id: number;
    status: string;
    pickup?: { latitude: number | null; longitude: number | null } | null;
    destination?: { latitude: number | null; longitude: number | null } | null;
  } | null;
  location?: { lat: number | null; lng: number | null; heading?: number | null; is_stale?: boolean } | null;
  route?: { polyline: string | null; distance_km: number | null; duration_min: number | null; status?: string } | null;
  eta?: number | null;
}

/** C5 ride receipt. Amounts may arrive as strings or numbers. */
export interface RideReceipt {
  /** Backend (C5) sends vehicle_type as a plain name and the trip times as requested_at / started_at / completed_at. */
  ride: Omit<Partial<Ride>, 'vehicle_type'> & {
    id: number;
    vehicle_type?: string | { name?: string | null } | null;
    requested_at?: string | null;
    started_at?: string | null;
    completed_at?: string | null;
    currency?: string | null;
  };
  fare_breakdown: {
    base: number | string | null;
    distance: number | string | null;
    time: number | string | null;
    surge: number | string | null;
    night?: number | string | null;
    fees?: number | string | null;
    waiting?: number | string | null;
    tip?: number | string | null;
    tax: number | string | null;
    discount: number | string | null;
    total: number | string | null;
  };
  payment?: {
    method?: string | null;
    status?: string | null;
    paid_at?: string | null;
    reference?: string | null;
    payment_number?: string | null;
    wallet_used?: number | string | null;
  } | null;
  driver?: { name?: string | null; vehicle?: string | { number?: string | null; type?: string | null; model?: string | null } | null } | null;
  pickup?: { address?: string | null } | string | null;
  drop?: { address?: string | null } | string | null;
  distance_km?: number | string | null;
  duration_min?: number | string | null;
}

export interface OutletReview {
  id: number;
  rating: number;
  comment: string | null;
  images?: string[];
  reviewer_name: string;
  /** "PS" for "Priya S." (older payloads omit it; derive from the name). */
  reviewer_initials?: string | null;
  created_at: string | null;
}

export interface ReviewSummary {
  average: number | null;
  count: number;
  distribution: Record<string, number>;
}

/* ------------------------------------------------------------------ */
/* Home: live order card + zone weather                                */
/* ------------------------------------------------------------------ */

/** A live Food / Grocery order or ride, as the home "Track order" card shows it. */
export interface ActiveOrderCard {
  kind: 'food' | 'grocery' | 'ride';
  id: number;
  status: string;
  /** Plain-English status line from the API ("Preparing your order"). */
  status_text: string;
  /** Restaurant / store name, or "Ride to …". */
  title: string;
  image?: string | null;
  order_number?: string;
  ride_number?: string;
  items_count?: number;
  vehicle?: string | null;
  vehicle_code?: string | null;
  placed_at?: string | null;
}

export interface ActiveOrders {
  orders: ActiveOrderCard[];
  ride: ActiveOrderCard | null;
}

export type ZoneWeatherMode = 'normal' | 'rain' | 'heavy_rain' | 'extreme_heat';

/** Weather mode of the zone holding the delivery location. */
export interface ZoneWeather {
  mode: ZoneWeatherMode;
  label: string;
  is_active: boolean;
  message: string | null;
  eta_buffer_minutes: number;
  surcharge: { food: number; grocery: number };
  zone_id: number | null;
}
