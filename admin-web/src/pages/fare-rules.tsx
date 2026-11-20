import { Fragment, useEffect, useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Copy, Eye, Pencil, Plus, Power, Search, Trash2 } from 'lucide-react';
import { fareRulesApi, settingsApi, zonesApi } from '@/repositories/admin';
import { ApiError } from '@/lib/api';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Input, Select } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Modal } from '@/components/ui/modal';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { StatusBadge } from '@/components/ui/status';
import { toast } from '@/components/ui/toast';
import { cn, formatCurrency } from '@/lib/utils';
import type { AdminFareRule, AdminVehicleType, AdminZone } from '@/typings/models';

type FareRuleDraft = {
  vehicle_type_id: string;
  zone_id: string;
  city: string;
  base_fare: string;
  per_km: string;
  per_minute: string;
  minimum_fare: string;
  booking_fee: string;
  platform_fee: string;
  tax_rate: string;
  waiting_fee_per_minute: string;
  cancellation_fee: string;
  driver_commission_percent: string;
  is_active: boolean;
};

const money = (v?: string | number | null): string => formatCurrency(Number(v ?? 0));
const num = (v?: string | number | null): string => {
  const n = Number(v ?? 0);
  return Number.isInteger(n) ? String(n) : n.toFixed(2);
};

function emptyDraft(vehicleTypes: AdminVehicleType[]): FareRuleDraft {
  const fallback = vehicleTypes.find((vt) => vt.is_active) ?? vehicleTypes[0];
  return {
    vehicle_type_id: fallback ? String(fallback.id) : '',
    zone_id: '',
    city: '',
    base_fare: '',
    per_km: '',
    per_minute: '',
    minimum_fare: '',
    booking_fee: '',
    platform_fee: '',
    tax_rate: '',
    waiting_fee_per_minute: '',
    cancellation_fee: '',
    driver_commission_percent: '',
    is_active: true,
  };
}

function draftFromRule(rule: AdminFareRule): FareRuleDraft {
  return {
    vehicle_type_id: String(rule.vehicle_type_id),
    zone_id: rule.zone ? String(rule.zone.id) : (rule.zone_id ?? ''),
    city: rule.city ?? '',
    base_fare: rule.base_fare ?? '',
    per_km: rule.per_km ?? '',
    per_minute: rule.per_minute ?? '',
    minimum_fare: rule.minimum_fare ?? '',
    booking_fee: rule.booking_fee ?? '',
    platform_fee: rule.platform_fee ?? '',
    tax_rate: rule.tax_rate ?? '',
    waiting_fee_per_minute: rule.waiting_fee_per_minute ?? rule.waiting_charge_per_min ?? '',
    cancellation_fee: rule.cancellation_fee ?? '',
    driver_commission_percent: ownCommission(rule) != null ? String(ownCommission(rule)) : '',
    is_active: Boolean(rule.is_active),
  };
}

export const GLOBAL_ZONE_LABEL = 'All zones (global)';

/** First field error from a 422, else the API message. */
function errorMessage(err: unknown, fallback: string): string {
  if (err instanceof ApiError && err.errors) return Object.values(err.errors).flat()[0] ?? err.message;
  return err instanceof Error ? err.message : fallback;
}

/** The rule's own zone commission %, or null when the global ride commission applies. */
export function ownCommission(rule: AdminFareRule): number | null {
  if (rule.commission_percent != null) return Number(rule.commission_percent);
  if (rule.commission_override_applies && rule.driver_commission_percent != null) return Number(rule.driver_commission_percent);
  return null;
}

/** The commission that actually applies to rides under this rule: "12%" or "Global (20%)". */
export function commissionLabel(rule: AdminFareRule, globalPercent: number | null): string {
  const own = ownCommission(rule);
  if (own != null) return `${num(own)}%`;
  const global = rule.global_commission_percent ?? globalPercent;
  return global != null ? `Global (${num(global)}%)` : 'Global setting';
}

/** Commission and driver share of a fare at a commission %, rounded to paise. */
export function commissionSplit(fare: number, percent: number): { commission: number; driver: number } {
  const commission = Math.round(fare * percent) / 100;
  return { commission, driver: Math.round((fare - commission) * 100) / 100 };
}

export function zoneLabel(rule: AdminFareRule): string {
  if (rule.is_global ?? !rule.zone_id) return GLOBAL_ZONE_LABEL;
  return rule.zone_name ?? rule.zone?.name ?? `Zone ${rule.zone_id}`;
}

/** The zone filter value a rule matches: "global" or the zone key. */
function zoneKey(rule: AdminFareRule): string {
  if (rule.is_global ?? !rule.zone_id) return 'global';
  return rule.zone ? String(rule.zone.id) : String(rule.zone_id);
}

