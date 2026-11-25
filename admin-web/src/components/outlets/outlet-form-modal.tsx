import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { Modal } from '@/components/ui/modal';
import { Field, Input, Select, Textarea } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/controls';
import { LocationPicker } from '@/components/maps/LocationPicker';
import { EMPTY_GEOGRAPHY, GeographySelects, type GeographyValue } from '@/components/stores/GeographySelects';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { vendorsApi } from '@/repositories/admin';
import { outletsApi } from '@/repositories/management';
import type { OutletPayload } from '@/repositories/management';
import type { AdminRestaurant, AdminStore } from '@/typings/models';

type Kind = 'restaurant' | 'grocery';

/** Store types an outlet form offers. Dark stores have their own admin-only page. */
export const STORE_TYPE_OPTIONS = [
  { value: 'supermarket', label: 'Supermarket' },
  { value: 'local', label: 'Local store' },
  { value: 'convenience', label: 'Convenience store' },
  { value: 'specialty', label: 'Speciality store' },
  { value: 'pharmacy', label: 'Pharmacy' },
];

interface OutletFormModalProps {
  kind: Kind;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Present when editing an existing outlet. */
  outlet?: AdminRestaurant | AdminStore | null;
  onSaved: () => void;
}

type FormState = {
  name: string;
  description: string;
  address: string;
  latitude: string;
  longitude: string;
  phone: string;
  opens_at: string;
  closes_at: string;
  min_order_amount: string;
  delivery_fee: string;
  cuisine_type: string;
  avg_prep_time_min: string;
  fssai_license_number: string;
  store_type: string;
  is_open: boolean;
  is_featured: boolean;
  owner: 'new' | 'existing';
  vendor_id: string;
  business_name: string;
  owner_name: string;
  email: string;
  vendor_phone: string;
  password: string;
  commission_rate: string;
  referral_code: string;
};

const EMPTY: FormState = {
  name: '',
  description: '',
  address: '',
  latitude: '',
  longitude: '',
  phone: '',
  opens_at: '',
  closes_at: '',
  min_order_amount: '',
  delivery_fee: '',
  cuisine_type: '',
  avg_prep_time_min: '',
  fssai_license_number: '',
  store_type: 'supermarket',
  is_open: false,
  is_featured: false,
  owner: 'new',
  vendor_id: '',
  business_name: '',
  owner_name: '',
  email: '',
  vendor_phone: '',
  password: '',
  commission_rate: '',
  referral_code: '',
};

const num = (v: string): number | null => (v.trim() === '' ? null : Number(v));
const str = (v: unknown): string => (v === null || v === undefined ? '' : String(v));
const hhmm = (v: unknown): string => str(v).slice(0, 5);

