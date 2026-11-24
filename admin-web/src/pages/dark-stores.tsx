import { useNavigate } from 'react-router-dom';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { MoreHorizontal, Package, Pencil, Plus, ReceiptText, Trash2, Users } from 'lucide-react';
import { darkStoresApi } from '@/repositories/management';
import type { DarkStore, DarkStorePayload } from '@/repositories/management';
import { EMPTY_GEOGRAPHY, GeographySelects, type GeographyValue } from '@/components/stores/GeographySelects';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input } from '@/components/ui/input';
import { Modal } from '@/components/ui/modal';
import { Switch } from '@/components/ui/controls';
import { LocationPicker } from '@/components/maps/LocationPicker';
import { WeeklyHoursEditor, defaultWeeklyHours, normaliseWeeklyHours, weeklyHoursError, weeklyHoursPayload } from '@/components/outlets/WeeklyHoursEditor';
import type { WeeklyHoursRow } from '@/repositories/management';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { StatusBadge } from '@/components/ui/status';
import { Badge } from '@/components/ui/badge';
import { Dropdown } from '@/components/ui/dropdown';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';

function errorText(err: unknown, fallback: string): string {
  if (err instanceof ApiError) {
    if (err.status === 404) return 'Dark store service is not available yet.';
    const first = err.errors ? Object.values(err.errors).flat()[0] : null;
    return first ?? err.message;
  }
  return err instanceof Error ? err.message : fallback;
}

type StoreForm = {
  name: string;
  manager_name: string;
  phone: string;
  email: string;
  address: string;
  latitude: string;
  longitude: string;
  geography: GeographyValue;
  commission_rate: string;
  hours: WeeklyHoursRow[];
  is_open: boolean;
  is_active: boolean;
};

const EMPTY_FORM: StoreForm = {
  name: '',
  manager_name: '',
  phone: '',
  email: '',
  address: '',
  latitude: '',
  longitude: '',
  geography: EMPTY_GEOGRAPHY,
  commission_rate: '',
  hours: defaultWeeklyHours(),
  is_open: true,
  is_active: true,
};