/** Rules grouped by zone: the global rules first, then zones by name, vehicles by name inside. */
export function groupRulesByZone(rules: AdminFareRule[]): { key: string; label: string; rules: AdminFareRule[] }[] {
  const groups = new Map<string, { key: string; label: string; rules: AdminFareRule[] }>();
  for (const rule of rules) {
    const key = zoneKey(rule);
    const group = groups.get(key) ?? { key, label: zoneLabel(rule), rules: [] };
    group.rules.push(rule);
    groups.set(key, group);
  }
  const byVehicle = (a: AdminFareRule, b: AdminFareRule) =>
    (a.vehicle_type?.name ?? '').localeCompare(b.vehicle_type?.name ?? '') || Number(b.is_active) - Number(a.is_active);
  return [...groups.values()]
    .map((g) => ({ ...g, rules: [...g.rules].sort(byVehicle) }))
    .sort((a, b) => (a.key === 'global' ? -1 : b.key === 'global' ? 1 : a.label.localeCompare(b.label)));
}

function requiredBody(draft: FareRuleDraft): Record<string, unknown> {
  return {
    vehicle_type_id: Number(draft.vehicle_type_id),
    base_fare: draft.base_fare,
    per_km: draft.per_km,
    per_minute: draft.per_minute,
    minimum_fare: draft.minimum_fare,
  };
}

function optionalBody(draft: FareRuleDraft): Record<string, unknown> {
  const body: Record<string, unknown> = {};
  // Blank is the global rule for all zones; otherwise the zone id.
  const zone = draft.zone_id.trim();
  body.zone_id = zone === '' ? null : /^\d+$/.test(zone) ? Number(zone) : zone;
  if (draft.city.trim()) body.city = draft.city.trim();
  const optionalKeys = [
    'booking_fee',
    'platform_fee',
    'tax_rate',
    'waiting_fee_per_minute',
    'cancellation_fee',
  ] as const;
  for (const key of optionalKeys) {
    if (draft[key].trim() !== '') body[key] = draft[key];
  }
  // A blank commission is sent as null so a zone rule can drop its override
  // and fall back to the global ride commission setting. The global rule
  // always uses that setting, so it never carries its own commission.
  body.commission_percent = zone !== '' && draft.driver_commission_percent.trim() !== '' ? Number(draft.driver_commission_percent) : null;
  return body;
}

function payloadFromDraft(draft: FareRuleDraft): Record<string, unknown> {
  return {
    ...requiredBody(draft),
    ...optionalBody(draft),
    is_active: draft.is_active,
  };
}

function isRuleComplete(draft: FareRuleDraft): boolean {
  const required = ['base_fare', 'per_km', 'per_minute', 'minimum_fare'] as const;
  return (
    draft.vehicle_type_id !== '' &&
    required.every((k) => {
      const value = draft[k];
      return value.trim() !== '' && !Number.isNaN(Number(value));
    })
  );
}

function PreviewPanel({ draft }: { draft: FareRuleDraft }) {
  const [distance, setDistance] = useState('4.31');
  const [duration, setDuration] = useState('9');

  const body = useMemo<Record<string, unknown> | null>(() => {
    const d = Number(distance);
    const m = Number(duration);
    if (!isRuleComplete(draft) || !(d > 0) || !(m >= 1)) return null;
    return {
      ...requiredBody(draft),
      ...optionalBody(draft),
      distance_km: d,
      duration_min: m,
    };
  }, [draft, distance, duration]);

  const { data, isLoading, isError } = useQuery({
    queryKey: ['fare-preview', body],
    queryFn: () => fareRulesApi.preview(body!),
    enabled: body !== null,
  });

  const sym = (value?: string | null): string => (value === 'USD' ? '$' : '₹');
  const currency = data?.currency ?? 'INR';

  const rows = data
    ? [
        { label: 'Base fare', value: data.base_fare },
        { label: 'Distance', value: data.distance_charge },
        { label: 'Time', value: data.time_charge },
        { label: 'Booking fee', value: data.booking_fee },
        { label: 'Platform fee', value: data.platform_fee },
        { label: 'Tax', value: data.tax_amount },
        { label: 'Subtotal', value: data.subtotal, bold: true },
      ]
    : [];

  return (
    <div className="rounded-xl border border-ink-100 bg-neutral-50 p-4">
      <p className="mb-3 text-sm font-semibold text-neutral-900">Fare Preview</p>
      <div className="mb-3 grid grid-cols-2 gap-3">
        <div>
          <label className="mb-1 block text-xs font-medium text-neutral-600">Distance (km)</label>
          <Input type="number" min="0" step="0.1" value={distance} onChange={(e) => setDistance(e.target.value)} />
        </div>
        <div>
          <label className="mb-1 block text-xs font-medium text-neutral-600">Duration (min)</label>
          <Input type="number" min="1" step="1" value={duration} onChange={(e) => setDuration(e.target.value)} />
        </div>
      </div>

      {body === null ? (
        <p className="text-xs text-neutral-400">Fill the required fare fields to preview the estimate.</p>
      ) : isLoading ? (
        <p className="text-xs text-neutral-400">Calculating…</p>
      ) : isError ? (
        <p className="text-xs text-red-600">Preview failed. Check the field values.</p>
      ) : data ? (
        <div className="space-y-1.5">
          {rows.map((row) => (
            <div key={row.label} className="flex items-center justify-between text-sm">
              <span className={cn('text-neutral-500', row.bold && 'font-medium text-neutral-700')}>{row.label}</span>
              <span className={cn('tabular-nums', row.bold ? 'font-bold text-neutral-900' : 'text-neutral-800')}>
                {sym(currency)}
                {Number(row.value).toFixed(2)}
              </span>
            </div>
          ))}
          <div className="mt-2 flex items-center justify-between border-t border-ink-100 pt-2 text-sm">
            <span className="font-semibold text-neutral-900">Estimated fare</span>
            <span className="font-bold tabular-nums text-brand-700">
              {sym(currency)}
              {Number(data.estimated_fare).toFixed(2)}
            </span>
          </div>
        </div>
      ) : null}
    </div>
  );
}

