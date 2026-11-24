import { useEffect, useMemo, useRef, useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useSearchParams } from 'react-router-dom';
import {
  Search,
  X,
  ChevronRight,
  CalendarClock,
  Truck,
  Star,
  RefreshCw,
  Wifi,
  StickyNote,
  Phone,
  AlertTriangle,
} from 'lucide-react';
import { GROCERY_FULFILMENT_STEPS, ordersApi, penaltiesApi } from '@/repositories/vendor';
import { cancellationPayload, penaltyWarning, REJECT_REASONS, type PenaltyReason } from '@/lib/penalties';
import { useAuthStore } from '@/store/authStore';
import { useOrderRingStore } from '@/store/orderRingStore';
import { PrintBillButtons } from '@/components/orders/PrintBillButtons';
import type { GroceryFulfilmentStep } from '@/repositories/vendor';
import { ApiError } from '@/lib/api';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { StatusBadge } from '@/components/ui/status';
import { toast } from '@/components/ui/toast';
import { formatCurrency, formatDateTime, timeFromNow } from '@/lib/utils';
import type {
  OrderItemCustomization,
  PreparationInstructions,
  SelectedPreparationInstruction,
  VendorDeliveryPartnerCandidate,
  VendorDispatchLog,
  VendorOrder,
  VendorOrderItem,
  VendorOrderItemOption,
} from '@/typings/models';

const optionPrice = (o: VendorOrderItemOption): number => {
  const raw = o.option_price != null && o.option_price !== '' ? o.option_price : o.price;
  return Number(raw) || 0;
};

/**
 * The customer's chosen options/add-ons for a line. Prefers the backend's
 * normalised `customizations`; falls back to the enriched `selected_options`
 * snapshot for payloads from older API builds.
 */
function itemCustomizations(item: VendorOrderItem): OrderItemCustomization[] {
  if (Array.isArray(item.customizations)) return item.customizations;
  return (item.selected_options ?? [])
    .filter((o) => o && typeof o.option_name === 'string' && o.option_name.trim() !== '')
    .map((o) => ({ group_name: o.group_name || null, option_name: o.option_name, price: optionPrice(o), kind: 'option' as const }));
}

/** Options grouped by group name ("Size" → ["Large"]); ungrouped add-ons go under "Add-ons". */
function groupCustomizations(item: VendorOrderItem): [string, OrderItemCustomization[]][] {
  const byGroup = new Map<string, OrderItemCustomization[]>();
  for (const c of itemCustomizations(item)) {
    const key = c.group_name ?? (c.kind === 'addon' ? 'Add-ons' : 'Options');
    byGroup.set(key, [...(byGroup.get(key) ?? []), c]);
  }
  return [...byGroup.entries()];
}

/**
 * List queries the vendor orders page renders. They share the `vendor-orders`
 * key prefix but differ by tab/page/search, so a status change has to be
 * written into every cached page for the row to update wherever it's shown.
 */
type VendorOrdersListCache = { data: VendorOrder[]; current_page?: number; last_page?: number; total?: number };

function patchOrderInListCaches(
  qc: ReturnType<typeof useQueryClient>,
  orderId: number,
  patch: Partial<VendorOrder>,
) {
  qc.setQueriesData<VendorOrdersListCache>({ queryKey: ['vendor-orders'] }, (old) => {
    if (!old || !Array.isArray(old.data)) return old;
    let changed = false;
    const data = old.data.map((order) => {
      if (order.id !== orderId) return order;
      changed = true;
      return { ...order, ...patch };
    });
    return changed ? { ...old, data } : old;
  });
}

/**
 * Order line prices come from the order-time snapshot. Decimals are kept only
 * when the snapshot carries them, so a round ₹299 stays ₹299 while a variable
 * item like ₹109.43 keeps its paise.
 */
const formatItemPrice = (value: number | string): string => {
  const num = Number(value);
  if (!Number.isFinite(num)) return '₹0';
  const decimals = Number.isInteger(num) ? 0 : 2;
  return new Intl.NumberFormat('en-IN', {
    style: 'currency',
    currency: 'INR',
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  }).format(num);
};

/** How many item lines a row shows before collapsing into "+N more". */
const MAX_VISIBLE_ITEM_LINES = 3;

/**
 * Compact per-item option summary: options are grouped by their group name so a
 * variable product reads as "Add-ons: Adrak, Elaichi" and "Size: Large" without
 * widening the row. Purely decorative summary — the drawer shows full detail.
 */
function OptionSummaryLines({ item }: { item: VendorOrderItem }) {
  const groups = groupCustomizations(item);
  if (groups.length === 0) return null;

  return (
    <>
      {groups.map(([group, entries]) => (
        <span key={group} className="block max-w-full truncate text-[11px] leading-snug text-neutral-400">
          <span className="font-medium text-neutral-500">{group}:</span>{' '}
          {entries.map((c) => `${c.option_name}${c.price > 0 ? ` +${formatItemPrice(c.price)}` : ''}`).join(', ')}
        </span>
      ))}
    </>
  );
}

/**
 * The order's items, shown directly in the table from the API snapshot. Names,
 * quantities and line prices all come from the stored order rows — never from
 * the current product catalog — so an old order cannot change appearance when
 * a product is renamed, repriced or deleted.
 */
function OrderItemsSummary({ order }: { order: VendorOrder }) {
  const items = order.items ?? [];
  const totalQuantity = items.reduce((sum, item) => sum + (Number(item.quantity) || 0), 0);
  const totalLines = items.length;
  const visible = items.slice(0, MAX_VISIBLE_ITEM_LINES);
  const hidden = totalLines - visible.length;

  if (totalLines === 0) {
    return <span className="text-[13px] text-neutral-400">—</span>;
  }

  return (
    <div style={{ minWidth: 180 }}>
      <p className="mb-0.5 text-[11px] font-medium text-neutral-400">
        {totalQuantity} item{totalQuantity === 1 ? '' : 's'}
      </p>
      <ol className="space-y-1">
        {visible.map((item, i) => {
          const name = item.product_name?.trim() || 'Unknown item';
          const quantity = Number(item.quantity) || 1;
          const lineTotal =
            Number(item.line_total) > 0 ? Number(item.line_total) : Number(item.unit_price) || 0;
          return (
            <li key={item.id ?? `${name}-${i}`} className="max-w-full">
              <p className="truncate text-[13px] font-medium leading-snug text-neutral-800" title={name}>
                {name}
                {item.variant_name && <span className="font-normal text-neutral-600"> ({item.variant_name})</span>}
                <span className="font-normal text-neutral-500"> ×{quantity}</span>
                {lineTotal > 0 && (
                  <span className="font-normal text-neutral-500"> · {formatItemPrice(lineTotal)}</span>
                )}
              </p>
              <OptionSummaryLines item={item} />
            </li>
          );
        })}
      </ol>
      {hidden > 0 && <p className="mt-1 text-xs font-medium text-neutral-400">+{hidden} more</p>}
    </div>
  );
}

/**
 * Compact food-only indicators (restaurant note / cutlery) derived from the
 * stored preparation-instructions snapshot. The full values still live in the
 * order drawer.
 */
