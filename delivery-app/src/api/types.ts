

export type PartnerRole = 'driver' | 'delivery_partner';
export type DeliveryServiceType = 'food' | 'grocery';

export interface UserRole {
  id: number;
  name: string;
  slug: string;
}

export interface AuthUser {
  id: number;
  name: string;
  email?: string | null;
  phone?: string | null;
  country_code?: string | null;
  avatar?: string | null;
  user_type?: string | null;
  is_active?: boolean;
  rating?: string | number | null;
  roles?: UserRole[];
}

export interface VehicleType {
  id: number;
  name: string;
  code: string;
  icon?: string | null;
  description?: string | null;
  capacity?: number;
  ac?: boolean;
  is_active?: boolean;
}

export interface Vehicle {
  id: number;
  driver_id: number;
  vehicle_type_id?: number | null;
  make?: string | null;
  model?: string | null;
  color?: string | null;
  year?: number | null;
  registration_number?: string | null;
  status?: string | null;
  is_active?: boolean;
  vehicle_type?: VehicleType | null;
}

export interface Driver {
  id: number;
  user_id: number;
  /** Home address (owner and admin only). */
  address?: string | null;
  city?: string | null;
  state?: string | null;
  pincode?: string | null;
  /** Account photo URL (avatar, or the public profile_photo KYC upload); profile endpoint only. */
  profile_photo_url?: string | null;
  vehicle_type_id?: number | null;
  status?: string | null;
  vehicle_number?: string | null;
  vehicle_model?: string | null;
  vehicle_color?: string | null;
  license_number?: string | null;
  license_expiry?: string | null;
  aadhar_number?: string | null;
  pan_number?: string | null;
  bank_account_name?: string | null;
  bank_account_number?: string | null;
  bank_ifsc?: string | null;
  bank_name?: string | null;
  latitude?: string | number | null;
  longitude?: string | number | null;
  last_location_at?: string | null;
  is_online?: boolean;
  is_busy?: boolean;
  is_verified?: boolean;
  verified_at?: string | null;
  rejection_reason?: string | null;
  reviewed_at?: string | null;
  rating?: string | number | null;
  rating_count?: number;
  total_trips?: number;
  accepted_rides?: number;
  rejected_rides?: number;
  vehicle_type?: VehicleType | null;
  vehicles?: Vehicle[];
}

export interface PartnerDocument {
  type: string;
  file_path: string;
  filename: string;
  status: string;
}

export interface DeliveryPartner {
  id: number;
  user_id: number;
  /** Home address (owner and admin only). */
  address?: string | null;
  city?: string | null;
  state?: string | null;
  pincode?: string | null;
  /** Account photo URL (avatar, or the public profile_photo KYC upload); profile endpoint only. */
  profile_photo_url?: string | null;
  status?: string | null;
  service_type?: DeliveryServiceType | null;
  vehicle_type?: string | null;
  vehicle_number?: string | null;
  vehicle_model?: string | null;
  vehicle_color?: string | null;
  license_number?: string | null;
  license_expiry?: string | null;
  aadhar_number?: string | null;
  bank_account_name?: string | null;
  bank_account_number?: string | null;
  bank_ifsc?: string | null;
  bank_name?: string | null;
  latitude?: string | number | null;
  longitude?: string | number | null;
  last_location_at?: string | null;
  is_online?: boolean;
  is_busy?: boolean;
  rejection_reason?: string | null;
  reviewed_at?: string | null;
  documents?: PartnerDocument[];
  rating?: string | number | null;
  rating_count?: number;
  total_deliveries?: number;
  total_earnings?: string | number | null;
  accepted_orders?: number;
  rejected_orders?: number;
}

export type JobProfile = Driver | DeliveryPartner;

export interface Payout {
  id: number;
  payout_number: string;
  party_type?: string | null;
  amount: string | number;
  currency: string;
  status: string;
  mode?: string | null;
  failure_reason?: string | null;
  admin_remark?: string | null;
  processed_at?: string | null;
  /** Bank reference (UTR) of the transfer, recorded by admin when the payout is paid. */
  utr?: string | null;
  bank_account_name?: string | null;
  bank_account_number?: string | null;
  bank_ifsc?: string | null;
  bank_name?: string | null;
  created_at: string;
  /** Settlement records this payout paid (present once it is paid). */
  linked_settlements?: { id: number; settlement_number: string; period_start: string | null; period_end: string | null; status: string }[];
}