function DarkStoreFormModal({
  open,
  onOpenChange,
  store,
  onSaved,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  store: DarkStore | null;
  onSaved: () => void;
}) {
  const [form, setForm] = useState<StoreForm>(EMPTY_FORM);

  useEffect(() => {
    if (!open) return;
    setForm(
      store
        ? {
            name: store.name ?? '',
            manager_name: store.manager_name ?? '',
            phone: store.phone ?? '',
            email: store.email ?? '',
            address: store.address ?? '',
            latitude: store.latitude != null ? String(store.latitude) : '',
            longitude: store.longitude != null ? String(store.longitude) : '',
            geography: {
              state_id: store.state_id ?? store.state?.id ?? null,
              district_id: store.district_id ?? store.district?.id ?? null,
              zone_id: store.zone?.id ?? null,
            },
            commission_rate: store.commission_rate != null ? String(store.commission_rate) : '',
            hours: normaliseWeeklyHours(store.store?.hours, store.store?.opens_at, store.store?.closes_at),
            is_open: store.store?.is_open ?? true,
            is_active: store.is_active ?? true,
          }
        : EMPTY_FORM
    );
  }, [open, store]);

  const save = useMutation({
    mutationFn: () => {
      const body: DarkStorePayload = {
        name: form.name.trim(),
        manager_name: form.manager_name.trim() || null,
        phone: form.phone.trim(),
        email: form.email.trim() || null,
        address: form.address.trim(),
        latitude: Number(form.latitude),
        longitude: Number(form.longitude),
        // State and District follow from the zone on the server.
        zone_id: form.geography.zone_id,
        // Every slot of a split-shift day is sent, so an edit keeps them.
        hours: weeklyHoursPayload(form.hours),
        is_open: form.is_open,
        is_active: form.is_active,
      };
      if (form.commission_rate.trim() !== '') body.commission_rate = Number(form.commission_rate);
      return store ? darkStoresApi.update(store.id, body) : darkStoresApi.create(body);
    },
    onSuccess: () => {
      toast(store ? 'Dark store updated' : 'Dark store created');
      onSaved();
      onOpenChange(false);
    },
    onError: (err) => toast(errorText(err, 'Save failed'), 'error'),
  });

  const set = <K extends keyof StoreForm>(key: K, value: StoreForm[K]) => setForm((f) => ({ ...f, [key]: value }));
  const submit = (e: FormEvent) => {
    e.preventDefault();
    const hoursProblem = weeklyHoursError(form.hours);
    if (hoursProblem) {
      toast(hoursProblem, 'error');
      return;
    }
    if (form.latitude.trim() === '' || form.longitude.trim() === '') {
      toast('Pin the store location on the map or enter its coordinates.', 'error');
      return;
    }
    save.mutate();
  };

  return (
    <Modal open={open} onOpenChange={onOpenChange} wide title={store ? 'Edit dark store' : 'Add dark store'}>
      <form className="space-y-4" onSubmit={submit}>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field label="Store name" required className="sm:col-span-2">
            <Input value={form.name} onChange={(e) => set('name', e.target.value)} required />
          </Field>
          <Field label="Manager name">
            <Input value={form.manager_name} onChange={(e) => set('manager_name', e.target.value)} />
          </Field>
          <Field label="Phone" required>
            <Input value={form.phone} onChange={(e) => set('phone', e.target.value)} required />
          </Field>
          <Field label="Email">
            <Input type="email" value={form.email} onChange={(e) => set('email', e.target.value)} />
          </Field>
          <GeographySelects
            variant="form"
            className="sm:col-span-2"
            value={form.geography}
            onChange={(next) => set('geography', next)}
          />
          <Field label="Address" required className="sm:col-span-2">
            <Input value={form.address} onChange={(e) => set('address', e.target.value)} required />
          </Field>
          <div className="sm:col-span-2">
            <span className="mb-1.5 block text-sm font-medium text-neutral-700">Location on map</span>
            <LocationPicker
              required
              latitude={form.latitude}
              longitude={form.longitude}
              onChange={(p) => setForm((f) => ({ ...f, latitude: p.latitude, longitude: p.longitude }))}
              onAddress={(address) => set('address', address)}
            />
          </div>
          <div className="sm:col-span-2">
            <span className="mb-1.5 block text-sm font-medium text-neutral-700">Weekly opening schedule</span>
            <WeeklyHoursEditor value={form.hours} onChange={(rows) => set('hours', rows)} />
            <span className="mt-1.5 block text-xs text-neutral-400">Customers can only order while the store is open on this schedule.</span>
          </div>
          <Field label="Commission %" hint="Blank keeps the platform default">
            <Input type="number" min={0} max={100} step="0.01" value={form.commission_rate} onChange={(e) => set('commission_rate', e.target.value)} />
          </Field>
          <div className="flex items-end gap-6 pb-2">
            <Switch checked={form.is_open} onChange={(v) => set('is_open', v)} label="Open" />
            <Switch checked={form.is_active} onChange={(v) => set('is_active', v)} label="Active" />
          </div>
        </div>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
            Cancel
          </Button>
          <Button type="submit" disabled={save.isPending}>
            {save.isPending ? 'Saving…' : store ? 'Save changes' : 'Create dark store'}
          </Button>
        </div>
      </form>
    </Modal>
  );
}