/** Zone dropdown: "All zones (global)" plus every real zone (and a legacy key still on the rule). */
function ZoneSelect({
  id,
  value,
  onChange,
  zones,
  legacy,
  includeGlobal = true,
  placeholder,
}: {
  id: string;
  value: string;
  onChange: (value: string) => void;
  zones: AdminZone[];
  legacy?: { value: string; label: string } | null;
  includeGlobal?: boolean;
  placeholder?: string;
}) {
  return (
    <Select id={id} value={value} onChange={(e) => onChange(e.target.value)}>
      {placeholder && <option value="">{placeholder}</option>}
      {includeGlobal && <option value="">{GLOBAL_ZONE_LABEL}</option>}
      {zones.map((z) => (
        <option key={z.id} value={String(z.id)}>
          {z.name}
          {z.is_active === false ? ' (inactive)' : ''}
        </option>
      ))}
      {legacy && <option value={legacy.value}>{legacy.label}</option>}
    </Select>
  );
}

/** "On a ₹200 fare: commission ₹24, driver ₹176" for the commission that will apply. */
export function commissionPreview(percent: number | null, fare = 200): string | null {
  if (percent == null || Number.isNaN(percent) || percent < 0 || percent > 100) return null;
  const { commission, driver } = commissionSplit(fare, percent);
  const rupees = (v: number) => `₹${v.toLocaleString('en-IN', { maximumFractionDigits: 2 })}`;
  return `On a ${rupees(fare)} fare: commission ${rupees(commission)}, driver ${rupees(driver)}`;
}