/** A settlement record generated when one of your payouts is marked paid. */
export interface SettlementRecord {
  id: number;
  settlement_number: string;
  party_type: string;
  gross_earnings: string | number;
  total_commission: string | number;
  total_adjustments: string | number;
  net_payable: string | number;
  amount_paid: string | number;
  status: string;
  period_start: string | null;
  period_end: string | null;
  paid_at: string | null;
  settlement_items_count?: number;
  payout?: { id: number; payout_number: string; amount: string | number; status: string; utr: string | null; processed_at: string | null } | null;
}

export type WalletService = 'food' | 'grocery' | 'ride';
export type WalletDirection = 'credit' | 'debit';

export interface WalletSummary {
  wallet_type: string;
  currency: string;
  balance: number;
  pending_balance: number;
  available_balance: number;
  total_earned: number;
  /** Cash owed to the platform (cash-float policy). */
  cash_payable?: number;
  /** Whether a positive float must be kept before taking cash jobs. */
  cash_float_required?: boolean | number;
  total_credited: number;
  total_debited: number;
  status: string;
}

export interface WalletTransactionEntry {
  transaction_id: string;
  type: string;
  service: WalletService | null;
  direction: WalletDirection;
  amount: number;
  balance_before: number;
  balance_after: number;
  currency: string;
  status: string;
  reference?: number | null;
  description?: string | null;
  created_at: string;
}

export interface RideCustomer {
  id: number;
  name: string;
  phone?: string | null;
}

export interface Ride {
  id: number;
  ride_number: string;
  user_id: number;
  driver_id?: number | null;
  vehicle_type_id?: number | null;
  status: string;
  pickup_address?: string | null;
  pickup_latitude?: string | number | null;
  pickup_longitude?: string | number | null;
  destination_address?: string | null;
  destination_latitude?: string | number | null;
  destination_longitude?: string | number | null;
  distance_km?: string | number | null;
  duration_min?: number | null;
  base_fare?: string | number | null;
  distance_charge?: string | number | null;
  time_charge?: string | number | null;
  estimated_fare?: string | number | null;
  final_fare?: string | number | null;
  payment_method?: string | null;
  payment_status?: string | null;
  cash_collected?: boolean;
  cash_collected_amount?: string | number | null;
  cash_collected_at?: string | null;
  cash_collected_via?: string | null;
  cash_settled?: boolean;
  cash_settled_at?: string | null;
  // The trip OTP is never sent to drivers: the customer reads it out and the driver submits it.
  otp_verified?: boolean;
  otp_verified_at?: string | null;
  payment?: DeliveryPaymentState;
  created_at?: string | null;
  vehicle_type?: VehicleType | null;
  user?: RideCustomer | null;
  /** Server ETA, the same number the rider's tracking screen shows. */
  live_eta?: LiveEta | null;
  /** Consented, fresh customer position for the assigned partner / driver. */
  customer_live_location?: CustomerLiveLocation | null;
}

export interface RideRequest {
  id: number;
  ride_id: number;
  driver_id?: number | null;
  status: string;
  distance_km?: string | number | null;
  sent_at?: string | null;
  responded_at?: string | null;
  expires_at?: string | null;
  attempt?: number;
  /** Net earning after commission, computed by the server for this offer. */
  estimated_earning?: { fare: number; commission_percentage: number; commission: number; earning: number } | null;
  ride: Ride;
}

export interface OrderItem {
  id?: number;
  product_id?: number | null;
  product_name: string;
  product_image?: string | null;
  unit_price?: string | number | null;
  quantity: number;
  line_total?: string | number | null;
  selected_options?: unknown;
  selected_addons?: unknown;
  /** Backend-normalised options + add-ons the customer chose. */
  customizations?: OrderItemCustomization[];
  /** Chosen variant (size/pack) snapshot, when the line has one. */
  variant_name?: string | null;
  special_instructions?: string | null;
}

export interface OrderItemCustomization {
  group_name: string | null;
  option_name: string;
  /** Extra charge per unit; already included in `unit_price`. */
  price: number;
  kind: 'option' | 'addon';
}