function StaffModal({ store, onOpenChange }: { store: DarkStore | null; onOpenChange: (open: boolean) => void }) {
  const qc = useQueryClient();
  const [form, setForm] = useState({ name: '', phone: '', email: '', password: '' });
  const storeId = store?.id ?? 0;

  const { data: staff, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-dark-store-staff', storeId],
    queryFn: () => darkStoresApi.staff(storeId),
    enabled: Boolean(store),
  });

  const refresh = () => {
    void qc.invalidateQueries({ queryKey: ['admin-dark-store-staff', storeId] });
    void qc.invalidateQueries({ queryKey: ['admin-dark-stores'] });
  };

  const add = useMutation({
    mutationFn: () =>
      darkStoresApi.addStaff(storeId, {
        name: form.name.trim(),
        phone: form.phone.trim(),
        email: form.email.trim(),
        password: form.password || undefined,
      }),
    onSuccess: () => {
      toast('Staff member added');
      setForm({ name: '', phone: '', email: '', password: '' });
      refresh();
    },
    onError: (err) => toast(errorText(err, 'Could not add staff'), 'error'),
  });

  const remove = useMutation({
    mutationFn: (userId: number) => darkStoresApi.removeStaff(storeId, userId),
    onSuccess: () => {
      toast('Staff member removed');
      refresh();
    },
    onError: (err) => toast(errorText(err, 'Could not remove staff'), 'error'),
  });

  return (
    <Modal open={Boolean(store)} onOpenChange={onOpenChange} wide title={`Staff · ${store?.name ?? ''}`} description="Staff sign in to the vendor app and only see this store.">
      <div className="space-y-4">
        {isLoading ? (
          <Skeleton rows={3} />
        ) : isError ? (
          <ErrorState onRetry={() => void refetch()} />
        ) : (staff ?? []).length === 0 ? (
          <p className="text-sm text-neutral-400">No staff yet.</p>
        ) : (
          <div className="divide-y divide-ink-100 rounded-xl border border-ink-100">
            {(staff ?? []).map((m) => (
              <div key={m.id} className="flex items-center justify-between gap-3 px-3 py-2">
                <div className="min-w-0">
                  <p className="truncate text-sm font-semibold text-neutral-900">{m.name}</p>
                  <p className="truncate text-xs text-neutral-400">{[m.phone, m.email].filter(Boolean).join(' · ')}</p>
                </div>
                <Button
                  size="sm"
                  variant="ghost"
                  disabled={remove.isPending}
                  onClick={() => {
                    if (window.confirm(`Remove ${m.name} from this store?`)) remove.mutate(m.id);
                  }}
                  aria-label={`Remove ${m.name}`}
                >
                  <Trash2 className="h-4 w-4 text-red-500" />
                </Button>
              </div>
            ))}
          </div>
        )}

        <form
          className="grid grid-cols-1 gap-3 rounded-xl border border-ink-100 p-3 sm:grid-cols-2"
          onSubmit={(e) => {
            e.preventDefault();
            add.mutate();
          }}
        >
          <p className="text-sm font-semibold text-neutral-900 sm:col-span-2">Add staff member</p>
          <Field label="Name" required>
            <Input value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} required />
          </Field>
          <Field label="Phone" required>
            <Input value={form.phone} onChange={(e) => setForm((f) => ({ ...f, phone: e.target.value }))} required />
          </Field>
          <Field label="Email" required>
            <Input type="email" value={form.email} onChange={(e) => setForm((f) => ({ ...f, email: e.target.value }))} required />
          </Field>
          <Field label="Password" hint="Optional; staff can also sign in with OTP">
            <Input type="password" minLength={8} autoComplete="new-password" value={form.password} onChange={(e) => setForm((f) => ({ ...f, password: e.target.value }))} />
          </Field>
          <div className="flex justify-end sm:col-span-2">
            <Button type="submit" size="sm" disabled={add.isPending}>
              {add.isPending ? 'Adding…' : 'Add staff'}
            </Button>
          </div>
        </form>
      </div>
    </Modal>
  );
}