function FoodIndicatorChips({ order }: { order: VendorOrder }) {
  if (order.order_type !== 'food') return null;
  const prep = readPreparationInstructions(order);
  const restaurantNote = prep.restaurant_note ?? prep.note;

  if (!restaurantNote && prep.send_cutlery == null) return null;

  return (
    <div className="mt-1.5 flex w-full flex-wrap items-center gap-1">
      {restaurantNote && (
        <span className="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700 ring-1 ring-inset ring-amber-200">
          <StickyNote className="h-3 w-3" /> Note
        </span>
      )}
      {prep.send_cutlery === false && (
        <span className="inline-flex items-center rounded-full bg-neutral-100 px-2 py-0.5 text-[11px] font-medium text-neutral-600 ring-1 ring-inset ring-neutral-200">
          No cutlery
        </span>
      )}
      {prep.send_cutlery === true && (
        <span className="inline-flex items-center rounded-full bg-neutral-100 px-2 py-0.5 text-[11px] font-medium text-neutral-600 ring-1 ring-inset ring-neutral-200">
          Cutlery
        </span>
      )}
    </div>
  );
}

const META_KEY = 'preparation_instructions';

const emptyInstructions: PreparationInstructions = {
  selected: [],
  note: null,
  restaurant_note: null,
  send_cutlery: null,
  updated_at: null,
};

function readPreparationInstructions(order: VendorOrder): PreparationInstructions {
  if (order.order_type !== 'food') return emptyInstructions;
  const stored = order.meta?.[META_KEY];
  if (!stored || typeof stored !== 'object') return emptyInstructions;
  return { ...emptyInstructions, ...(stored as PreparationInstructions) };
}

function readItemPreparationInstructions(
  order: VendorOrder,
): { orderItemId: number; note: string | null; selected: SelectedPreparationInstruction[] }[] {
  if (order.order_type !== 'food') return [];
  return (order.items ?? [])
    .map((item) => {
      const stored = item.meta?.[META_KEY];
      if (!stored || typeof stored !== 'object') return null;
      const value = stored as PreparationInstructions;
      if ((!value.selected || value.selected.length === 0) && !value.note) return null;
      return {
        orderItemId: item.id ?? 0,
        note: value.note ?? null,
        selected: value.selected ?? [],
      };
    })
    .filter((v): v is { orderItemId: number; note: string | null; selected: SelectedPreparationInstruction[] } => v !== null);
}

/**
 * Fallback next-step map, only used if an order payload predates the
 * server-computed `vendor_actions` list. The backend state machine is the
 * source of truth; there is no vendor self-delivery, so nothing past READY.
 */
const fallbackFlow: Record<string, string[]> = {
  SCHEDULED: ['accepted', 'cancelled'],
  PLACED: ['accepted', 'cancelled'],
  PENDING: ['accepted', 'cancelled'],
  ACCEPTED: ['preparing', 'cancelled'],
  CONFIRMED: ['preparing', 'cancelled'],
  PREPARING: ['ready', 'cancelled'],
};

const foodActionLabels: Record<string, string> = {
  accepted: 'Accept order',
  preparing: 'Start preparing',
  ready: 'Mark ready for pickup',
};

const groceryActionLabels: Record<string, string> = {
  accepted: 'Accept order',
  picking: 'Start picking items',
  packing: 'Start packing',
  packed: 'Mark as packed',
  preparing: 'Start packing',
  processing: 'Start picking items',
  ready: 'Ready for pickup',
};

const actionLabel = (action: string, orderType: string) =>
  ((orderType === 'grocery' ? groceryActionLabels : foodActionLabels)[action] ??
    `Mark as ${action.replace(/_/g, ' ')}`);

const stepsFor = (orderType: string): { label: string; keys: string[] }[] =>
  orderType === 'grocery'
    ? [
        { label: 'New order', keys: ['SCHEDULED', 'PLACED', 'PENDING'] },
        { label: 'Accepted', keys: ['ACCEPTED', 'CONFIRMED'] },
        { label: 'Picking', keys: ['PICKING', 'PROCESSING', 'PREPARING'] },
        { label: 'Packing', keys: ['PACKING', 'PACKED'] },
        { label: 'Ready', keys: ['READY'] },
        { label: 'Out for delivery', keys: ['PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED'] },
        { label: 'Delivered', keys: ['DELIVERED'] },
      ]
    : [
        { label: 'New order', keys: ['SCHEDULED', 'PLACED', 'PENDING'] },
        { label: 'Accepted', keys: ['ACCEPTED', 'CONFIRMED'] },
        { label: 'Preparing', keys: ['PREPARING'] },
        { label: 'Ready', keys: ['READY'] },
        { label: 'Out for delivery', keys: ['PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED'] },
        { label: 'Delivered', keys: ['DELIVERED'] },
      ];

/**
 * A partner can be assigned while the store is still preparing the order.
 * The order then stays PARTNER_ASSIGNED and the store's progress lives on the
 * stage timestamps, so the stepper reads the preparation stage from those.
 */
const preparationStage = (order: VendorOrder): string => {
  const status = order.status.toUpperCase();
  if (status !== 'PARTNER_ASSIGNED') return status;
  if (order.ready_at) return 'READY';
  if (order.order_type === 'grocery') {
    if (order.packed_at) return 'PACKED';
    if (order.packing_at) return 'PACKING';
    if (order.picking_at) return 'PICKING';
  }
  if (order.preparing_at) return 'PREPARING';
  return 'ACCEPTED';
};

const PARTNER_DELIVERY_STATUSES = ['PARTNER_ASSIGNED', 'PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED', 'DELIVERED'];

/** What the assigned partner is doing right now, in the store's words. */
const partnerProgressLabel = (order: VendorOrder): string => {
  switch (order.status.toUpperCase()) {
    case 'PARTNER_ASSIGNED':
      return order.ready_at || (order.order_type === 'grocery' && order.packed_at)
        ? 'Coming to collect the order'
        : 'Assigned — will collect once the order is ready';
    case 'PICKED_UP':
      return 'Picked up the order';
    case 'OUT_FOR_DELIVERY':
      return 'On the way to the customer';
    case 'ARRIVED':
      return 'Arrived at the customer';
    case 'DELIVERED':
      return 'Delivered';
    default:
      return 'Assigned';
  }
};

const cancelledByLabel = (type?: string | null): string => {
  switch (type) {
    case 'customer':
      return 'the customer';
    case 'admin':
      return 'support';
    case 'vendor':
      return 'your store';
    case 'delivery_partner':
      return 'the delivery partner';
    default:
      return 'someone else';
  }
};

const statusTabs = ['active', 'delivered', 'cancelled'];

/**
 * Manual-assignment states: while the order is packed/ready and a partner has
 * not been claimed yet, the vendor can hand-pick the delivery partner. This is
 * the override/recovery path for Food and Grocery orders alike — a scheduled
 * Grocery order additionally defaults to manual dispatch (see
 * SCHEDULED_DISPATCHABLE_STATUSES for the PACKED gate the backend keeps).
 */
const MANUAL_ASSIGNABLE_STATUSES = ['READY', 'PACKED'];