export interface Address {
  id: number;
  label?: string | null;
  contact_name?: string | null;
  contact_phone?: string | null;
  address_line_1?: string | null;
  address_line_2?: string | null;
  landmark?: string | null;
  city?: string | null;
  state?: string | null;
  postal_code?: string | null;
  country?: string | null;
  latitude?: string | number | null;
  longitude?: string | number | null;
  type?: string | null;
}

export interface VendorLite {
  id: number;
  business_name?: string | null;
  vendor_type?: string | null;
  address?: string | null;
  logo?: string | null;
  phone?: string | null;
}

export interface DeliveryOrder {
  id: number;
  order_number: string;
  order_type?: string | null;
  status: string;
  payment_status?: string | null;
  payment_method?: string | null;
  subtotal?: string | number | null;
  discount_amount?: string | number | null;
  tax_amount?: string | number | null;
  delivery_fee?: string | number | null;
  packaging_fee?: string | number | null;
  platform_fee?: string | number | null;
  tip_amount?: string | number | null;
  total_amount?: string | number | null;
  delivery_payment_collected_at?: string | null;
  delivery_payment_collected_via?: string | null;
  delivery_payment_settled_at?: string | null;
  delivery_otp_verified_at?: string | null;
  /** Stamped when the vendor marks the order ready (kept while a partner holds it). */
  ready_at?: string | null;
  /** Grocery: stamped when picking and packing are done. */
  packed_at?: string | null;
  /** Server pickup gate: true once the vendor has finished the order. */
  ready_for_pickup?: boolean | null;
  customer_note?: string | null;
  preparation_time_min?: number | null;
  delivery_address_snapshot?: unknown;
  created_at?: string | null;
  items?: OrderItem[];
  vendor?: VendorLite | null;
  address?: Address | null;
  user?: RideCustomer | null;
  /** Server ETA, the same number the customer's tracking screen shows. */
  live_eta?: LiveEta | null;
  /** Consented, fresh customer position for the assigned partner / driver. */
  customer_live_location?: CustomerLiveLocation | null;
}

/**
 * The customer's own live position, sent by the backend only to the partner /
 * driver assigned to the active order / ride, only when the customer agreed
 * to share it and only while it is fresh. Absent / null otherwise: fall back
 * to the delivery address / pickup point.
 */
export interface CustomerLiveLocation {
  latitude: number;
  longitude: number;
  accuracy: number | null;
  updated_at: string;
  age_seconds: number;
}

/** Server-calculated ETA (backend LiveEtaService). `minutes` is null when the job is not moving. */
export interface LiveEta {
  minutes: number | null;
  distance_km: number | null;
  stage: 'to_pickup' | 'to_customer' | 'to_destination' | null;
  source: string | null;
  arrives_at: string | null;
}

export interface DispatchOfferMeta {
  service_type?: string | null;
  service_label?: string | null;
  /** The partner's expected earning, snapshotted at offer time by the backend. */
  estimated_earning?: string | number | null;
  /** Explicitly-named alias of estimated_earning (what will be credited). */
  estimated_partner_earning?: number | null;
  earning_breakdown?: DeliveryEarningBreakdown | null;
  /** The customer's delivery charge. Informational only - never the earning. */
  customer_delivery_fee?: number | null;
  delivery_distance_km?: string | number | null;
  offered_at?: string | null;
  /**
   * Grocery trip context for this offer. `extend` means the partner already
   * has a trip and accepting would add a stop; `open` means it starts one.
   */
  trip?: {
    mode: 'open' | 'extend' | 'single';
    current_stops?: number;
    max_stops?: number;
    can_accept?: boolean;
    reasons?: string[];
  } | null;
}

/** A single measured hop of the trip. `from_order_id` is null for the pickup leg. */
export interface BatchRouteLeg {
  from_order_id?: number | null;
  to_order_id: number;
  distance_km: number;
  duration_min: number;
}

export interface BatchRouteStop {
  order_id: number;
  order_number: string;
  label?: string | null;
  point: { lat: number; lng: number };
  leg_distance_km: number;
  leg_duration_min: number;
  status: string;
}

/**
 * A map-measured trip. Every leg was resolved through the backend maps
 * provider, so the partner navigates real distances rather than a drawn line.
 */
export interface BatchRoute {
  pickup: { lat: number; lng: number };
  pickup_label?: string | null;
  stops: BatchRouteStop[];
  legs: BatchRouteLeg[];
  total_distance_km: number;
  total_duration_min: number;
  measured_at?: string | null;
}