function FareRuleFormModal({
  open,
  onOpenChange,
  editing,
  vehicleTypes,
  zones,
  globalCommission,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  editing: AdminFareRule | null;
  vehicleTypes: AdminVehicleType[];
  zones: AdminZone[];
  globalCommission: number | null;
}) {
  const qc = useQueryClient();
  const [draft, setDraft] = useState<FareRuleDraft>(() =>
    editing ? draftFromRule(editing) : emptyDraft(vehicleTypes)
  );

  useEffect(() => {
    setDraft(editing ? draftFromRule(editing) : emptyDraft(vehicleTypes));
  }, [editing, vehicleTypes]);

  const saveMutation = useMutation({
    mutationFn: async (body: Record<string, unknown>) => {
      if (editing) return fareRulesApi.update(editing.id, body);
      return fareRulesApi.create(body);
    },
    onSuccess: () => {
      toast(editing ? 'Fare rule updated' : 'Fare rule created');
      void qc.invalidateQueries({ queryKey: ['admin-fare-rules'] });
      onOpenChange(false);
    },
    onError: (err) => toast(errorMessage(err, 'Save failed'), 'error'),
  });

  const set = <K extends keyof FareRuleDraft>(key: K, value: FareRuleDraft[K]) =>
    setDraft((d) => ({ ...d, [key]: value }));

  const isZoneRule = draft.zone_id.trim() !== '';
  const commissionValue = draft.driver_commission_percent.trim();
  const commissionInvalid =
    isZoneRule &&
    commissionValue !== '' &&
    (Number.isNaN(Number(commissionValue)) || Number(commissionValue) < 0 || Number(commissionValue) > 100);
  const appliedCommission = isZoneRule && commissionValue !== '' && !commissionInvalid ? Number(commissionValue) : globalCommission;
  const canSave = isRuleComplete(draft) && !commissionInvalid;
  const globalText = globalCommission != null ? `${num(globalCommission)}%` : 'the global setting';
  // A rule saved before zones were linked may still hold a key that matches no zone.
  const legacyZone =
    editing && editing.zone_id && !editing.zone && !zones.some((z) => String(z.id) === String(editing.zone_id))
      ? { value: String(editing.zone_id), label: zoneLabel(editing) }
      : null;
  const preview = commissionPreview(appliedCommission);

  return (
    <Modal
      open={open}
      onOpenChange={onOpenChange}
      wide
      title={editing ? `Edit fare rule · ${editing.vehicle_type?.name ?? `#${editing.id}`}` : 'New fare rule'}
      description={editing ? 'Adjust pricing, commission or status. Changes apply immediately.' : 'Pricing used by the ride fare engine.'}
    >
      <div className="grid gap-6 lg:grid-cols-[1fr_260px]">
        <div className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-2">
            <div>
              <label className="mb-1.5 block text-sm font-medium text-neutral-700">Vehicle type</label>
              <Select value={draft.vehicle_type_id} disabled={!!editing} onChange={(e) => set('vehicle_type_id', e.target.value)}>
                {vehicleTypes.map((vt) => (
                  <option key={vt.id} value={String(vt.id)}>
                    {vt.name}
                  </option>
                ))}
              </Select>
            </div>
            <div>
              <label className="mb-1.5 block text-sm font-medium text-neutral-700">Status</label>
              <label className={cn(
                'flex cursor-pointer items-center justify-between gap-3 rounded-xl border p-2.5',
                draft.is_active ? 'border-emerald-400 bg-emerald-50' : 'border-ink-100'
              )}>
                <span className="text-sm font-medium text-neutral-800">{draft.is_active ? 'Active' : 'Inactive'}</span>
                <input type="checkbox" checked={draft.is_active} onChange={(e) => set('is_active', e.target.checked)} />
              </label>
            </div>
          </div>

          <div className="grid grid-cols-2 gap-4 sm:grid-cols-3">
            <NumberField label="Base fare" value={draft.base_fare} onChange={(v) => set('base_fare', v)} required />
            <NumberField label="Per KM" value={draft.per_km} onChange={(v) => set('per_km', v)} required />
            <NumberField label="Per minute" value={draft.per_minute} onChange={(v) => set('per_minute', v)} required />
            <NumberField label="Minimum fare" value={draft.minimum_fare} onChange={(v) => set('minimum_fare', v)} required />
            <NumberField label="Booking fee" value={draft.booking_fee} onChange={(v) => set('booking_fee', v)} />
            <NumberField label="Platform fee" value={draft.platform_fee} onChange={(v) => set('platform_fee', v)} />
            <NumberField label="Tax rate (%)" value={draft.tax_rate} onChange={(v) => set('tax_rate', v)} />
            <NumberField
              label="Waiting fee / min"
              value={draft.waiting_fee_per_minute}
              onChange={(v) => set('waiting_fee_per_minute', v)}
            />
            <NumberField label="Cancellation fee" value={draft.cancellation_fee} onChange={(v) => set('cancellation_fee', v)} />
          </div>

          <div className="grid gap-4 sm:grid-cols-2">
            <div>
              <label htmlFor="fare-rule-zone" className="mb-1.5 block text-sm font-medium text-neutral-700">
                Zone
              </label>
              <ZoneSelect
                id="fare-rule-zone"
                value={draft.zone_id}
                zones={zones}
                legacy={legacyZone}
                onChange={(v) => {
                  set('zone_id', v);
                  if (v === '') set('driver_commission_percent', '');
                }}
              />
              <p className="mt-1 text-[10px] text-neutral-400">
                {isZoneRule ? 'Rides picked up in this zone use this rule.' : 'Used for rides in zones without their own rule.'}
              </p>
            </div>
            <div>
              <label htmlFor="fare-rule-commission" className="mb-1.5 block text-sm font-medium text-neutral-700">
                Commission (%)
              </label>
              <Input
                id="fare-rule-commission"
                type="number"
                min="0"
                max="100"
                step="0.01"
                disabled={!isZoneRule}
                placeholder={globalCommission != null ? `Global (${num(globalCommission)}%)` : 'Global setting'}
                value={draft.driver_commission_percent}
                aria-invalid={commissionInvalid || undefined}
                onChange={(e) => set('driver_commission_percent', e.target.value)}
              />
              <p className="mt-1 text-[10px] text-neutral-400">
                {isZoneRule
                  ? `Our commission on the fare in this zone; driver earns the rest. Leave blank to use the global ${globalText}.`
                  : `The global rule always uses the ride commission setting (${globalText}). Pick a zone to set its own.`}
              </p>
              {commissionInvalid ? (
                <p role="alert" className="mt-1 text-xs text-red-600">
                  Commission must be between 0 and 100.
                </p>
              ) : (
                preview && (
                  <p data-testid="commission-preview" className="mt-1 text-xs font-medium text-neutral-700">
                    {preview}
                  </p>
                )
              )}
            </div>
            <div>
              <label className="mb-1.5 block text-sm font-medium text-neutral-700">City (optional)</label>
              <Input placeholder="Defaults to the zone's city" value={draft.city} onChange={(e) => set('city', e.target.value)} />
            </div>
          </div>
        </div>

        <PreviewPanel draft={draft} />
      </div>

      <div className="mt-6 flex justify-end gap-2 border-t border-ink-100 pt-4">
        <Button variant="ghost" size="sm" onClick={() => onOpenChange(false)}>
          Cancel
        </Button>
        <Button size="sm" disabled={!canSave || saveMutation.isPending} onClick={() => saveMutation.mutate(payloadFromDraft(draft))}>
          {saveMutation.isPending ? 'Saving…' : editing ? 'Save changes' : 'Create rule'}
        </Button>
      </div>
    </Modal>
  );
}

function NumberField({
  label,
  value,
  onChange,
  required,
  hint,
}: {
  label: string;
  value: string;
  onChange: (v: string) => void;
  required?: boolean;
  hint?: string;
}) {
  return (
    <div>
      <label className="mb-1.5 block text-sm font-medium text-neutral-700">
        {label}
        {required && <span className="text-red-500"> *</span>}
      </label>
      <Input type="number" min="0" step="0.01" value={value} onChange={(e) => onChange(e.target.value)} />
      {hint && <p className="mt-1 text-[10px] text-neutral-400">{hint}</p>}
    </div>
  );
}

function FareRuleViewModal({
  rule,
  open,
  onOpenChange,
  globalCommission,
}: {
  rule: AdminFareRule | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  globalCommission: number | null;
}) {
  if (!rule) return null;

  const fields: { label: string; value: ReactNode }[] = [
    {
      label: 'Vehicle',
      value: rule.vehicle_type?.name ?? `#${rule.vehicle_type_id}`,
    },
    { label: 'Zone', value: zoneLabel(rule) },
    { label: 'City', value: rule.city || '—' },
    { label: 'Base fare', value: money(rule.base_fare) },
    { label: 'Per KM', value: money(rule.per_km) },
    { label: 'Per minute', value: money(rule.per_minute) },
    { label: 'Minimum fare', value: money(rule.minimum_fare) },
    { label: 'Booking fee', value: money(rule.booking_fee ?? 0) },
    { label: 'Platform fee', value: money(rule.platform_fee ?? 0) },
    { label: 'Tax rate', value: `${num(rule.tax_rate) ?? 0}%` },
    {
      label: 'Waiting fee / min',
      value: money(rule.waiting_fee_per_minute ?? rule.waiting_charge_per_min ?? 0),
    },
    { label: 'Cancellation fee', value: money(rule.cancellation_fee ?? 0) },
    { label: 'Commission', value: commissionLabel(rule, globalCommission) },
    {
      label: 'Status',
      value: <StatusBadge status={rule.is_active ? 'active' : 'inactive'} />,
    },
  ];

  return (
    <Modal open={open} onOpenChange={onOpenChange} title={`Fare rule · ${rule.vehicle_type?.name ?? `#${rule.id}`}`} description="Read-only view of the active configuration.">
      <div className="space-y-2.5">
        {fields.map((f) => (
          <div key={f.label} className="flex items-center justify-between gap-4 border-b border-ink-50 pb-2 text-sm last:border-0">
            <span className="text-neutral-500">{f.label}</span>
            <span className="font-medium text-neutral-900">{f.value}</span>
          </div>
        ))}
      </div>
      <div className="mt-5 flex justify-end">
        <Button size="sm" variant="ghost" onClick={() => onOpenChange(false)}>
          Close
        </Button>
      </div>
    </Modal>
  );
}

/**
 * "Set up zone pricing": copy the global rules (or another zone's) into a
 * zone in one go, with our commission for that zone.
 */
function SetupZonePricingModal({
  open,
  onOpenChange,
  zones,
  vehicleTypes,
  rules,
  globalCommission,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  zones: AdminZone[];
  vehicleTypes: AdminVehicleType[];
  rules: AdminFareRule[];
  globalCommission: number | null;
}) {
  const qc = useQueryClient();
  const [zoneId, setZoneId] = useState('');
  const [source, setSource] = useState('global');
  const [selected, setSelected] = useState<number[]>(() => vehicleTypes.map((vt) => vt.id));
  const [commission, setCommission] = useState('');
  const [overwrite, setOverwrite] = useState(false);

  useEffect(() => {
    if (open) setSelected(vehicleTypes.map((vt) => vt.id));
  }, [open, vehicleTypes]);

  // A zone cannot copy from itself: fall back to the global rules.
  useEffect(() => {
    if (source !== 'global' && source === zoneId) setSource('global');
  }, [source, zoneId]);

  // Zones that have active rules of their own can be copied from too.
  const sourceZones = useMemo(() => {
    const ids = new Set(rules.filter((r) => r.is_active && r.zone).map((r) => r.zone!.id));
    return zones.filter((z) => ids.has(z.id) && String(z.id) !== zoneId);
  }, [rules, zones, zoneId]);

  const existingInZone = rules.filter((r) => r.is_active && r.zone && String(r.zone.id) === zoneId).length;
  const commissionValue = commission.trim();
  const commissionInvalid =
    commissionValue !== '' && (Number.isNaN(Number(commissionValue)) || Number(commissionValue) < 0 || Number(commissionValue) > 100);
  const preview = commissionPreview(commissionValue !== '' && !commissionInvalid ? Number(commissionValue) : globalCommission);
  const allSelected = selected.length === vehicleTypes.length;
  const canSubmit = zoneId !== '' && selected.length > 0 && !commissionInvalid;

  const copyMutation = useMutation({
    mutationFn: () =>
      fareRulesApi.copyToZone({
        zone_id: Number(zoneId),
        source_zone_id: source === 'global' ? null : Number(source),
        ...(allSelected ? {} : { vehicle_type_ids: selected }),
        overwrite,
        commission_percent: commissionValue === '' ? null : Number(commissionValue),
      }),
    onSuccess: (payload) => {
      const zoneName = payload.data?.zone?.name ?? 'zone';
      toast(`Zone pricing for ${zoneName}: ${payload.message || 'done'}`);
      void qc.invalidateQueries({ queryKey: ['admin-fare-rules'] });
      onOpenChange(false);
    },
    onError: (err) => toast(errorMessage(err, 'Could not set up zone pricing'), 'error'),
  });

  const toggleVehicle = (id: number, checked: boolean) =>
    setSelected((cur) => (checked ? [...new Set([...cur, id])] : cur.filter((v) => v !== id)));

  return (
    <Modal
      open={open}
      onOpenChange={onOpenChange}
      wide
      title="Set up zone pricing"
      description="Copy fare rules into a zone in one go and set our commission for rides there."
    >
      <div className="space-y-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <div>
            <label htmlFor="setup-zone" className="mb-1.5 block text-sm font-medium text-neutral-700">
              Zone
            </label>
            <ZoneSelect
              id="setup-zone"
              value={zoneId}
              onChange={setZoneId}
              zones={zones}
              includeGlobal={false}
              placeholder="Select a zone"
            />
            {existingInZone > 0 && (
              <p className="mt-1 text-[10px] text-neutral-500">
                This zone already has {existingInZone} active rule
                {existingInZone === 1 ? '' : 's'}.
              </p>
            )}
          </div>
          <div>
            <label htmlFor="setup-source" className="mb-1.5 block text-sm font-medium text-neutral-700">
              Copy fares from
            </label>
            <Select id="setup-source" value={source} onChange={(e) => setSource(e.target.value)}>
              <option value="global">{GLOBAL_ZONE_LABEL}</option>
              {sourceZones.map((z) => (
                <option key={z.id} value={String(z.id)}>
                  {z.name}
                </option>
              ))}
            </Select>
          </div>
        </div>

        <fieldset>
          <legend className="mb-1.5 text-sm font-medium text-neutral-700">Vehicle types</legend>
          <div className="flex flex-wrap gap-2">
            {vehicleTypes.map((vt) => (
              <label key={vt.id} className="flex cursor-pointer items-center gap-2 rounded-lg border border-ink-100 px-3 py-1.5 text-sm">
                <input type="checkbox" checked={selected.includes(vt.id)} onChange={(e) => toggleVehicle(vt.id, e.target.checked)} />
                {vt.name}
              </label>
            ))}
          </div>
        </fieldset>

        <div className="grid gap-4 sm:grid-cols-2">
          <div>
            <label htmlFor="setup-commission" className="mb-1.5 block text-sm font-medium text-neutral-700">
              Commission (%)
            </label>
            <Input
              id="setup-commission"
              type="number"
              min="0"
              max="100"
              step="0.01"
              placeholder={globalCommission != null ? `Global (${num(globalCommission)}%)` : 'Global setting'}
              value={commission}
              onChange={(e) => setCommission(e.target.value)}
            />
            <p className="mt-1 text-[10px] text-neutral-400">
              Our commission on the fare in this zone; driver earns the rest. Blank uses the global commission.
            </p>
            {commissionInvalid ? (
              <p role="alert" className="mt-1 text-xs text-red-600">
                Commission must be between 0 and 100.
              </p>
            ) : (
              preview && <p className="mt-1 text-xs font-medium text-neutral-700">{preview}</p>
            )}
          </div>
          <label className="flex cursor-pointer items-start gap-2 self-center text-sm text-neutral-700">
            <input type="checkbox" className="mt-0.5" checked={overwrite} onChange={(e) => setOverwrite(e.target.checked)} />
            <span>
              Replace existing rules in this zone
              <span className="block text-[10px] text-neutral-400">Off: vehicle types that already have a rule here are skipped.</span>
            </span>
          </label>
        </div>
      </div>

      <div className="mt-6 flex justify-end gap-2 border-t border-ink-100 pt-4">
        <Button variant="ghost" size="sm" onClick={() => onOpenChange(false)}>
          Cancel
        </Button>
        <Button size="sm" disabled={!canSubmit || copyMutation.isPending} onClick={() => copyMutation.mutate()}>
          {copyMutation.isPending ? 'Copying…' : 'Copy rules to zone'}
        </Button>
      </div>
    </Modal>
  );
}

export function FareRulesPage() {
  const qc = useQueryClient();
  const [query, setQuery] = useState('');
  const [zoneFilter, setZoneFilter] = useState('all');
  const [setupOpen, setSetupOpen] = useState(false);
  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<AdminFareRule | null>(null);
  const [viewing, setViewing] = useState<AdminFareRule | null>(null);

  const { data: vehicleTypes = [], isLoading: vtLoading, isError: vtError, refetch: vtRefetch } = useQuery({
    queryKey: ['admin-vehicle-types'],
    queryFn: () => settingsApi.vehicleTypes(),
  });

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-fare-rules'],
    queryFn: () => fareRulesApi.list(),
  });

  const zonesQuery = useQuery({
    queryKey: ['admin-zones-for-fare-rules'],
    queryFn: () => zonesApi.list({ per_page: 100 }),
  });
  const zones = useMemo(() => [...(zonesQuery.data?.data ?? [])].sort((a, b) => a.name.localeCompare(b.name)), [zonesQuery.data]);

  const allRules = useMemo(() => data?.rules ?? [], [data]);
  const globalCommission = data?.global_commission_percent ?? null;

  const groups = useMemo(() => {
    const q = query.trim().toLowerCase();
    const rows = allRules.filter((r) => {
      if (zoneFilter !== 'all' && zoneKey(r) !== zoneFilter) return false;
      if (!q) return true;
      return [r.vehicle_type?.name, r.city, zoneLabel(r)].some((v) => (v ?? '').toLowerCase().includes(q));
    });
    return groupRulesByZone(rows);
  }, [allRules, query, zoneFilter]);

  const toggleMutation = useMutation({
    mutationFn: (id: number) => fareRulesApi.toggle(id),
    onSuccess: (_d, id) => {
      toast('Fare rule status updated');
      void qc.invalidateQueries({ queryKey: ['admin-fare-rules'] });
      if (viewing?.id === id) void refetch();
    },
    onError: (err) => toast(errorMessage(err, 'Update failed'), 'error'),
  });

  const deleteMutation = useMutation({
    mutationFn: (id: number) => fareRulesApi.remove(id),
    onSuccess: () => {
      toast('Fare rule deleted');
      void qc.invalidateQueries({ queryKey: ['admin-fare-rules'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Delete failed', 'error'),
  });

  const openCreate = () => {
    setEditing(null);
    setFormOpen(true);
  };

  const openEdit = (rule: AdminFareRule) => {
    setEditing(rule);
    setFormOpen(true);
  };

  return (
    <>
      <PageHeader
        title="Fare Rules"
        description="Ride pricing per vehicle type and zone. A ride uses its pickup zone's rule and commission, else the global rule."
        actions={
          <div className="flex gap-2">
            <Button size="sm" variant="outline" onClick={() => setSetupOpen(true)}>
              <Copy className="h-4 w-4" /> Set up zone pricing
            </Button>
            <Button size="sm" onClick={openCreate}>
              <Plus className="h-4 w-4" /> New rule
            </Button>
          </div>
        }
      />

      <div className="mb-4 flex flex-wrap items-end gap-3">
        <div className="w-full max-w-[220px]">
          <label htmlFor="fare-zone-filter" className="mb-1 block text-xs font-medium text-neutral-600">
            Zone
          </label>
          <Select id="fare-zone-filter" value={zoneFilter} onChange={(e) => setZoneFilter(e.target.value)}>
            <option value="all">All</option>
            <option value="global">Global only</option>
            {zones.map((z) => (
              <option key={z.id} value={String(z.id)}>
                {z.name}
              </option>
            ))}
          </Select>
        </div>
        <div className="relative w-full max-w-xs">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <Input placeholder="Search vehicle, zone or city…" value={query} onChange={(e) => setQuery(e.target.value)} className="pl-9" />
        </div>
        {globalCommission != null && <p className="text-xs text-neutral-500">Global ride commission: {num(globalCommission)}%</p>}
      </div>

      <Card className="overflow-x-auto px-0 py-0">
        {vtLoading || isLoading ? (
          <Skeleton className="p-6" />
        ) : vtError || isError || !data ? (
          <ErrorState onRetry={() => void (refetch(), vtRefetch())} />
        ) : (
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>Vehicle</THeadCell>
                <THeadCell>Zone</THeadCell>
                <THeadCell>Base</THeadCell>
                <THeadCell>Per KM</THeadCell>
                <THeadCell>Per min</THeadCell>
                <THeadCell>Minimum</THeadCell>
                <THeadCell>Booking</THeadCell>
                <THeadCell>Platform</THeadCell>
                <THeadCell>Tax</THeadCell>
                <THeadCell>Commission</THeadCell>
                <THeadCell>Status</THeadCell>
                <THeadCell className="text-right">Actions</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {groups.length === 0 && (
                <TRow>
                  <TCell colSpan={12} className="py-8 text-center text-sm text-neutral-500">
                    No fare rules for this filter.
                  </TCell>
                </TRow>
              )}
              {groups.map((group) => (
                <Fragment key={group.key}>
                  <TRow className="bg-neutral-50">
                    <TCell colSpan={12} className="py-2 text-xs font-semibold uppercase tracking-wide text-neutral-600">
                      {group.label} · {group.rules.length} rule
                      {group.rules.length === 1 ? '' : 's'}
                    </TCell>
                  </TRow>
                  {group.rules.map((r) => (
                    <TRow key={r.id} data-testid={`fare-rule-${r.id}`}>
                      <TCell>
                        <p className="font-medium text-neutral-900">{r.vehicle_type?.name ?? `#${r.vehicle_type_id}`}</p>
                        {r.vehicle_type?.code && <p className="text-xs text-neutral-400">{r.vehicle_type.code}</p>}
                      </TCell>
                      <TCell className="text-sm">{zoneLabel(r)}</TCell>
                      <TCell className="text-sm">{money(r.base_fare)}</TCell>
                      <TCell className="text-sm">{money(r.per_km)}</TCell>
                      <TCell className="text-sm">{money(r.per_minute)}</TCell>
                      <TCell className="text-sm">{money(r.minimum_fare)}</TCell>
                      <TCell className="text-sm">{money(r.booking_fee ?? 0)}</TCell>
                      <TCell className="text-sm">{money(r.platform_fee ?? 0)}</TCell>
                      <TCell className="text-sm">{num(r.tax_rate) ?? 0}%</TCell>
                      <TCell className="text-sm">{commissionLabel(r, globalCommission)}</TCell>
                      <TCell>
                        <StatusBadge status={r.is_active ? 'active' : 'inactive'} />
                      </TCell>
                      <TCell className="text-right">
                        <div className="flex items-center justify-end gap-1">
                          <Button size="sm" variant="outline" aria-label="View rule" onClick={() => setViewing(r)}>
                            <Eye className="h-4 w-4" />
                          </Button>
                          <Button size="sm" variant="ghost" aria-label="Edit rule" onClick={() => openEdit(r)}>
                            <Pencil className="h-4 w-4" />
                          </Button>
                          <Button
                            size="sm"
                            variant="ghost"
                            disabled={toggleMutation.isPending}
                            onClick={() => toggleMutation.mutate(r.id)}
                            title={r.is_active ? 'Disable' : 'Enable'}
                          >
                            <Power className={cn('h-4 w-4', r.is_active ? 'text-emerald-600' : 'text-neutral-400')} />
                          </Button>
                          <Button
                            size="sm"
                            variant="ghost"
                            aria-label="Delete rule"
                            disabled={deleteMutation.isPending}
                            onClick={() => deleteMutation.mutate(r.id)}
                          >
                            <Trash2 className="h-4 w-4 text-red-500" />
                          </Button>
                        </div>
                      </TCell>
                    </TRow>
                  ))}
                </Fragment>
              ))}
            </TBody>
          </Table>
        )}
      </Card>

      <FareRuleFormModal
        key={editing?.id ?? 'new-fare-rule'}
        editing={editing}
        open={formOpen}
        vehicleTypes={vehicleTypes}
        zones={zones}
        globalCommission={globalCommission}
        onOpenChange={(open) => {
          if (!open) setFormOpen(false);
        }}
      />

      <SetupZonePricingModal
        open={setupOpen}
        onOpenChange={setSetupOpen}
        zones={zones}
        vehicleTypes={vehicleTypes}
        rules={allRules}
        globalCommission={globalCommission}
      />

      <FareRuleViewModal
        rule={viewing}
        open={Boolean(viewing)}
        globalCommission={globalCommission}
        onOpenChange={(open) => !open && setViewing(null)}
      />
    </>
  );
}

export default FareRulesPage;