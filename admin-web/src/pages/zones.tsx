import { useEffect, useMemo, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { CloudRain, ListChecks, MapPin, MoreHorizontal, PauseCircle, Pencil, Plus, Power, Search, Trash2 } from 'lucide-react';
import { mapsApi, zonesApi } from '@/repositories/admin';
import { ApiError } from '@/lib/api';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Dropdown } from '@/components/ui/dropdown';
import { Modal } from '@/components/ui/modal';
import { Pagination } from '@/components/ui/pagination';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { toast } from '@/components/ui/toast';
import { ZonePolygonEditor } from '@/components/zones/ZonePolygonEditor';
import { ZoneTimeBandsSection } from '@/pages/zones/ZoneTimeBandsSection';
import { ZoneClosureChips, ZonePauseModal } from '@/components/zones/ZonePauseModal';
import { ZonePauseReasonsModal } from '@/components/zones/ZonePauseReasonsModal';
import { ZoneWeatherBadge, ZoneWeatherModal } from '@/components/zones/ZoneWeatherModal';
import { ZoneDistrictFields } from '@/components/zones/ZoneDistrictFields';
import { cn } from '@/lib/utils';
import type { AdminZone, AdminZonePolygonPoint } from '@/typings/models';

const PER_PAGE = 25;

type ZoneDraft = {
  name: string;
  code: string;
  description: string;
  city: string;
  state: string;
  state_id: number | null;
  district_id: number | null;
  type: string;
  priority: string;
  is_active: boolean;
  food_enabled: boolean;
  grocery_enabled: boolean;
  ride_enabled: boolean;
  default_food_commission_percent: string;
  default_grocery_commission_percent: string;
  center_latitude: string;
  center_longitude: string;
  radius_km: string;
  food_partner_search_radius_km: string;
  grocery_partner_search_radius_km: string;
  ride_driver_search_radius_km: string;
  allow_cross_zone_food_delivery: boolean;
  allow_cross_zone_grocery_delivery: boolean;
  allow_ride_drop_outside_zone: boolean;
  polygon: AdminZonePolygonPoint[];
};

const ZONE_TYPES = ['delivery', 'ride', 'service_area', 'multi'] as const;

function emptyDraft(): ZoneDraft {
  return {
    name: '',
    code: '',
    description: '',
    city: '',
    state: '',
    state_id: null,
    district_id: null,
    type: 'multi',
    priority: '0',
    is_active: true,
    food_enabled: true,
    grocery_enabled: true,
    ride_enabled: true,
    default_food_commission_percent: '',
    default_grocery_commission_percent: '',
    center_latitude: '',
    center_longitude: '',
    radius_km: '25',
    food_partner_search_radius_km: '',
    grocery_partner_search_radius_km: '',
    ride_driver_search_radius_km: '',
    allow_cross_zone_food_delivery: false,
    allow_cross_zone_grocery_delivery: false,
    allow_ride_drop_outside_zone: false,
    polygon: [],
  };
}

function str(value: string | number | null | undefined): string {
  return value === null || value === undefined ? '' : String(value);
}

function draftFromZone(zone: AdminZone): ZoneDraft {
  return {
    name: zone.name ?? '',
    code: zone.code ?? '',
    description: zone.description ?? '',
    city: zone.city ?? '',
    state: zone.state ?? '',
    state_id: zone.state_id ?? null,
    district_id: zone.district_id ?? null,
    type: zone.type ?? 'multi',
    priority: str(zone.priority ?? 0),
    is_active: zone.is_active !== false,
    food_enabled: zone.food_enabled === true,
    grocery_enabled: zone.grocery_enabled === true,
    ride_enabled: zone.ride_enabled === true,
    default_food_commission_percent: str(zone.default_food_commission_percent ?? ''),
    default_grocery_commission_percent: str(zone.default_grocery_commission_percent ?? ''),
    center_latitude: str(zone.center_latitude),
    center_longitude: str(zone.center_longitude),
    radius_km: str(zone.radius_km),
    food_partner_search_radius_km: str(zone.food_partner_search_radius_km),
    grocery_partner_search_radius_km: str(zone.grocery_partner_search_radius_km),
    ride_driver_search_radius_km: str(zone.ride_driver_search_radius_km),
    allow_cross_zone_food_delivery: zone.allow_cross_zone_food_delivery === true,
    allow_cross_zone_grocery_delivery: zone.allow_cross_zone_grocery_delivery === true,
    allow_ride_drop_outside_zone: zone.allow_ride_drop_outside_zone === true,
    polygon: Array.isArray(zone.polygon) ? zone.polygon : [],
  };
}