/** One order on the trip. Each stop keeps its own status, payment and OTP. */
export interface BatchStop {
  sequence: number | null;
  order_id: number;
  order_number: string;
  status: string;
  order: DeliveryOrder;
}

/**
 * Grocery trip envelope returned by `active-job` when the partner is carrying
 * more than one scheduled grocery order. Non-batched jobs still return a bare
 * `DeliveryOrder`, so clients must treat this as the union case.
 */
export interface ActiveBatchJob {
  batch_id: number | null;
  batch_number: string | null;
  order_type?: string | null;
  status: string;
  stop_count: number;
  /** Stops still on the trip. Drops by one each time a stop is completed. */
  remaining_stops?: number;
  /** Stops completed since this trip opened. */
  completed_stops?: number;
  /** The next stop the partner has to act on. */
  current_stop?: {
    sequence: number | null;
    order_id: number;
    order_number: string;
    status: string;
  } | null;
  max_stops: number;
  window_start?: string | null;
  window_end?: string | null;
  route: BatchRoute | null;
  stops: BatchStop[];
  /** Convenience alias for the first stop, matching the legacy payload. */
  order: DeliveryOrder | null;
  orders: DeliveryOrder[];
}

export function isActiveBatchJob(job: DeliveryOrder | ActiveBatchJob | null | undefined): job is ActiveBatchJob {
  return !!job && typeof job === 'object' && 'stops' in job && Array.isArray((job as ActiveBatchJob).stops);
}
export interface DispatchLog {
  id: number;
  dispatch_type?: string | null;
  order_id?: number | null;
  ride_id?: number | null;
  candidate_id?: number | null;
  candidate_type?: string | null;
  distance_km?: string | number | null;
  status: string;
  created_at?: string | null;
  expires_at?: string | null;
  meta?: DispatchOfferMeta | null;
  order: DeliveryOrder;
}

/**
 * Wallet figures for the payout panel, enforced server-side by
 * `partner_min_wallet_balance`. Never used as a trust boundary: the payout
 * endpoint recomputes all three.
 */
export interface PayoutOverview {
  /** Spendable wallet balance (balance less pending reservations). */
  wallet_balance: number;
  /** Amount that must REMAIN after a payout, set by Super Admin. Not a payout minimum. */
  minimum_wallet_balance: number;
  /** Exact ceiling the backend will accept: available less the floor. */
  available_withdrawable_amount: number;
  /** Cash collected on COD orders / cash rides still owed to the platform (negative wallet balance). */
  cash_payable?: number;
  /** Maximum cash payable allowed before new cash jobs are held back. */
  cash_payable_limit?: number;
  /** Money actually transferred to your bank (payouts marked paid). */
  total_settled?: number;
  /** Payout requests still awaiting transfer. */
  pending_payouts?: number;
  last_settled_at?: string | null;
  last_settled_amount?: number | null;
  last_utr?: string | null;
}

export interface EarningsSummary {
  today: number;
  this_week: number;
  this_month: number;
  total: number;
  total_trips?: number;
  total_deliveries?: number;
  payout?: PayoutOverview;
}

export interface DeliveryEarningBreakdown {
  service?: DeliveryServiceType | null;
  customer_delivery_fee?: number | null;
  basis?: EarningBasis | null;
  per_km?: number | null;
  /** The customer's free-delivery allowance in km. */
  free_distance_km?: number | null;
  /** Fixed partner earning guaranteed for the free-delivery portion. */
  first_distance_earning?: number | null;
  first_distance_earning_key?: string | null;
  distance_km?: number | null;
  /** Chargeable distance beyond the free-delivery allowance. */
  additional_distance_km?: number | null;
  /** Admin-funded component: additional_distance_km x per_km. */
  additional_admin_earning?: number | null;
  distance_earning?: number | null;
  platform_funded?: number | null;
}

export type EarningBasis =
  | 'customer_delivery_fee_plus_free_distance_earning'
  | 'customer_delivery_fee_plus_admin_per_km'
  | 'customer_delivery_fee_plus_admin_funded_amount'
  | 'accepted_offer_snapshot'
  | 'customer_delivery_fee'
  | 'customer_delivery_fee_distance_unavailable';