export function DarkStoresPage() {
  const qc = useQueryClient();
  const navigate = useNavigate();
  const profile = useAuthStore((s) => s.profile);
  const canEdit = hasPermission(profile, 'stores.update') || hasPermission(profile, 'stores.create');
  const canDelete = hasPermission(profile, 'stores.delete');
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<DarkStore | null>(null);
  const [formOpen, setFormOpen] = useState(false);
  const [staffFor, setStaffFor] = useState<DarkStore | null>(null);
  const [geography, setGeography] = useState<GeographyValue>(EMPTY_GEOGRAPHY);

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['admin-dark-stores', page, geography],
    queryFn: () => darkStoresApi.list(page, geography),
    retry: false,
  });

  const remove = useMutation({
    mutationFn: (id: number) => darkStoresApi.remove(id),
    onSuccess: () => {
      toast('Dark store removed');
      void qc.invalidateQueries({ queryKey: ['admin-dark-stores'] });
    },
    onError: (err) => toast(errorText(err, 'Delete failed'), 'error'),
  });

  const rowActions = (s: DarkStore) => [
    {
      label: 'View orders',
      icon: <ReceiptText className="h-4 w-4" />,
      onSelect: () => navigate(`/orders?vendor_id=${s.id}&vendor_name=${encodeURIComponent(s.name)}`),
    },
    {
      label: 'Products & stock',
      icon: <Package className="h-4 w-4" />,
      onSelect: () => navigate(`/dark-stores/${s.id}/products`),
    },
    {
      label: 'Manage staff',
      icon: <Users className="h-4 w-4" />,
      onSelect: () => setStaffFor(s),
    },
    ...(canEdit
      ? [
          {
            label: 'Edit details & location',
            icon: <Pencil className="h-4 w-4" />,
            onSelect: () => {
              setEditing(s);
              setFormOpen(true);
            },
          },
        ]
      : []),
    ...(canDelete
      ? [
          {
            label: 'Delete dark store',
            icon: <Trash2 className="h-4 w-4" />,
            tone: 'danger' as const,
            disabled: remove.isPending,
            onSelect: () => {
              if (window.confirm(`Remove dark store "${s.name}"?`)) remove.mutate(s.id);
            },
          },
        ]
      : []),
  ];

  return (
    <>
      <PageHeader
        title="Dark stores"
        description="Platform-run grocery fulfilment centres and their staff"
        actions={
          canEdit ? (
            <Button
              size="sm"
              onClick={() => {
                setEditing(null);
                setFormOpen(true);
              }}
            >
              <Plus className="h-4 w-4" /> Add dark store
            </Button>
          ) : undefined
        }
      />

      <div className="mb-4">
        <GeographySelects
          value={geography}
          onChange={(next) => {
            setGeography(next);
            setPage(1);
          }}
        />
      </div>

      <Card className="px-0 py-0">
        {isLoading ? (
          <Skeleton className="p-6" />
        ) : isError || !data ? (
          error instanceof ApiError && error.status === 404 ? (
            <p className="p-6 text-sm text-neutral-500">Dark store management is not available on this server yet.</p>
          ) : (
            <ErrorState onRetry={() => void refetch()} />
          )
        ) : data.data.length === 0 ? (
          <p className="p-6 text-sm text-neutral-500">
            {geography.state_id || geography.district_id || geography.zone_id ? 'No dark stores in this location.' : 'No dark stores yet.'}
          </p>
        ) : (
          <>
            {/* Fits a 1366px laptop: fixed layout, wrapping cells, merged columns, one actions menu per row. */}
            <Table className="table-fixed">
              <THead>
                <THeadRow>
                  <THeadCell compact className="w-[34%]">Store</THeadCell>
                  <THeadCell compact className="w-[24%]">Location</THeadCell>
                  <THeadCell compact className="w-[16%]">Status</THeadCell>
                  <THeadCell compact className="w-[16%]">Staff &amp; orders</THeadCell>
                  <THeadCell compact className="w-14 text-right">
                    <span className="sr-only">Actions</span>
                  </THeadCell>
                </THeadRow>
              </THead>
              <TBody>
                {data.data.map((s) => (
                  <TRow key={s.id}>
                    <TCell compact>
                      <p className="font-semibold leading-snug text-neutral-900">{s.name}</p>
                      <p className="line-clamp-2 text-xs text-neutral-400" title={s.address ?? undefined}>
                        {s.address ?? '—'}
                      </p>
                    </TCell>
                    <TCell compact className="text-sm">
                      {s.zone || s.district || s.state ? (
                        <>
                          <p className="font-medium text-neutral-800">{s.zone?.name ?? 'No zone'}</p>
                          <p className="text-xs text-neutral-400">{[s.district?.name, s.state?.name].filter(Boolean).join(', ') || '—'}</p>
                        </>
                      ) : (
                        <span className="text-xs text-amber-600">Location not set</span>
                      )}
                    </TCell>
                    <TCell compact>
                      <div className="flex flex-col items-start gap-1">
                        <StatusBadge status={s.is_active === false ? 'inactive' : (s.status ?? 'active')} />
                        <Badge tone={s.store?.is_open ? 'success' : 'neutral'}>{s.store?.is_open ? 'Open' : 'Closed'}</Badge>
                      </div>
                    </TCell>
                    <TCell compact className="text-sm">
                      <p className="font-medium text-neutral-800">{s.staff_count ?? 0} staff</p>
                      <p className="text-xs text-neutral-400">{s.active_orders_count ?? 0} active orders</p>
                    </TCell>
                    <TCell compact className="text-right">
                      <Dropdown
                        trigger={
                          <Button size="sm" variant="outline" aria-label={`Actions for ${s.name}`} className="px-2">
                            <MoreHorizontal className="h-4 w-4" />
                          </Button>
                        }
                        items={rowActions(s)}
                      />
                    </TCell>
                  </TRow>
                ))}
              </TBody>
            </Table>
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </>
        )}
      </Card>

      <DarkStoreFormModal
        open={formOpen}
        onOpenChange={setFormOpen}
        store={editing}
        onSaved={() => void qc.invalidateQueries({ queryKey: ['admin-dark-stores'] })}
      />
      <StaffModal
        store={staffFor}
        onOpenChange={(open) => {
          if (!open) setStaffFor(null);
        }}
      />
    </>
  );
}