function optionalNumber(value: string): number | null {
  const trimmed = value.trim();
  if (trimmed === '') return null;
  const parsed = Number(trimmed);
  return Number.isNaN(parsed) ? null : parsed;
}

function payloadFromDraft(draft: ZoneDraft): Record<string, unknown> {
  const body: Record<string, unknown> = {
    name: draft.name.trim(),
    code: draft.code.trim() || null,
    description: draft.description.trim() || null,
    city: draft.city.trim() || null,
    state: draft.state.trim() || null,
    type: draft.type,
    priority: optionalNumber(draft.priority) ?? 0,
    is_active: draft.is_active,
    food_enabled: draft.food_enabled,
    grocery_enabled: draft.grocery_enabled,
    ride_enabled: draft.ride_enabled,
    default_food_commission_percent: optionalNumber(draft.default_food_commission_percent),
    default_grocery_commission_percent: optionalNumber(draft.default_grocery_commission_percent),
    center_latitude: optionalNumber(draft.center_latitude),
    center_longitude: optionalNumber(draft.center_longitude),
    radius_km: optionalNumber(draft.radius_km),
    food_partner_search_radius_km: optionalNumber(draft.food_partner_search_radius_km),
    grocery_partner_search_radius_km: optionalNumber(draft.grocery_partner_search_radius_km),
    ride_driver_search_radius_km: optionalNumber(draft.ride_driver_search_radius_km),
    allow_cross_zone_food_delivery: draft.allow_cross_zone_food_delivery,
    allow_cross_zone_grocery_delivery: draft.allow_cross_zone_grocery_delivery,
    allow_ride_drop_outside_zone: draft.allow_ride_drop_outside_zone,
    polygon: draft.polygon.length >= 3 ? draft.polygon : null,
  };
  // A picked district is authoritative; without one the backend maps the
  // typed city/state text.
  if (draft.district_id !== null) body.district_id = draft.district_id;
  return body;
}

function ServiceBadges({ zone }: { zone: AdminZone }) {
  const services = [
    { key: 'food', enabled: zone.food_enabled, tone: 'info' as const },
    { key: 'grocery', enabled: zone.grocery_enabled, tone: 'accent' as const },
    { key: 'ride', enabled: zone.ride_enabled, tone: 'violet' as const },
  ];
  const enabled = services.filter((s) => s.enabled);
  if (enabled.length === 0) return <span className="text-xs text-neutral-400">None</span>;
  return (
    <div className="flex flex-wrap gap-1">
      {enabled.map((s) => (
        <Badge key={s.key} tone={s.tone}>
          {s.key}
        </Badge>
      ))}
    </div>
  );
}

function ToggleRow({
  label,
  hint,
  checked,
  onChange,
}: {
  label: string;
  hint?: string;
  checked: boolean;
  onChange: (v: boolean) => void;
}) {
  return (
    <label
      className={cn(
        'flex cursor-pointer items-center justify-between gap-3 rounded-xl border p-2.5',
        checked ? 'border-emerald-400 bg-emerald-50' : 'border-ink-100'
      )}
    >
      <span>
        <span className="block text-sm font-medium text-neutral-800">{label}</span>
        {hint && <span className="block text-[10px] text-neutral-400">{hint}</span>}
      </span>
      <input type="checkbox" checked={checked} onChange={(e) => onChange(e.target.checked)} />
    </label>
  );
}

function NumberField({
  label,
  value,
  onChange,
  hint,
}: {
  label: string;
  value: string;
  onChange: (v: string) => void;
  hint?: string;
}) {
  return (
    <div>
      <label className="mb-1.5 block text-sm font-medium text-neutral-700">{label}</label>
      <Input type="number" step="0.01" value={value} onChange={(e) => onChange(e.target.value)} />
      {hint && <p className="mt-1 text-[10px] text-neutral-400">{hint}</p>}
    </div>
  );
}