export interface DeliveryEarningEntry {
  id: number;
  earning_number: string;
  amount: string | number;
  currency?: string;
  status: string;
  paid_at?: string | null;
  created_at: string;
  delivered_at?: string | null;
  order_id?: number | null;
  order_number?: string | null;
  order_type?: DeliveryServiceType | null;
  vendor_name?: string | null;
  delivered_to?: string | null;
  breakdown?: DeliveryEarningBreakdown | null;
}

export interface DeliveryPartnerEarnings extends EarningsSummary {
  earnings?: Paginated<DeliveryEarningEntry>;
}

export type EarningPeriod = 'today' | 'week' | 'month' | 'all';

/** Serviceable zone as returned by the public `/zones` list. */
export interface Zone {
  id: number;
  name: string;
  code?: string | null;
  city?: string | null;
  food_enabled?: boolean;
  grocery_enabled?: boolean;
}

/** One address suggestion from `/geocode/search`. */
export interface PlaceResult {
  provider?: string | null;
  place_id?: string | null;
  id?: string | null;
  name?: string | null;
  main?: string | null;
  formatted_address?: string | null;
  address?: string | null;
  text?: string | null;
  secondary?: string | null;
  latitude?: number | null;
  longitude?: number | null;
  city?: string | null;
  state?: string | null;
  postal_code?: string | null;
  country?: string | null;
  locality?: string | null;
  area?: string | null;
}

export interface SearchPlacesResponse {
  results: PlaceResult[];
  provider?: string | null;
  fallback?: boolean;
  correlation_id?: string | null;
}

/** Normalised address for a coordinate pair from `/geocode/reverse`. */
export interface ReverseGeocode {
  formatted_address?: string | null;
  address?: string | null;
  secondary?: string | null;
  latitude?: number | null;
  longitude?: number | null;
  city?: string | null;
  state?: string | null;
  postal_code?: string | null;
  country?: string | null;
  locality?: string | null;
  area?: string | null;
  place_id?: string | null;
}

/** Zone lookup for a coordinate pair from `/serviceability`. */
export interface ServiceabilityResult {
  serviceable: boolean;
  zone: { id: number; name: string } | null;
  service: string;
  reason: string | null;
}

export interface Availability {
  is_online: boolean;
}

export interface MapsClientConfig {
  enabled: boolean;
  provider: string | null;
  public_key: string | null;
  map_id?: string | null;
  default_center?: { latitude: number; longitude: number } | null;
  default_zoom?: number;
}

export type DeliverySettlementState = 'settled' | 'pending';

export interface DeliveryPaymentState {
  amount: number;
  collected_at: string | null;
  settlement: DeliverySettlementState;
  settled_at: string | null;
  required: number;
  available: number;
  shortfall: number;
  wallet_balance: number;
  payment_method?: string | null;
  payment_status?: string | null;
  /** Ride fare the rider owes (the final fare once known). */
  fare?: number;
  /** Unpaid part of the fare after online, wallet and collected cash. */
  amount_due?: number;
}

export interface CashConfirmResponse {
  order: DeliveryOrder;
  payment: DeliveryPaymentState;
}

export interface RideCashResponse {
  ride: Ride;
  payment: DeliveryPaymentState;
}

export interface RideSettleResponse extends RideCashResponse {
  settled: boolean;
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
}

export interface PaymentVerifyResult {
  status: 'SUCCESS' | 'FAILED' | string;
  already_processed: boolean;
  payment_number: string;
  paid_at: string | null;
}