const isManualDispatchOrder = (order: VendorOrder): boolean =>
  ['food', 'grocery'].includes(order.order_type) &&
  MANUAL_ASSIGNABLE_STATUSES.includes(order.status.toUpperCase()) &&
  order.delivery_partner_id == null;

const serviceLabel = (orderType: string): string =>
  orderType === 'grocery' ? 'Grocery delivery' : 'Food delivery';

/**
 * Only an offer that is still open means the vendor is waiting on a partner —
 * earlier rejected or expired requests must not read as pending.
 */
const pendingOffer = (order: VendorOrder): VendorDispatchLog | null =>
  (order.dispatch_logs ?? []).find((log) => log.status?.toLowerCase() === 'pending') ?? null;

function formatDistanceKm(km: number | null | undefined): string {
  if (km == null) return 'Location unavailable';
  return km < 1 ? `${Math.round(km * 1000)} m` : `${km.toFixed(1)} km`;
}

function AssignPartnerModal({
  order,
  onClose,
  onAssigned,
}: {
  order: VendorOrder;
  onClose: () => void;
  onAssigned: () => void;
}) {
  const qc = useQueryClient();
  const [confirming, setConfirming] = useState<VendorDeliveryPartnerCandidate | null>(null);

  const { data, isLoading, isError, refetch, isRefetching } = useQuery({
    queryKey: ['vendor-orders', 'eligible-partners', order.id],
    queryFn: () => ordersApi.eligibleDeliveryPartners(order.id),
  });

  const assign = useMutation({
    mutationFn: (partnerId: number) => ordersApi.assignDeliveryPartner(order.id, partnerId),
    onSuccess: () => {
      toast('Delivery request sent to the partner');
      void qc.invalidateQueries({ queryKey: ['vendor-orders'] });
      onAssigned();
      onClose();
    },
    onError: (err) => {
      toast(err instanceof Error ? err.message : 'Assignment failed', 'error');
      setConfirming(null);
    },
  });

  const offer = pendingOffer(order);
  const { tone: requestTone, label: requestLabel } = order.delivery_partner_id
    ? ({ tone: 'success', label: 'Partner assigned' } as const)
    : offer
      ? ({ tone: 'warning', label: 'Awaiting partner acceptance' } as const)
      : ({ tone: 'info', label: 'Pick a delivery partner' } as const);

  const serviceName = serviceLabel(order.order_type);
  const partnerCount = data?.length ?? 0;

  const [query, setQuery] = useState('');
  const [filter, setFilter] = useState<'all' | 'online' | 'on_job' | 'offline'>('all');

  const partnerStatus = (partner: VendorDeliveryPartnerCandidate) =>
    partner.status ?? (partner.is_online ? (partner.is_busy ? 'on_job' : 'online') : 'offline');

  const assignable = (partner: VendorDeliveryPartnerCandidate) =>
    partner.available_for_assignment ?? partner.available;

  const rows = useMemo(() => {
    const term = query.trim().toLowerCase();
    return (data ?? []).filter((partner) => {
      if (term && !partner.name.toLowerCase().includes(term)) return false;
      if (filter !== 'all' && partnerStatus(partner) !== filter) return false;
      return true;
    });
  }, [data, query, filter]);

  const select = (partner: VendorDeliveryPartnerCandidate) => {
    if (assign.isPending) return;
    if (!assignable(partner)) {
      toast('This partner cannot be assigned for this order right now', 'error');
      return;
    }
    setConfirming(partner);
  };

  const confirmAndSend = (partner: VendorDeliveryPartnerCandidate) => {
    if (assign.isPending) return;
    assign.mutate(partner.id);
  };

  const cancelConfirm = () => {
    if (assign.isPending) return;
    setConfirming(null);
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-black/40" onClick={onClose} />
      <div className="relative flex max-h-[85vh] w-full max-w-lg flex-col overflow-hidden rounded-2xl bg-white shadow-float">
        <div className="flex items-center justify-between border-b border-ink-100 px-5 py-4">
          <div className="flex w-full items-center justify-between gap-2">
            <div className="min-w-0">
              <p className="font-bold text-neutral-900">Assign delivery partner</p>
              <p className="truncate text-xs text-neutral-400">{order.order_number}</p>
            </div>
            <button onClick={onClose} className="shrink-0 rounded-lg p-2 text-neutral-500 hover:bg-ink-50">
              <X className="h-5 w-5" />
            </button>
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-2 border-b border-ink-100 px-5 py-3">
          <Badge tone="info">
            <Truck className="h-3 w-3" /> {serviceName}
          </Badge>
          <Badge tone="neutral">Manual assignment</Badge>
          <Badge tone={requestTone}>{requestLabel}</Badge>
        </div>

        <div className="flex-1 overflow-y-auto p-5">
          {confirming ? (
            <div className="space-y-4">
              <div className="rounded-xl border border-brand-200 bg-brand-50 p-4">
                <p className="text-xs font-semibold uppercase tracking-wide text-brand-700">
                  Confirm partner
                </p>
                <div className="mt-3 flex items-center gap-3">
                  <Avatar name={confirming.name} />
                  <div className="min-w-0">
                    <p className="truncate text-sm font-semibold text-neutral-900">{confirming.name}</p>
                    <p className="text-xs text-neutral-500">
                      {serviceName} · {formatDistanceKm(confirming.distance_km)} away
                    </p>
                  </div>
                </div>
                <p className="mt-3 text-xs text-brand-700">
                  A delivery request will be sent to {confirming.name}. The order stays
                  unassigned until they accept it.
                </p>
              </div>
              <div className="flex gap-2">
                <Button
                  size="sm"
                  variant="outline"
                  className="flex-1"
                  disabled={assign.isPending}
                  onClick={cancelConfirm}
                >
                  Cancel
                </Button>
                <Button
                  size="sm"
                  className="flex-1"
                  disabled={assign.isPending}
                  onClick={() => confirmAndSend(confirming)}
                >
                  {assign.isPending && assign.variables === confirming.id ? 'Sending…' : 'Assign partner'}
                </Button>
              </div>
            </div>
          ) : isLoading ? (
            <div className="space-y-3">
              <Skeleton className="h-16" />
              <Skeleton className="h-16" />
              <Skeleton className="h-16" />
            </div>
          ) : isError ? (
            <ErrorState onRetry={() => void refetch()} />
          ) : !data || data.length === 0 ? (
            <div className="py-10 text-center">
              <Truck className="mx-auto mb-2 h-8 w-8 text-neutral-300" />
              <p className="text-sm font-medium text-neutral-700">No {serviceName.toLowerCase()} delivery partners registered</p>
              <p className="text-xs text-neutral-400">
                No approved {serviceName.toLowerCase()} partners exist yet. Ask a partner to register and get approved, then refresh.
              </p>
              <Button size="sm" variant="outline" className="mt-4" onClick={() => void refetch()}>
                <RefreshCw className="h-3.5 w-3.5" /> Refresh
              </Button>
            </div>
          ) : (
            <>
              <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <p className="text-xs font-semibold uppercase tracking-wide text-neutral-400">
                  {rows.length} of {partnerCount} {serviceName.toLowerCase()} partner{partnerCount === 1 ? '' : 's'}
                </p>
                <button
                  onClick={() => void refetch()}
                  className="flex items-center gap-1 text-xs font-medium text-brand-600 hover:text-brand-700"
                >
                  <RefreshCw className={`h-3.5 w-3.5 ${isRefetching ? 'animate-spin' : ''}`} /> Refresh
                </button>
              </div>
              <div className="mb-3 flex flex-wrap items-center gap-2">
                <div className="relative min-w-0 flex-1">
                  <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
                  <Input
                    placeholder="Search partner name…"
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    className="w-full pl-9"
                  />
                </div>
                <select
                  className="h-10 rounded-lg border border-ink-200 bg-white px-3 text-sm"
                  value={filter}
                  onChange={(e) => setFilter(e.target.value as typeof filter)}
                >
                  <option value="all">All statuses</option>
                  <option value="online">Online</option>
                  <option value="on_job">On a job</option>
                  <option value="offline">Offline</option>
                </select>
              </div>
              {rows.length === 0 ? (
                <p className="py-8 text-center text-sm text-neutral-400">No partners match this search or filter.</p>
              ) : (
                <div className="space-y-2">
                  {rows.map((partner: VendorDeliveryPartnerCandidate) => {
                    const status = partnerStatus(partner);
                    const canAssign = assignable(partner);
                    const unavailable = !canAssign || !partner.has_current_location;
                    return (
                      <div
                        key={partner.id}
                        className="flex items-center gap-3 rounded-xl border border-ink-100 px-3 py-2.5"
                      >
                        <Avatar name={partner.name} />
                        <div className="min-w-0 flex-1">
                          <div className="flex items-center gap-2">
                            <p className="truncate text-sm font-semibold text-neutral-900">{partner.name}</p>
                            {status === 'offline' ? (
                              <Badge tone="neutral">offline</Badge>
                            ) : status === 'on_job' ? (
                              <Badge tone="warning">On a job</Badge>
                            ) : (
                              <Badge tone="success">
                                <Wifi className="h-3 w-3" /> Available
                              </Badge>
                            )}
                            {canAssign && partner.is_busy && (
                              <Badge tone="warning">
                                On batch · {partner.active_batch_order_count} stop{partner.active_batch_order_count === 1 ? '' : 's'}
                              </Badge>
                            )}
                          </div>
                          <div className="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-neutral-500">
                            <span className={partner.distance_km == null ? 'italic text-neutral-400' : 'text-neutral-600'}>
                              {partner.distance_km == null ? 'Location unavailable' : formatDistanceKm(partner.distance_km)}
                            </span>
                            <span className="inline-flex items-center gap-1">
                              <Star className="h-3 w-3 text-amber-400" /> {partner.rating > 0 ? partner.rating.toFixed(1) : 'New'}
                            </span>
                            {partner.vehicle_type && <span className="capitalize">{partner.vehicle_type}</span>}
                            {partner.service_label && <span className="text-neutral-400">{partner.service_label}</span>}
                          </div>
                        </div>
                        <Button
                          size="sm"
                          variant={assign.isPending ? 'secondary' : 'primary'}
                          disabled={assign.isPending || unavailable}
                          title={
                            status === 'offline'
                              ? 'This partner is offline'
                              : unavailable
                                ? 'This partner cannot be assigned for this order right now'
                                : undefined
                          }
                          onClick={() => select(partner)}
                        >
                          {assign.isPending && assign.variables === partner.id
                            ? 'Sending…'
                            : status === 'offline'
                              ? 'Offline'
                              : unavailable
                                ? 'Unavailable'
                                : 'Assign'}
                        </Button>
                      </div>
                    );
                  })}
                </div>
              )}
              <p className="mt-3 text-[11px] text-neutral-400">
                Partners far from the pickup or offline are still listed for reference — the recipient still accepts the request
                and nothing is assigned until they do.
              </p>
            </>
          )}
        </div>
      </div>
    </div>
  );
}