function ZoneFormModal({
  open,
  onOpenChange,
  editing,
  publicKey,
  prefill,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  editing: AdminZone | null;
  publicKey: string | null;
  /** Starting values for a new zone (e.g. "Create zone here" from Area requests). */
  prefill?: Partial<ZoneDraft> | null;
}) {
  const qc = useQueryClient();
  const [draft, setDraft] = useState<ZoneDraft>(() => (editing ? draftFromZone(editing) : { ...emptyDraft(), ...prefill }));
  const [activeTab, setActiveTab] = useState<'basics' | 'coverage' | 'boundary' | 'time-bands'>('basics');

  useEffect(() => {
    setDraft(editing ? draftFromZone(editing) : { ...emptyDraft(), ...prefill });
    setActiveTab('basics');
  }, [editing, open, prefill]);

  const saveMutation = useMutation({
    mutationFn: (body: Record<string, unknown>) => (editing ? zonesApi.update(editing.id, body) : zonesApi.create(body)),
    onSuccess: () => {
      toast(editing ? 'Zone updated' : 'Zone created');
      void qc.invalidateQueries({ queryKey: ['admin-zones'] });
      onOpenChange(false);
    },
    onError: (err) => {
      if (err instanceof ApiError && err.errors) {
        const fieldMsg = Object.entries(err.errors)[0];
        const first = fieldMsg ? `${fieldMsg[0]}: ${fieldMsg[1][0]}` : err.message;
        toast(first, 'error');
        return;
      }
      toast(err instanceof Error ? err.message : 'Save failed', 'error');
    },
  });

  const set = <K extends keyof ZoneDraft>(key: K, value: ZoneDraft[K]) => setDraft((d) => ({ ...d, [key]: value }));

  const center = useMemo(() => {
    const latitude = optionalNumber(draft.center_latitude);
    const longitude = optionalNumber(draft.center_longitude);
    return latitude !== null && longitude !== null ? { latitude, longitude } : null;
  }, [draft.center_latitude, draft.center_longitude]);

  // Vendors pick zones by district, so a zone without one is unreachable for
  // them: a new zone needs a district, and an existing one cannot lose it.
  const needsDistrict = draft.district_id === null && (!editing || editing.district_id != null);
  const canSave = draft.name.trim() !== '' && !needsDistrict && !saveMutation.isPending;

  return (
    <Modal
      open={open}
      onOpenChange={onOpenChange}
      wide
      title={editing ? `Zone · ${editing.name}` : 'New service zone'}
      description="Service area, enabled services and geofence boundary enforced by the backend."
    >
      <div className="mb-4 flex gap-1 rounded-xl bg-ink-50 p-1">
        {(['basics', 'coverage', 'boundary', 'time-bands'] as const).map((tab) => (
          <button
            key={tab}
            type="button"
            onClick={() => setActiveTab(tab)}
            className={cn(
              'flex-1 rounded-lg px-3 py-1.5 text-sm font-medium capitalize transition',
              activeTab === tab ? 'bg-white text-neutral-900 shadow-sm' : 'text-neutral-500 hover:text-neutral-700'
            )}
          >
            {tab === 'time-bands' ? 'Time bands' : tab}
          </button>
        ))}
      </div>

      {activeTab === 'basics' && (
        <div className="grid gap-4 sm:grid-cols-2">
          {!publicKey && (
            <div className="sm:col-span-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
              <strong className="font-semibold">Google Maps browser key is missing.</strong> Polygon drawing on the Boundary tab is disabled — zones will fall back to the centre + radius circle.
            </div>
          )}
          <div className="sm:col-span-2 rounded-xl border border-sky-100 bg-sky-50/70 p-3 text-xs text-sky-900">
            Set the centre and radius on <strong>Coverage</strong>, then draw the exact service boundary on <strong>Boundary</strong>. The drawn polygon always wins over the fallback circle.
          </div>
          <div className="sm:col-span-2">
            <label className="mb-1.5 block text-sm font-medium text-neutral-700">
              Zone name<span className="text-red-500"> *</span>
            </label>
            <Input value={draft.name} onChange={(e) => set('name', e.target.value)} placeholder="e.g. Jaipur Central" />
          </div>
          <div>
            <label className="mb-1.5 block text-sm font-medium text-neutral-700">Code</label>
            <Input value={draft.code} onChange={(e) => set('code', e.target.value)} placeholder="e.g. JAI-CENTRAL" />
          </div>
          <div>
            <label className="mb-1.5 block text-sm font-medium text-neutral-700">Zone type</label>
            <Select value={draft.type} onChange={(e) => set('type', e.target.value)}>
              {ZONE_TYPES.map((t) => (
                <option key={t} value={t}>
                  {t.replace(/_/g, ' ')}
                </option>
              ))}
            </Select>
          </div>
          <ZoneDistrictFields
            required
            value={{ state_id: draft.state_id, district_id: draft.district_id }}
            onChange={(next, stateName) =>
              setDraft((d) => ({ ...d, ...next, state: stateName ?? d.state }))
            }
          />
          <div>
            <label className="mb-1.5 block text-sm font-medium text-neutral-700">City / town</label>
            <Input value={draft.city} onChange={(e) => set('city', e.target.value)} />
          </div>
          <div className="sm:col-span-2">
            <label className="mb-1.5 block text-sm font-medium text-neutral-700">Description</label>
            <Textarea
              rows={2}
              value={draft.description}
              onChange={(e) => set('description', e.target.value)}
              placeholder="Internal notes about this zone"
            />
          </div>
          <div>
            <NumberField label="Priority" value={draft.priority} onChange={(v) => set('priority', v)} hint="Higher wins when zones overlap" />
          </div>
          <div className="flex items-end">
            <ToggleRow
              label={draft.is_active ? 'Active' : 'Inactive'}
              hint="Inactive zones are ignored by serviceability checks"
              checked={draft.is_active}
              onChange={(v) => set('is_active', v)}
            />
          </div>
          <div>
            <NumberField
              label="Default food commission %"
              value={draft.default_food_commission_percent}
              onChange={(v) => set('default_food_commission_percent', v)}
              hint="Pre-filled for new restaurants approved in this zone"
            />
          </div>
          <div>
            <NumberField
              label="Default grocery commission %"
              value={draft.default_grocery_commission_percent}
              onChange={(v) => set('default_grocery_commission_percent', v)}
              hint="Pre-filled for new grocery / dark stores approved in this zone"
            />
          </div>
        </div>
      )}

      {activeTab === 'coverage' && (
        <div className="space-y-5">
          <div className="grid gap-3 sm:grid-cols-3">
            <ToggleRow label="Food" checked={draft.food_enabled} onChange={(v) => set('food_enabled', v)} />
            <ToggleRow label="Grocery" checked={draft.grocery_enabled} onChange={(v) => set('grocery_enabled', v)} />
            <ToggleRow label="Ride" checked={draft.ride_enabled} onChange={(v) => set('ride_enabled', v)} />
          </div>

          <div className="grid gap-4 sm:grid-cols-3">
            <NumberField label="Centre latitude" value={draft.center_latitude} onChange={(v) => set('center_latitude', v)} />
            <NumberField label="Centre longitude" value={draft.center_longitude} onChange={(v) => set('center_longitude', v)} />
            <NumberField label="Radius (km)" value={draft.radius_km} onChange={(v) => set('radius_km', v)} hint="Used when no polygon is drawn" />
          </div>

          <div className="grid gap-4 sm:grid-cols-3">
            <NumberField
              label="Food search radius (km)"
              value={draft.food_partner_search_radius_km}
              onChange={(v) => set('food_partner_search_radius_km', v)}
            />
            <NumberField
              label="Grocery search radius (km)"
              value={draft.grocery_partner_search_radius_km}
              onChange={(v) => set('grocery_partner_search_radius_km', v)}
            />
            <NumberField
              label="Ride search radius (km)"
              value={draft.ride_driver_search_radius_km}
              onChange={(v) => set('ride_driver_search_radius_km', v)}
            />
          </div>

          <div className="grid gap-3 sm:grid-cols-3">
            <ToggleRow
              label="Cross-zone food"
              checked={draft.allow_cross_zone_food_delivery}
              onChange={(v) => set('allow_cross_zone_food_delivery', v)}
            />
            <ToggleRow
              label="Cross-zone grocery"
              checked={draft.allow_cross_zone_grocery_delivery}
              onChange={(v) => set('allow_cross_zone_grocery_delivery', v)}
            />
            <ToggleRow
              label="Ride drop outside zone"
              checked={draft.allow_ride_drop_outside_zone}
              onChange={(v) => set('allow_ride_drop_outside_zone', v)}
            />
          </div>
        </div>
      )}

      {activeTab === 'boundary' && (
        <div className="space-y-3">
          <ZonePolygonEditor
            publicKey={publicKey}
            center={center}
            value={draft.polygon}
            onChange={(points) => set('polygon', points)}
            radiusKm={draft.radius_km ? Number(draft.radius_km) : null}
          />
          <p className="text-xs text-neutral-500">
            The polygon takes precedence over the radius. With no polygon drawn, the purple dashed-fill circle shows the {draft.radius_km || '—'} km radius the backend falls back to around the centre.
          </p>
        </div>
      )}

      {activeTab === 'time-bands' && (
        <div className="space-y-3">
          {editing ? (
            <>
              <div className="rounded-xl border border-sky-100 bg-sky-50/70 p-3 text-xs text-sky-900">
                <strong className="font-semibold">How this works:</strong> Add a row for each window where this
                zone should shrink. During a band the zone's effective radius becomes the band's radius, and only
                the payment methods you tick stay on offer. Example: <em>4:30 PM–5:30 PM, 7 km, Online only</em>.
                Bands never widen the zone; outside every band the base radius above is in force.
              </div>
              <ZoneTimeBandsSection zoneId={editing.id} />
            </>
          ) : (
            <div className="rounded-xl border border-amber-100 bg-amber-50/70 p-4 text-sm text-amber-900">
              Save the zone first, then come back here to add time-of-day bands (shrinking radius, COD / online
              windows).
            </div>
          )}
        </div>
      )}

      <div className="mt-6 flex items-center justify-end gap-2 border-t border-ink-100 pt-4">
        {needsDistrict && <p className="mr-auto text-xs text-amber-700">Pick the zone's state and district (Basics tab).</p>}
        {!needsDistrict && editing && draft.district_id === null && (
          <p className="mr-auto text-xs text-amber-700">This zone has no district, so vendors cannot pick it. Set one on the Basics tab.</p>
        )}
        <Button variant="ghost" size="sm" onClick={() => onOpenChange(false)}>
          Cancel
        </Button>
        <Button size="sm" disabled={!canSave} onClick={() => saveMutation.mutate(payloadFromDraft(draft))}>
          {saveMutation.isPending ? 'Saving…' : editing ? 'Save changes' : 'Create zone'}
        </Button>
      </div>
    </Modal>
  );
}

export function ZonesPage() {
  const qc = useQueryClient();
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<AdminZone | null>(null);
  const [pausingZoneId, setPausingZoneId] = useState<number | null>(null);
  const [reasonsOpen, setReasonsOpen] = useState(false);
  const [weatherZone, setWeatherZone] = useState<AdminZone | null>(null);
  const [prefill, setPrefill] = useState<Partial<ZoneDraft> | null>(null);
  const [params, setParams] = useSearchParams();

  // "Create zone here" from Area requests: /zones?new=1&lat=..&lng=..&name=..
  // opens the new-zone form centred on the requested area.
  useEffect(() => {
    if (params.get('new') !== '1') return;
    const lat = Number(params.get('lat'));
    const lng = Number(params.get('lng'));
    const located = params.get('lat') !== null && params.get('lng') !== null && Number.isFinite(lat) && Number.isFinite(lng);
    setPrefill({
      name: params.get('name') ?? '',
      city: params.get('city') ?? '',
      state: params.get('state') ?? '',
      center_latitude: located ? lat.toFixed(6) : '',
      center_longitude: located ? lng.toFixed(6) : '',
      radius_km: '5',
    });
    setEditing(null);
    setFormOpen(true);
    setParams({}, { replace: true });
  }, [params, setParams]);

  const mapsQuery = useQuery({
    queryKey: ['maps-config'],
    queryFn: () => mapsApi.config(),
    staleTime: 5 * 60 * 1000,
  });
  const publicKey = mapsQuery.data?.public_key ?? null;

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-zones', { page, query }],
    queryFn: () => zonesApi.list({ page, per_page: PER_PAGE, search: query.trim() || null }),
  });

  const toggleMutation = useMutation({
    mutationFn: (id: number) => zonesApi.toggleStatus(id),
    onSuccess: () => {
      toast('Zone status updated');
      void qc.invalidateQueries({ queryKey: ['admin-zones'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Update failed', 'error'),
  });

  const deleteMutation = useMutation({
    mutationFn: (id: number) => zonesApi.remove(id),
    onSuccess: () => {
      toast('Zone deleted');
      void qc.invalidateQueries({ queryKey: ['admin-zones'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Delete failed', 'error'),
  });

  const zones = data?.data ?? [];
  const pausingZone = zones.find((z) => z.id === pausingZoneId) ?? null;

  const openCreate = () => {
    setEditing(null);
    setPrefill(null);
    setFormOpen(true);
  };

  const openEdit = (zone: AdminZone) => {
    setEditing(zone);
    setFormOpen(true);
  };

  return (
    <>
      <div className="mb-6 rounded-2xl bg-gradient-to-r from-rose-50 via-pink-50 to-rose-50 px-6 py-5 ring-1 ring-rose-100">
        <div className="flex flex-wrap items-center justify-between gap-4">
          <div className="flex items-center gap-3">
            <span className="flex h-11 w-11 items-center justify-center rounded-xl bg-rose-500 text-white">
              <MapPin className="h-5 w-5" />
            </span>
            <div>
              <h1 className="text-2xl font-bold tracking-tight text-neutral-900">Service Zones</h1>
              <p className="text-sm text-neutral-600">Geofenced service areas that decide which customers, vendors and partners can operate.</p>
            </div>
          </div>
          <div className="flex gap-2">
            <Button size="sm" variant="outline" onClick={() => setReasonsOpen(true)}>
              <ListChecks className="h-4 w-4" /> Pause reasons
            </Button>
            <Button size="sm" onClick={openCreate}>
              <Plus className="h-4 w-4" /> New zone
            </Button>
          </div>
        </div>
      </div>

      <div className="mb-4">
        <div className="relative w-full max-w-xs">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <Input
            placeholder="Search zone, city or code…"
            value={query}
            onChange={(e) => {
              setQuery(e.target.value);
              setPage(1);
            }}
            className="pl-9"
          />
        </div>
      </div>

      <Card className="px-0 py-0">
        {isLoading ? (
          <Skeleton className="p-6" />
        ) : isError || !data ? (
          <ErrorState onRetry={() => void refetch()} />
        ) : zones.length === 0 ? (
          <div className="p-6 text-center text-sm text-neutral-500">No zones match your search.</div>
        ) : (
          /* Fits a 1366px laptop: fixed layout, wrapping cells, merged columns, one actions menu per row. */
          <Table className="table-fixed">
            <THead>
              <THeadRow>
                <THeadCell compact className="w-[20%]">Zone</THeadCell>
                <THeadCell compact className="w-[27%]">Status</THeadCell>
                <THeadCell compact className="w-[17%]">Services</THeadCell>
                <THeadCell compact className="w-[13%]">Outlets</THeadCell>
                <THeadCell compact className="w-[16%]">Online now</THeadCell>
                <THeadCell compact className="w-14 text-right">
                  <span className="sr-only">Actions</span>
                </THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {zones.map((zone) => (
                <TRow key={zone.id}>
                  <TCell compact>
                    <p className="font-semibold leading-snug text-neutral-900">{zone.name}</p>
                    <p className="text-xs text-neutral-400">
                      {[zone.code, zone.city].filter(Boolean).join(' · ') || '—'}
                    </p>
                    <p className="text-xs text-neutral-400">
                      Priority <span className="tabular-nums">{zone.priority ?? 0}</span>
                    </p>
                  </TCell>
                  <TCell compact>
                    <div className="flex flex-wrap items-center gap-1">
                      <Badge tone={zone.is_active ? 'success' : 'neutral'}>{zone.is_active ? 'Active' : 'Inactive'}</Badge>
                      {zone.weather_mode && zone.weather_mode !== 'normal' ? (
                        <ZoneWeatherBadge mode={zone.weather_mode} />
                      ) : (
                        <span className="text-xs text-neutral-400">Normal weather</span>
                      )}
                    </div>
                    <ZoneClosureChips closures={zone.active_closures} />
                  </TCell>
                  <TCell compact>
                    <ServiceBadges zone={zone} />
                    <div className="mt-1 flex flex-wrap items-center gap-1 text-xs text-neutral-400">
                      Delivery
                      {(zone.delivery_configs_count ?? 0) === 0 ? (
                        <Badge tone="danger">Setup required</Badge>
                      ) : (
                        <Badge tone={(zone.delivery_configs_count ?? 0) >= 3 ? 'success' : 'warning'} className="normal-case">
                          {zone.delivery_configs_count}/3 configured
                        </Badge>
                      )}
                    </div>
                  </TCell>
                  <TCell compact className="text-sm">
                    <p className="text-neutral-800">
                      <span className="tabular-nums font-medium">{zone.restaurant_count ?? 0}</span> restaurants
                    </p>
                    <p className="text-neutral-800">
                      <span className="tabular-nums font-medium">{zone.store_count ?? 0}</span> stores
                    </p>
                  </TCell>
                  <TCell compact className="text-xs text-neutral-500">
                    <p>
                      <span className="tabular-nums font-medium text-neutral-800">{zone.online_food_partners ?? 0}</span> food partners
                    </p>
                    <p>
                      <span className="tabular-nums font-medium text-neutral-800">{zone.online_grocery_partners ?? 0}</span> grocery partners
                    </p>
                    <p>
                      <span className="tabular-nums font-medium text-neutral-800">{zone.online_drivers ?? 0}</span> drivers
                    </p>
                  </TCell>
                  <TCell compact className="text-right">
                    <Dropdown
                      trigger={
                        <Button size="sm" variant="outline" aria-label={`Actions for ${zone.name}`} className="px-2">
                          <MoreHorizontal className="h-4 w-4" />
                        </Button>
                      }
                      items={[
                        { label: 'Edit zone', icon: <Pencil className="h-4 w-4" />, onSelect: () => openEdit(zone) },
                        {
                          label: 'Pause service',
                          icon: <PauseCircle className="h-4 w-4" />,
                          onSelect: () => setPausingZoneId(zone.id),
                        },
                        { label: 'Weather mode', icon: <CloudRain className="h-4 w-4" />, onSelect: () => setWeatherZone(zone) },
                        {
                          label: zone.is_active ? 'Disable zone' : 'Enable zone',
                          icon: <Power className="h-4 w-4" />,
                          disabled: toggleMutation.isPending,
                          onSelect: () => toggleMutation.mutate(zone.id),
                        },
                        {
                          label: 'Delete zone',
                          icon: <Trash2 className="h-4 w-4" />,
                          tone: 'danger',
                          disabled: deleteMutation.isPending,
                          onSelect: () => {
                            if (window.confirm(`Delete zone ${zone.name}?`)) deleteMutation.mutate(zone.id);
                          },
                        },
                      ]}
                    />
                  </TCell>
                </TRow>
              ))}
            </TBody>
          </Table>
        )}
        {data && !isLoading && !isError && (
          <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        )}
      </Card>

      <div className="mt-3 flex items-center gap-2 text-xs text-neutral-400">
        <MapPin className="h-3.5 w-3.5" />
        {publicKey ? 'Google Maps connected — polygon editor available.' : 'Google Maps browser key not configured; boundary editing is disabled.'}
      </div>

      <ZonePauseModal
        zone={pausingZone}
        open={pausingZone !== null}
        onOpenChange={(open) => {
          if (!open) setPausingZoneId(null);
        }}
      />

      <ZonePauseReasonsModal open={reasonsOpen} onOpenChange={setReasonsOpen} />

      <ZoneFormModal
        key={editing?.id ?? 'new-zone'}
        open={formOpen}
        editing={editing}
        publicKey={publicKey}
        prefill={prefill}
        onOpenChange={(open) => {
          if (!open) setFormOpen(false);
        }}
      />

      <ZoneWeatherModal
        zone={weatherZone}
        onOpenChange={(open) => {
          if (!open) setWeatherZone(null);
        }}
      />
    </>
  );
}

export default ZonesPage;