export interface WalletTopupVerifyResult {
  status: string;
  payment_number: string;
  already_processed: boolean;
  wallet: WalletSummary;
}
export interface Paginated<T> {
  data: T[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

/** C9: GET /driver/earnings/rides row (PartnerOperationsController::driverRideEarnings). */
export interface RideEarningRow {
  id: number;
  ride_id: number | null;
  ride_number?: string | null;
  created_at?: string | null;
  pickup?: string | null;
  drop?: string | null;
  distance_km?: number | null;
  duration_min?: number | null;
  payment_method?: string | null;
  trip_fare?: number | null;
  commission?: number | null;
  earning?: number | null;
  status?: string | null;
}

export interface SupportMessage {
  id: number;
  message: string;
  user_id?: number | null;
  /** True for the partner's own messages; admin replies are false. */
  is_from_customer?: boolean;
  sender_type?: string | null;
  is_admin?: boolean;
  created_at?: string | null;
}

export interface SupportTicket {
  id: number;
  ticket_number?: string | null;
  ticket_type?: string | null;
  subject?: string | null;
  description?: string | null;
  status: string;
  priority?: string | null;
  created_at?: string | null;
  updated_at?: string | null;
  category?: string | null;
  messages?: SupportMessage[];
}

export interface OtpSendResult {
  token: string;
  expires_at?: string;
}

export interface Session {
  user: AuthUser;
  token: string;
}

export type DocumentReviewStatus = 'pending' | 'approved' | 'rejected' | string;

/** One uploaded KYC document (GET /driver/documents, /delivery-partner/documents). */
export interface UploadedDocument {
  /** Key used by the authenticated download route. */
  key: number;
  type: string;
  filename?: string | null;
  file_kind: 'image' | 'pdf' | 'file';
  status: DocumentReviewStatus;
  rejection_reason?: string | null;
  uploaded_at?: string | null;
  /** API path (relative to the API base) that streams the file to its owner. */
  download_path: string;
}

export interface DocumentList {
  application_status: string;
  reviewed_at?: string | null;
  rejection_reason?: string | null;
  document_types: string[];
  missing_types: string[];
  documents: UploadedDocument[];
}

/** In-app inbox row (GET /notifications). */
export interface AppNotification {
  id: number;
  title: string;
  body?: string | null;
  type?: string | null;
  reference_type?: string | null;
  reference_id?: number | null;
  data?: Record<string, unknown> | null;
  is_read: boolean;
  read_at?: string | null;
  created_at?: string | null;
}

export type TopupMethod = 'upi' | 'card' | 'net_banking';

/** An admin pause of a service in the partner's / driver's zone (GET .../zone-closure). */
export interface ZoneClosure {
  id: number;
  zone_id: number;
  zone_name?: string | null;
  service: 'food' | 'grocery' | 'ride' | 'all';
  reason: string;
  message?: string | null;
  reopens_at?: string | null;
  reopens_at_label?: string | null;
  until_further_notice: boolean;
  partner_message: string;
}

export interface ZoneClosureStatus {
  closure: ZoneClosure | null;
  closures: ZoneClosure[];
  paused_services: string[];
}

/** Delivery partner rank (GET /delivery-partner/rank). */
export interface PartnerRankTier {
  slug: string;
  name: string;
  color?: string | null;
  min_deliveries: number;
  min_rating: number;
  min_on_time_percent: number;
  incentive_percent: number;
  benefits: string[];
  is_current: boolean;
}

export interface PartnerRank {
  rank: {
    slug: string | null;
    name: string | null;
    color?: string | null;
    incentive_percent: number;
    dispatch_priority: number;
    benefits: string[];
    stats: {
      deliveries: number;
      rating: number;
      rating_count: number;
      timed_deliveries: number;
      on_time_deliveries: number;
      on_time_percent: number | null;
    };
    next: {
      slug: string;
      name: string;
      min_deliveries: number;
      min_rating: number;
      min_on_time_percent: number;
      remaining_deliveries: number;
    } | null;
  };
  on_time_minutes: number;
  tiers: PartnerRankTier[];
}

/** Ride driver (rider) rank (GET /driver/rank). */
export interface DriverRankTier {
  slug: string;
  name: string;
  color?: string | null;
  min_rides: number;
  min_rating: number;
  min_acceptance_percent: number;
  /** 100 = no limit. */
  max_cancellation_percent: number;
  incentive_percent: number;
  benefits: string[];
  is_current: boolean;
}

export interface DriverRank {
  rank: {
    slug: string | null;
    name: string | null;
    color?: string | null;
    incentive_percent: number;
    dispatch_priority: number;
    benefits: string[];
    stats: {
      rides: number;
      rating: number;
      rating_count: number;
      answered_requests: number;
      accepted_requests: number;
      released_rides: number;
      acceptance_percent: number | null;
      cancellation_percent: number | null;
    };
    next: {
      slug: string;
      name: string;
      min_rides: number;
      min_rating: number;
      min_acceptance_percent: number;
      max_cancellation_percent: number;
      remaining_rides: number;
    } | null;
  };
  tiers: DriverRankTier[];
}