const allActionsFor = (order: VendorOrder): string[] =>
  order.vendor_actions ?? fallbackFlow[order.status.toUpperCase()] ?? [];

/** Forward steps only (the cancel action is rendered separately). */
const actionsFor = (order: VendorOrder): string[] => allActionsFor(order).filter((s) => s !== 'cancelled');

const canCancel = (order: VendorOrder): boolean => allActionsFor(order).includes('cancelled');

/** The vendor has not accepted yet, so cancelling is a plain reject. */
const isNewOrder = (order: VendorOrder): boolean =>
  ['SCHEDULED', 'PLACED', 'PENDING'].includes(order.status.toUpperCase());

const isPartnerHeld = (order: VendorOrder): boolean =>
  order.status.toUpperCase() === 'PARTNER_ASSIGNED' && order.delivery_partner_id != null;

/** 409: the order moved on since it was loaded. Refresh rather than guess. */
const isStaleUpdate = (err: unknown): boolean => err instanceof ApiError && err.status === 409;

function ScheduledSlotNotice({ order, className }: { order: VendorOrder; className?: string }) {
  const schedule = order.meta?.delivery_schedule as
    | { delivery_mode?: string; slot_date?: string; start_time?: string; end_time?: string; label?: string }
    | undefined;

  const scheduled =
    schedule?.delivery_mode === 'scheduled' &&
    !!schedule.slot_date &&
    !['DELIVERED', 'CANCELLED'].includes(order.status.toUpperCase());

  if (!scheduled) {
    return null;
  }

  const windowLabel =
    schedule.label ??
    `${(schedule.start_time ?? '').slice(0, 5)} - ${(schedule.end_time ?? '').slice(0, 5)}`;

  return (
    <p className={`flex items-center gap-1 text-[11px] text-brand-700 ${className ?? ''}`}>
      <CalendarClock className="h-3 w-3 shrink-0" />
      <span className="font-semibold">Scheduled</span>
      {new Date(`${schedule.slot_date}T${(schedule.start_time ?? '00:00').slice(0, 5)}`).toLocaleString(undefined, {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        hour: 'numeric',
        minute: '2-digit',
      })}
      <span className="text-brand-600">&middot; {windowLabel}</span>
    </p>
  );
}

function OrderStepper({ order }: { order: VendorOrder }) {
  const current = preparationStage(order);
  const steps = stepsFor(order.order_type);
  const index = steps.findIndex((s) => s.keys.includes(current));
  return (
    <div className="flex items-center">
      {steps.map((s, i) => {
        const reached = index === -1 ? current === 'CANCELLED' ? i < 0 : false : i < index;
        const active = i === index;
        return (
          <div key={s.label} className="flex flex-1 items-center last:flex-none">
            <div className="flex flex-col items-center gap-1">
              <span
                className={`flex h-6 w-6 items-center justify-center rounded-full text-[11px] font-semibold ${
                  active
                    ? 'bg-brand-600 text-white'
                    : reached
                      ? 'bg-emerald-500 text-white'
                      : 'bg-ink-100 text-neutral-400'
                }`}
              >
                {i + 1}
              </span>
              <span className={`whitespace-nowrap text-[10px] ${active ? 'font-semibold text-brand-700' : reached ? 'text-neutral-500' : 'text-neutral-400'}`}>
                {s.label}
              </span>
            </div>
            {i < steps.length - 1 && (
              <div className={`mx-1 mb-4 h-0.5 flex-1 rounded ${i < index ? 'bg-emerald-400' : 'bg-ink-100'}`} />
            )}
          </div>
        );
      })}
    </div>
  );
}