export function OutletFormModal({ kind, open, onOpenChange, outlet, onSaved }: OutletFormModalProps) {
  const editing = Boolean(outlet);
  const [form, setForm] = useState<FormState>(EMPTY);
  const [geography, setGeography] = useState<GeographyValue>(EMPTY_GEOGRAPHY);
  const label = kind === 'restaurant' ? 'restaurant' : 'store';

  useEffect(() => {
    if (!open) return;
    if (!outlet) {
      setForm(EMPTY);
      setGeography(EMPTY_GEOGRAPHY);
      return;
    }
    setGeography({
      state_id: outlet.state_id ?? null,
      district_id: outlet.district_id ?? null,
      zone_id: outlet.zone_id ?? null,
    });
    const o = outlet as AdminRestaurant & AdminStore & { latitude?: unknown; longitude?: unknown; opens_at?: unknown; closes_at?: unknown };
    setForm({
      ...EMPTY,
      name: o.name ?? '',
      description: str(o.description),
      address: str(o.address),
      latitude: str(o.latitude),
      longitude: str(o.longitude),
      phone: str(o.phone),
      opens_at: hhmm(o.opens_at),
      closes_at: hhmm(o.closes_at),
      min_order_amount: str(o.min_order_amount),
      delivery_fee: str(o.delivery_fee),
      cuisine_type: str(o.cuisine_type),
      avg_prep_time_min: str(o.avg_prep_time_min),
      fssai_license_number: str((o as { fssai_license_number?: string | null }).fssai_license_number),
      store_type: str(o.store_type) || 'supermarket',
      is_open: Boolean(o.is_open),
      is_featured: Boolean(o.is_featured),
    });
  }, [open, outlet]);

  const vendorType = kind === 'restaurant' ? 'restaurant' : 'grocery';
  const { data: vendors } = useQuery({
    queryKey: ['admin-vendors-for-outlet', vendorType],
    queryFn: () => vendorsApi.list({ per_page: 100, status: 'approved' }),
    enabled: open && !editing && form.owner === 'existing',
  });
  const vendorOptions = (vendors?.data ?? []).filter((v) => v.vendor_type === vendorType);

  const save = useMutation({
    mutationFn: async () => {
      const body: OutletPayload = {
        name: form.name.trim(),
        description: form.description.trim() || null,
        address: form.address.trim() || null,
        latitude: num(form.latitude),
        longitude: num(form.longitude),
        phone: form.phone.trim() || null,
        opens_at: form.opens_at || null,
        closes_at: form.closes_at || null,
        min_order_amount: num(form.min_order_amount),
        delivery_fee: num(form.delivery_fee),
        is_open: form.is_open,
        is_featured: form.is_featured,
        state_id: geography.state_id,
        district_id: geography.district_id,
        zone_id: geography.zone_id,
      };
      if (kind === 'restaurant') {
        body.cuisine_type = form.cuisine_type.trim() || null;
        body.avg_prep_time_min = num(form.avg_prep_time_min);
        const fssai = form.fssai_license_number.replace(/\s+/g, '');
        // A new outlet left blank starts with the vendor's KYC licence.
        if (fssai || editing) body.fssai_license_number = fssai || null;
      } else {
        body.store_type = form.store_type.trim() || null;
      }

      if (outlet) {
        return kind === 'restaurant' ? outletsApi.updateRestaurant(outlet.id, body) : outletsApi.updateStore(outlet.id, body);
      }

      if (form.owner === 'existing') {
        body.vendor_id = Number(form.vendor_id);
      } else {
        body.vendor = {
          business_name: form.business_name.trim() || form.name.trim(),
          owner_name: form.owner_name.trim(),
          email: form.email.trim(),
          phone: form.vendor_phone.trim(),
          password: form.password,
          commission_rate: num(form.commission_rate),
          ...(form.referral_code.trim() ? { referral_code: form.referral_code.trim().toUpperCase() } : {}),
        };
      }
      return kind === 'restaurant' ? outletsApi.createRestaurant(body) : outletsApi.createStore(body);
    },
    onSuccess: () => {
      toast(editing ? `${label[0].toUpperCase()}${label.slice(1)} updated` : `${label[0].toUpperCase()}${label.slice(1)} created`);
      onSaved();
      onOpenChange(false);
    },
    onError: (err) => {
      const fieldErrors = err instanceof ApiError && err.errors ? Object.values(err.errors).flat()[0] : null;
      toast(fieldErrors ?? (err instanceof Error ? err.message : 'Save failed'), 'error');
    },
  });

  const set = <K extends keyof FormState>(key: K, value: FormState[K]) => setForm((f) => ({ ...f, [key]: value }));
  const onSubmit = (e: FormEvent) => {
    e.preventDefault();
    save.mutate();
  };

  return (
    <Modal open={open} onOpenChange={onOpenChange} wide title={editing ? `Edit ${label}` : `Add ${label}`}>
      <form className="space-y-4" onSubmit={onSubmit}>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field label="Name" required className="sm:col-span-2">
            <Input value={form.name} onChange={(e) => set('name', e.target.value)} required maxLength={255} />
          </Field>
          {kind === 'restaurant' ? (
            <>
              <Field label="Cuisine">
                <Input value={form.cuisine_type} onChange={(e) => set('cuisine_type', e.target.value)} placeholder="North Indian, Chinese" />
              </Field>
              <Field label="Avg. prep time (min)">
                <Input type="number" min={1} max={240} value={form.avg_prep_time_min} onChange={(e) => set('avg_prep_time_min', e.target.value)} />
              </Field>
              <Field label="FSSAI licence number" hint="14 digits, shown on the restaurant page. Blank on a new outlet uses the vendor's KYC number." className="sm:col-span-2">
                <Input
                  value={form.fssai_license_number}
                  onChange={(e) => set('fssai_license_number', e.target.value)}
                  inputMode="numeric"
                  pattern="[0-9 ]{14,20}"
                  maxLength={20}
                  placeholder="22025010002429"
                />
              </Field>
            </>
          ) : (
            <Field label="Store type" className="sm:col-span-2">
              <Select value={form.store_type} onChange={(e) => set('store_type', e.target.value)}>
                {/* Dark stores are created on the admin-only Dark stores page. */}
                {STORE_TYPE_OPTIONS.map((o) => (
                  <option key={o.value} value={o.value}>
                    {o.label}
                  </option>
                ))}
              </Select>
            </Field>
          )}
          <Field label="Description" className="sm:col-span-2">
            <Textarea rows={2} value={form.description} onChange={(e) => set('description', e.target.value)} />
          </Field>
          <GeographySelects variant="form" required className="sm:col-span-2" value={geography} onChange={setGeography} />
          <Field label="Address" className="sm:col-span-2">
            <Input value={form.address} onChange={(e) => set('address', e.target.value)} />
          </Field>
          <div className="sm:col-span-2">
            <span className="mb-1.5 block text-sm font-medium text-neutral-700">Location on map</span>
            <LocationPicker
              latitude={form.latitude}
              longitude={form.longitude}
              onChange={(p) => setForm((f) => ({ ...f, latitude: p.latitude, longitude: p.longitude }))}
              onAddress={(address) => set('address', address)}
            />
          </div>
          <Field label="Outlet phone">
            <Input value={form.phone} onChange={(e) => set('phone', e.target.value)} />
          </Field>
          <div className="grid grid-cols-2 gap-3">
            <Field label="Opens at">
              <Input type="time" value={form.opens_at} onChange={(e) => set('opens_at', e.target.value)} />
            </Field>
            <Field label="Closes at">
              <Input type="time" value={form.closes_at} onChange={(e) => set('closes_at', e.target.value)} />
            </Field>
          </div>
          <Field label="Min. order amount">
            <Input type="number" min={0} step="0.01" value={form.min_order_amount} onChange={(e) => set('min_order_amount', e.target.value)} />
          </Field>
          <Field label="Delivery fee">
            <Input type="number" min={0} step="0.01" value={form.delivery_fee} onChange={(e) => set('delivery_fee', e.target.value)} />
          </Field>
          <div className="flex items-center gap-6 sm:col-span-2">
            <Switch checked={form.is_open} onChange={(v) => set('is_open', v)} label="Open now" />
            <Switch checked={form.is_featured} onChange={(v) => set('is_featured', v)} label="Featured" />
          </div>
        </div>

        {!editing && (
          <div className="space-y-3 rounded-xl border border-ink-100 p-4">
            <div className="flex flex-wrap items-center gap-4 text-sm">
              <label className="flex items-center gap-2">
                <input type="radio" checked={form.owner === 'new'} onChange={() => set('owner', 'new')} /> New vendor account
              </label>
              <label className="flex items-center gap-2">
                <input type="radio" checked={form.owner === 'existing'} onChange={() => set('owner', 'existing')} /> Existing vendor
              </label>
            </div>
            {form.owner === 'existing' ? (
              <Field label="Vendor" required>
                <Select value={form.vendor_id} onChange={(e) => set('vendor_id', e.target.value)} required>
                  <option value="">Select an approved {vendorType} vendor…</option>
                  {vendorOptions.map((v) => (
                    <option key={v.id} value={v.id}>
                      {v.business_name} (#{v.id})
                    </option>
                  ))}
                </Select>
              </Field>
            ) : (
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <Field label="Business name" hint="Defaults to the outlet name">
                  <Input value={form.business_name} onChange={(e) => set('business_name', e.target.value)} />
                </Field>
                <Field label="Owner name" required>
                  <Input value={form.owner_name} onChange={(e) => set('owner_name', e.target.value)} required />
                </Field>
                <Field label="Login email" required>
                  <Input type="email" value={form.email} onChange={(e) => set('email', e.target.value)} required />
                </Field>
                <Field label="Owner phone" required>
                  <Input value={form.vendor_phone} onChange={(e) => set('vendor_phone', e.target.value)} required />
                </Field>
                <Field label="Initial password" required hint="At least 8 characters">
                  <Input type="password" minLength={8} value={form.password} onChange={(e) => set('password', e.target.value)} required autoComplete="new-password" />
                </Field>
                <Field label="Commission %" hint="Blank uses the platform default">
                  <Input type="number" min={0} max={100} step="0.01" value={form.commission_rate} onChange={(e) => set('commission_rate', e.target.value)} />
                </Field>
                <Field label="Referral code" hint="Optional: code of the vendor, delivery partner or rider who referred them">
                  <Input value={form.referral_code} maxLength={20} onChange={(e) => set('referral_code', e.target.value)} autoComplete="off" />
                </Field>
              </div>
            )}
          </div>
        )}

        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
            Cancel
          </Button>
          <Button type="submit" disabled={save.isPending || !form.name.trim() || geography.zone_id === null}>
            {save.isPending ? 'Saving…' : editing ? 'Save changes' : `Create ${label}`}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