type StatusVariables = { status: string; reason?: string; reasonCode?: PenaltyReason };

/**
 * One status mutation for the drawer and the row quick action. It always
 * sends the status the vendor was looking at, so a change made meanwhile by
 * the customer, admin or partner comes back as 409 instead of being
 * overwritten; on 409 the list and drawer are refreshed.
 */
/** Grocery picking/packing/packed go through their dedicated fulfilment endpoints. */
const isGroceryFulfilmentStep = (order: VendorOrder, status: string): status is GroceryFulfilmentStep =>
  order.order_type === 'grocery' && (GROCERY_FULFILMENT_STEPS as readonly string[]).includes(status);

function useOrderStatusMutation(order: VendorOrder, onUpdated?: (updated: VendorOrder) => void, onStale?: () => void) {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ status, reason, reasonCode }: StatusVariables) =>
      isGroceryFulfilmentStep(order, status)
        ? ordersApi.fulfil(order.id, status, { expectedStatus: order.status.toUpperCase() })
        : ordersApi.setStatus(order.id, status, { reason, reasonCode, expectedStatus: order.status.toUpperCase() }),
    onMutate: async ({ status }) => {
      await qc.cancelQueries({ queryKey: ['vendor-orders'] });
      const previousStatus = order.status;
      // A partner-held order keeps PARTNER_ASSIGNED; only its stage moves.
      if (!isPartnerHeld(order)) {
        patchOrderInListCaches(qc, order.id, { status: status.toUpperCase() });
      }
      return { previousStatus };
    },
    onError: (err, _variables, context) => {
      if (context) {
        patchOrderInListCaches(qc, order.id, { status: context.previousStatus });
      }
      toast(err instanceof Error ? err.message : 'Update failed', 'error');
      if (isStaleUpdate(err)) onStale?.();
    },
    onSuccess: (updated, { status }) => {
      toast(status === 'cancelled' ? 'Order cancelled. The customer will be refunded.' : 'Order updated');
      // Accepting or rejecting the order stops its new-order ring right away.
      useOrderRingStore.getState().resolve(order.id);
      void qc.invalidateQueries({ queryKey: ['vendor-order-sound-feed'] });
      if (status === 'cancelled') void qc.invalidateQueries({ queryKey: ['vendor-penalties'] });
      if (updated) {
        patchOrderInListCaches(qc, order.id, updated);
        onUpdated?.(updated);
      }
    },
    onSettled: () => {
      void qc.invalidateQueries({ queryKey: ['vendor-orders'] });
    },
  });
}

/**
 * Cancel (or reject) dialog. A reason is always required: it is shown to the
 * customer, and its code (out of stock / store closed / other) decides
 * whether a vendor penalty applies. The warning quotes the admin's penalty
 * rules (owner only; staff see a generic warning). The backend releases
 * reserved stock and starts the customer's refund.
 */
function CancelOrderDialog({
  order,
  pending,
  onConfirm,
  onClose,
}: {
  order: VendorOrder;
  pending: boolean;
  onConfirm: (reason: string, reasonCode: PenaltyReason) => void;
  onClose: () => void;
}) {
  const reject = isNewOrder(order);
  const staff = useAuthStore((s) => s.profile?.is_vendor_staff === true);
  // Dark stores are platform-operated and never charged penalties.
  const darkStore = useAuthStore((s) => !!(s.profile?.vendor as { is_dark_store?: boolean } | null | undefined)?.is_dark_store);
  const [choice, setChoice] = useState<PenaltyReason | null>(null);
  const [details, setDetails] = useState('');

  const rulesQ = useQuery({
    queryKey: ['vendor-penalties', 1],
    queryFn: () => penaltiesApi.list(1),
    enabled: !staff && !darkStore,
    staleTime: 5 * 60_000,
    retry: false,
  });

  const payload = cancellationPayload(choice, details);
  const rulesLoading = !staff && !darkStore && rulesQ.isLoading;
  const warning = penaltyWarning(choice, order, darkStore ? [] : staff || rulesQ.isError ? undefined : rulesQ.data?.rules);

  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-black/40" onClick={pending ? undefined : onClose} />
      <div role="dialog" aria-modal="true" aria-labelledby="cancel-order-title" className="relative w-full max-w-md rounded-2xl bg-white p-5 shadow-float">
        <p id="cancel-order-title" className="font-bold text-neutral-900">
          {reject ? 'Reject this order?' : 'Cancel this order?'}
        </p>
        <p className="mt-1 text-sm text-neutral-500">
          {order.order_number} · {formatCurrency(order.total_amount)}. Reserved stock is released and any payment is
          refunded to the customer automatically.
          {isPartnerHeld(order) && ' The assigned delivery partner is released and told not to collect it.'}
        </p>

        <fieldset className="mt-4 space-y-2">
          <legend className="mb-1 text-xs font-semibold uppercase tracking-wide text-neutral-400">Reason (required)</legend>
          {REJECT_REASONS.map((option) => (
            <label
              key={option.code}
              className={`flex cursor-pointer items-start gap-2 rounded-lg border px-3 py-2 text-sm ${
                choice === option.code ? 'border-brand-300 bg-brand-50' : 'border-ink-100'
              }`}
            >
              <input
                type="radio"
                name="cancel-reason"
                className="mt-0.5"
                value={option.code}
                checked={choice === option.code}
                onChange={() => setChoice(option.code)}
              />
              <span>
                <span className="block font-medium text-neutral-800">{option.label}</span>
                <span className="block text-xs text-neutral-500">{option.hint}</span>
              </span>
            </label>
          ))}
        </fieldset>

        <textarea
          className="mt-3 w-full rounded-lg border border-ink-200 px-3 py-2 text-sm"
          rows={2}
          maxLength={200}
          aria-label={choice === 'other' ? 'Reason for the customer' : 'Details for the customer'}
          placeholder={choice === 'other' ? 'Tell the customer why (required)' : 'Details for the customer (optional), e.g. which item'}
          value={details}
          onChange={(e) => setDetails(e.target.value)}
        />

        <div role="alert" className="mt-3 flex gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
          <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
          <span>{rulesLoading ? 'Checking the penalty policy…' : warning}</span>
        </div>

        <div className="mt-4 flex gap-2">
          <Button size="sm" variant="outline" className="flex-1" disabled={pending} onClick={onClose}>
            Keep order
          </Button>
          <Button
            size="sm"
            variant="danger"
            className="flex-1"
            disabled={pending || !payload || rulesLoading}
            title={!payload ? (choice === 'other' ? 'Tell the customer why' : 'Choose a reason first') : undefined}
            onClick={() => payload && onConfirm(payload.reason, payload.reason_code)}
          >
            {pending ? 'Cancelling…' : reject ? 'Reject order' : 'Cancel order'}
          </Button>
        </div>
      </div>
    </div>
  );
}

/** The assigned partner, and where they are in the delivery. */
function PartnerPanel({ order }: { order: VendorOrder }) {
  if (order.delivery_partner_id == null) return null;
  const partner = order.delivery_partner;
  const name = partner?.user?.name ?? 'Delivery partner';
  const phone = partner?.user?.phone;
  const status = order.status.toUpperCase();

  return (
    <div>
      <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">Delivery partner</p>
      <div className="flex items-center gap-3 rounded-xl border border-ink-100 px-3 py-2.5">
        <Avatar name={name} />
        <div className="min-w-0 flex-1">
          <p className="truncate text-sm font-semibold text-neutral-900">{name}</p>
          <p className="text-xs text-neutral-500">{partnerProgressLabel(order)}</p>
        </div>
        <StatusBadge status={(PARTNER_DELIVERY_STATUSES.includes(status) ? status : 'PARTNER_ASSIGNED').toLowerCase()} />
        {phone && (
          <a
            href={`tel:${phone}`}
            className="rounded-lg p-2 text-brand-600 hover:bg-brand-50"
            aria-label={`Call ${name}`}
          >
            <Phone className="h-4 w-4" />
          </a>
        )}
      </div>
    </div>
  );
}

function OrderDrawer({
  order,
  onClose,
  onAssign,
  onRefresh,
}: {
  order: VendorOrder;
  onClose: () => void;
  onAssign: () => void;
  onRefresh: () => void;
}) {
  const [confirmCancel, setConfirmCancel] = useState(false);
  const mutation = useOrderStatusMutation(
    order,
    (updated) => {
      setConfirmCancel(false);
      // Stay open while the store still has steps to take (e.g. partner
      // assigned but the order is still being prepared); close otherwise.
      if ((updated.vendor_actions ?? []).filter((a) => a !== 'cancelled').length === 0) onClose();
      else onRefresh();
    },
    () => {
      setConfirmCancel(false);
      onRefresh();
    },
  );

  const next = actionsFor(order);

  // Food-only. Values come from the order response's stored snapshot, so
  // historical orders stay readable even if the wording changes later.
  const prep = readPreparationInstructions(order);
  const itemPrep = readItemPreparationInstructions(order);
  const restaurantNote = prep.restaurant_note ?? prep.note;
  const noCutlery = prep.send_cutlery === false;
  const hasInstructions =
    prep.selected.length > 0 || !!restaurantNote || noCutlery || itemPrep.length > 0;

  return (
    <div className="fixed inset-0 z-50 flex justify-end">
      <div className="absolute inset-0 bg-black/40" onClick={onClose} />
      <div className="relative h-full w-full max-w-lg overflow-y-auto bg-white shadow-float animate-slide-up">
        <div className="sticky top-0 z-10 flex items-center justify-between border-b border-ink-100 bg-white/90 px-5 py-4 backdrop-blur">
          <div>
            <p className="font-bold text-neutral-900">{order.order_number}</p>
            <p className="text-xs text-neutral-400">{timeFromNow(order.created_at)}</p>
          </div>
          <button onClick={onClose} className="rounded-lg p-2 text-neutral-500 hover:bg-ink-50">
            <X className="h-5 w-5" />
          </button>
        </div>

        <div className="space-y-5 p-5">
          <OrderStepper order={order} />

          <div className="flex items-center justify-between">
            <StatusBadge status={order.status.toLowerCase()} />
            <span className="text-xs text-neutral-400 capitalize">{order.payment_method ?? '—'} · {order.payment_status}</span>
          </div>

          <ScheduledSlotNotice order={order} />

          <div>
            <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">Print</p>
            <PrintBillButtons orderId={order.id} showWidthPicker />
          </div>

          <div>
            <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-neutral-400">Customer</p>
            <p className="font-semibold text-neutral-900">{order.user?.name ?? '—'}</p>
            <p className="text-sm text-neutral-500">{order.user?.phone ?? ''}</p>
          </div>

          {order.customer_note && (
            <div>
              <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-neutral-400">Note</p>
              <p className="rounded-xl bg-ink-50 px-3 py-2 text-sm text-neutral-700">{order.customer_note}</p>
            </div>
          )}

          {hasInstructions && (
            <div className="rounded-xl border-2 border-amber-300 bg-amber-50/70 p-3">
              <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-amber-700">
                Food instructions
              </p>

              {prep.selected.length > 0 && (
                <ul className="space-y-1">
                  {prep.selected.map((instruction) => (
                    <li key={instruction.key} className="text-sm font-medium text-amber-900">
                      {instruction.emoji ? `${instruction.emoji} ` : ''}
                      {instruction.label}
                    </li>
                  ))}
                </ul>
              )}

              {itemPrep.map((item) => {
                const line = (order.items ?? []).find((i) => i.id === item.orderItemId);
                return (
                  <div key={item.orderItemId} className="mt-2 text-sm text-amber-900">
                    {item.selected.length > 0 && (
                      <p className="font-medium">
                        {line?.product_name ?? 'Item'}:{' '}
                        {item.selected.map((s) => s.label).join(', ')}
                      </p>
                    )}
                    {item.note && <p className="text-amber-800">Note: {item.note}</p>}
                  </div>
                );
              })}

              {restaurantNote && (
                <div className="mt-2">
                  <p className="text-xs font-semibold uppercase tracking-wide text-amber-700">
                    Restaurant note
                  </p>
                  <p className="mt-0.5 text-sm text-amber-900">{restaurantNote}</p>
                </div>
              )}

              {noCutlery && (
                <p className="mt-2 text-sm font-medium text-amber-900">Cutlery: Don't send cutlery</p>
              )}

              <p className="mt-2 text-[11px] text-amber-700/80">
                Customer requests only. Confirm availability with the kitchen before promising.
              </p>
            </div>
          )}

          <div>
            <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">Items</p>
            <div className="overflow-hidden rounded-xl border border-ink-100">
              {(order.items ?? []).map((it) => (
                <div key={it.id ?? it.product_name + it.product_id} className="flex items-start gap-3 border-b border-ink-100 px-3 py-2.5 last:border-0">
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-medium text-neutral-900">
                      {it.product_name}
                      {it.variant_name && <span className="font-normal text-neutral-600"> ({it.variant_name})</span>}
                    </p>
                    {groupCustomizations(it).length > 0 && (
                      <ul className="mt-1 space-y-0.5">
                        {groupCustomizations(it).map(([group, entries]) => (
                          <li key={group} className="text-xs text-neutral-500">
                            <span className="font-medium text-neutral-600">{group}:</span>{' '}
                            {entries.map((c, ci) => (
                              <span key={`${c.option_name}-${ci}`}>
                                {ci > 0 && ', '}
                                {c.option_name}
                                {c.price > 0 && <span className="text-neutral-400"> (+{formatCurrency(c.price)})</span>}
                              </span>
                            ))}
                          </li>
                        ))}
                      </ul>
                    )}
                    <p className="mt-1 text-xs text-neutral-400">
                      {formatCurrency(it.unit_price)} × {it.quantity}
                      {itemCustomizations(it).some((c) => c.price > 0) && ' (incl. options)'}
                    </p>
                    {it.vendor_unit_price != null && (
                      <p className="text-xs text-neutral-500" title="What you are paid for this line (your price)">
                        Your price {formatCurrency(it.vendor_unit_price)} × {it.quantity} ={' '}
                        {formatCurrency(Number(it.vendor_unit_price) * Number(it.quantity))}
                      </p>
                    )}
                    {it.special_instructions && (
                      <p className="mt-1 text-xs text-amber-700">Note: {it.special_instructions}</p>
                    )}
                    {Number(it.refunded_amount ?? 0) > 0 && (
                      <p className="mt-1 text-xs text-neutral-400">Refunded {formatCurrency(it.refunded_amount ?? 0)}</p>
                    )}
                  </div>
                  <span className="text-sm font-semibold">{formatCurrency(it.line_total)}</span>
                </div>
              ))}
            </div>
          </div>

          <div className="rounded-xl bg-ink-50 p-3">
            <div className="flex justify-between text-sm"><span className="text-neutral-500">Subtotal</span><span>{formatCurrency(order.subtotal ?? 0)}</span></div>
            {Number(order.discount_amount ?? 0) > 0 && (
              <div className="flex justify-between text-sm"><span className="text-neutral-500">Discount</span><span className="text-emerald-600">−{formatCurrency(order.discount_amount ?? 0)}</span></div>
            )}
            {Number(order.delivery_fee ?? 0) > 0 && (
              <div className="flex justify-between text-sm"><span className="text-neutral-500">Delivery</span><span>{formatCurrency(order.delivery_fee ?? 0)}</span></div>
            )}
            {Number(order.tax_amount ?? 0) > 0 && (
              <div className="flex justify-between text-sm"><span className="text-neutral-500">Tax (incl.)</span><span>{formatCurrency(order.tax_amount ?? 0)}</span></div>
            )}
            <div className="mt-2 flex justify-between border-t border-ink-200 pt-2 text-sm font-bold text-neutral-900">
              <span>Total</span><span>{formatCurrency(order.total_amount)}</span>
            </div>
          </div>

          <PartnerPanel order={order} />

          {isManualDispatchOrder(order) && (
            <div>
              <div className="mb-2 flex items-center justify-between">
                <p className="text-xs font-semibold uppercase tracking-wide text-neutral-400">Delivery partner</p>
                {order.delivery_partner_id == null && (
                  <Button
                    size="sm"
                    variant={pendingOffer(order) ? 'secondary' : 'primary'}
                    disabled={mutation.isPending}
                    onClick={onAssign}
                  >
                    {pendingOffer(order) ? 'Change partner' : 'Assign delivery partner'}
                  </Button>
                )}
              </div>
              {order.delivery_partner_id == null ? (
                pendingOffer(order) ? (
                  <div className="flex items-start gap-2 rounded-xl bg-brand-50 px-3 py-2.5 text-sm text-brand-800">
                    <Truck className="mt-0.5 h-4 w-4 shrink-0" />
                    <div>
                      <p className="font-medium">Request sent — awaiting partner acceptance</p>
                      <p className="text-xs text-brand-600">
                        Requested {timeFromNow(pendingOffer(order)?.created_at ?? order.created_at)}. The order is
                        only assigned once they accept.
                      </p>
                    </div>
                  </div>
                ) : (
                  <p className="text-sm text-neutral-500">
                    Pick a nearby {order.order_type === 'grocery' ? 'grocery' : 'food'} partner to deliver this order.
                  </p>
                )
              ) : null}
            </div>
          )}

          {order.status.toUpperCase() === 'CANCELLED' && (
            <div className="flex items-start gap-2 rounded-xl bg-red-50 px-3 py-2.5 text-sm text-red-800">
              <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
              <div>
                <p className="font-medium">Cancelled by {cancelledByLabel(order.cancelled_by_type)}</p>
                {order.cancel_reason && <p className="text-xs text-red-700">{order.cancel_reason}</p>}
                {order.refund_status && <p className="text-xs text-red-700">Refund {order.refund_status}</p>}
              </div>
            </div>
          )}

          {(next.length > 0 || canCancel(order)) && (
            <div>
              <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">Update status</p>
              {isPartnerHeld(order) && next.length > 0 && (
                <p className="mb-2 text-xs text-neutral-500">
                  The partner is assigned. Keep updating your progress so they know when to collect.
                </p>
              )}
              <div className="flex flex-wrap gap-2">
                {next.map((s) => (
                  <Button key={s} size="sm" disabled={mutation.isPending} onClick={() => mutation.mutate({ status: s })}>
                    {actionLabel(s, order.order_type)}
                  </Button>
                ))}
                {canCancel(order) && (
                  <Button size="sm" variant="danger" disabled={mutation.isPending} onClick={() => setConfirmCancel(true)}>
                    {isNewOrder(order) ? 'Reject order' : 'Cancel order'}
                  </Button>
                )}
              </div>
            </div>
          )}

          {confirmCancel && (
            <CancelOrderDialog
              order={order}
              pending={mutation.isPending}
              onClose={() => setConfirmCancel(false)}
              onConfirm={(reason, reasonCode) => mutation.mutate({ status: 'cancelled', reason, reasonCode })}
            />
          )}

          {!!order.status_history?.length && (
            <div>
              <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">History</p>
              <div className="space-y-2">
                {order.status_history.map((h) => (
                  <div key={h.id} className="flex items-start gap-2 text-sm">
                    <ChevronRight className="mt-0.5 h-3.5 w-3.5 shrink-0 text-neutral-300" />
                    <div>
                      <p className="font-medium capitalize text-neutral-800">{h.status.toLowerCase().replace(/_/g, ' ')}</p>
                      <p className="text-xs text-neutral-400">
                        {formatDateTime(h.changed_at ?? h.created_at ?? order.created_at)}
                        {h.notes ? ` · ${h.notes}` : ''}
                      </p>
                    </div>
                  </div>
                ))}
              </div>
            </div>
          )}
        </div>
      </div>
    </div>
  );
}

function QuickAction({ order, onStale }: { order: VendorOrder; onStale: () => void }) {
  const action = actionsFor(order)[0];
  const mutation = useOrderStatusMutation(order, undefined, onStale);

  if (!action) return null;

  return (
    <Button
      size="sm"
      variant={action === 'ready' ? 'primary' : 'secondary'}
      disabled={mutation.isPending}
      onClick={(e) => {
        e.stopPropagation();
        mutation.mutate({ status: action });
      }}
    >
      {mutation.isPending ? 'Updating…' : actionLabel(action, order.order_type)}
    </Button>
  );
}

export function OrdersPage() {
  const [tab, setTab] = useState('active');
  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<VendorOrder | null>(null);
  const [assignFor, setAssignFor] = useState<VendorOrder | null>(null);

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['vendor-orders', tab, page, search],
    queryFn: () => ordersApi.list({ page, search: search || null, status: tab === 'active' ? null : tab }),
    // Live-ish fallback while Reverb is not wired to the dashboards: poll only
    // while the tab is visible and refresh immediately on refocus. A status
    // change made by a partner/customer/admin shows without a manual reload.
    refetchInterval: 15000,
    refetchOnWindowFocus: true,
  });

  const viewOrder = (id: number) => {
    void ordersApi
      .get(id)
      .then(setSelected)
      .catch((err) => toast(err instanceof Error ? err.message : 'Failed to load order', 'error'));
  };

  // List snapshot the open drawer was last re-fetched against, so an order
  // missing from the list is looked up once per list refresh, not in a loop.
  const drawerReconciledWith = useRef<unknown>(null);

  // Keep an open drawer in sync with the list cache so a status change made
  // elsewhere (partner/admin, or this session's optimistic patch) is reflected
  // without closing and reopening the drawer.
  useEffect(() => {
    if (!selected) return;
    const fresh = data?.data.find((o) => o.id === selected.id);
    if (!fresh) {
      // An order cancelled (or delivered) elsewhere drops out of the active
      // list. Re-fetch it so the drawer shows the cancelled state and refund
      // panel instead of stale preparation buttons.
      const terminal = ['CANCELLED', 'DELIVERED'].includes(selected.status.toUpperCase());
      if (data && tab === 'active' && !terminal && drawerReconciledWith.current !== data) {
        drawerReconciledWith.current = data;
        const openId = selected.id;
        void ordersApi
          .get(openId)
          .then((order) => setSelected((prev) => (prev && prev.id === openId ? order : prev)))
          .catch(() => undefined);
      }
      return;
    }
    const changed =
      fresh.status !== selected.status ||
      fresh.ready_at !== selected.ready_at ||
      fresh.delivery_partner_id !== selected.delivery_partner_id ||
      (fresh.vendor_actions ?? []).join() !== (selected.vendor_actions ?? []).join();
    if (changed) {
      // The list rows carry a trimmed item payload, so keep the drawer's
      // detailed relations and take the fresh state fields only.
      setSelected((prev) =>
        prev && prev.id === fresh.id
          ? {
              ...prev,
              status: fresh.status,
              vendor_actions: fresh.vendor_actions,
              delivery_partner_id: fresh.delivery_partner_id,
              delivery_partner: fresh.delivery_partner ?? prev.delivery_partner,
              preparing_at: fresh.preparing_at,
              picking_at: fresh.picking_at,
              packing_at: fresh.packing_at,
              packed_at: fresh.packed_at,
              ready_at: fresh.ready_at,
              cancel_reason: fresh.cancel_reason,
              cancelled_by_type: fresh.cancelled_by_type,
            }
          : prev,
      );
    }
  }, [data, selected, tab]);

  // Deep link from the cancellation alert (`/orders?order=123`).
  const [searchParams, setSearchParams] = useSearchParams();
  const linkedOrderId = Number(searchParams.get('order'));
  useEffect(() => {
    if (!linkedOrderId) return;
    viewOrder(linkedOrderId);
    setSearchParams(
      (params) => {
        params.delete('order');
        return params;
      },
      { replace: true },
    );
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [linkedOrderId]);

  const reloadSelected = () => {
    if (!selected) return;
    void ordersApi
      .get(selected.id)
      .then(setSelected)
      .catch((err) => toast(err instanceof Error ? err.message : 'Failed to load order', 'error'));
  };

  return (
    <>
      <PageHeader title="Orders" description="Accept, prepare and track incoming orders" />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="flex rounded-xl border border-ink-100 bg-white p-1">
          {statusTabs.map((t) => (
            <button
              key={t}
              onClick={() => {
                setTab(t);
                setPage(1);
              }}
              className={`rounded-lg px-4 py-1.5 text-sm font-medium capitalize transition-colors ${
                tab === t ? 'bg-brand-600 text-white' : 'text-neutral-600 hover:bg-ink-50'
              }`}
            >
              {t}
            </button>
          ))}
        </div>
        <div className="relative ml-auto w-64">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <Input
            placeholder="Search order or customer…"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                setSearch(query.trim());
                setPage(1);
              }
            }}
            className="pl-9"
          />
        </div>
      </div>

      <Card className="overflow-x-auto px-0 py-0">
        {isLoading ? (
          <Skeleton className="p-6" />
        ) : isError || !data ? (
          <ErrorState onRetry={() => void refetch()} />
        ) : (
          <>
            <Table>
              <THead>
<THeadRow>
                    <THeadCell>Order</THeadCell>
                    <THeadCell>Customer</THeadCell>
                    <THeadCell>Items</THeadCell>
                    <THeadCell>Status</THeadCell>
                    <THeadCell className="text-right">Total</THeadCell>
                    <THeadCell className="text-right">Action</THeadCell>
                  </THeadRow>
              </THead>
              <TBody>
                {data.data.map((o) => (
                  <TRow key={o.id} clickable onClick={() => viewOrder(o.id)}>
                    <TCell>
                      <p className="font-medium text-neutral-900">{o.order_number}</p>
                      <p className="text-xs text-neutral-400">{timeFromNow(o.created_at)}</p>
                    </TCell>
                    <TCell className="text-sm">{o.user?.name ?? '—'}</TCell>
                    <TCell style={{ whiteSpace: 'normal' }} className="align-top">
                      <OrderItemsSummary order={o} />
                      <FoodIndicatorChips order={o} />
                    </TCell>
                    <TCell>
                      <StatusBadge status={o.status.toLowerCase()} />
                      {o.delivery_partner_id != null && (
                        <p className="mt-1 flex items-center gap-1 text-[11px] text-neutral-500">
                          <Truck className="h-3 w-3 shrink-0" />
                          <span className="truncate">{o.delivery_partner?.user?.name ?? 'Partner assigned'}</span>
                        </p>
                      )}
                      {isPartnerHeld(o) && preparationStage(o) !== 'READY' && (
                        <p className="mt-0.5 text-[11px] text-amber-700">
                          Still {preparationStage(o).toLowerCase().replace(/_/g, ' ')}
                        </p>
                      )}
                      {o.status.toUpperCase() === 'CANCELLED' && (
                        <p className="mt-1 max-w-[180px] truncate text-[11px] text-red-600" title={o.cancel_reason ?? undefined}>
                          By {cancelledByLabel(o.cancelled_by_type)}
                          {o.cancel_reason ? ` · ${o.cancel_reason}` : ''}
                        </p>
                      )}
                      <ScheduledSlotNotice order={o} className="mt-1" />
                    </TCell>
                    <TCell className="text-right font-medium">{formatCurrency(o.total_amount)}</TCell>
                    <TCell className="text-right">
                      <QuickAction order={o} onStale={() => void refetch()} />
                      {isManualDispatchOrder(o) && o.delivery_partner_id == null && (
                        <Button
                          size="sm"
                          variant={pendingOffer(o) ? 'secondary' : 'outline'}
                          className="ml-2"
                          onClick={(e) => {
                            e.stopPropagation();
                            setAssignFor({ ...o });
                          }}
                        >
                          {pendingOffer(o) ? 'Change partner' : 'Assign partner'}
                        </Button>
                      )}
                      <div className="mt-2 flex justify-end">
                        <PrintBillButtons orderId={o.id} compact />
                      </div>
                    </TCell>
                  </TRow>
                ))}
              </TBody>
            </Table>
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </>
        )}
      </Card>

      {selected && (
        <OrderDrawer
          order={selected}
          onClose={() => setSelected(null)}
          onAssign={() => setAssignFor(selected)}
          onRefresh={reloadSelected}
        />
      )}
      {assignFor && (
        <AssignPartnerModal
          order={assignFor}
          onClose={() => setAssignFor(null)}
          onAssigned={reloadSelected}
        />
      )}
    </>
  );
}