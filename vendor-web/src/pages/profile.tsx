import { useState, useRef } from 'react';
import { Link } from 'react-router-dom';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { Building2, Landmark, IdCard, Image as ImageIcon, X, Clock, MapPinned } from 'lucide-react';
import { mapApi, outletsApi, profileApi } from '@/repositories/vendor';
import { useAuthStore } from '@/store/authStore';
import { PageHeader } from '@/components/ui/page-header';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { Input, Field, Textarea } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { StatusBadge } from '@/components/ui/status';
import { toast } from '@/components/ui/toast';
import { OutletLocationPicker } from '@/components/location/OutletLocationPicker';
import { GeographyPicker, type GeographyValue } from '@/components/location/GeographyPicker';

const BANK_KEYS = ['bank_account_name', 'bank_account_number', 'bank_ifsc', 'bank_name'] as const;

function ImageUploader({
  label,
  value,
  type,
  onChange,
}: {
  label: string;
  value: string;
  type: 'logo' | 'cover_image';
  onChange: (value: string) => void;
}) {
  const fileRef = useRef<HTMLInputElement>(null);
  const [uploading, setUploading] = useState(false);

  const handleFile = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    if (!file.type.startsWith('image/')) {
      toast('Please choose an image file', 'error');
      return;
    }
    if (file.size > 4 * 1024 * 1024) {
      toast('Image must be under 4 MB', 'error');
      return;
    }
    setUploading(true);
    try {
      const res = await profileApi.uploadImage(file, type);
      onChange(type === 'logo' ? res.logo ?? '' : res.cover_image ?? '');
      toast('Image uploaded');
    } catch (err) {
      toast(err instanceof Error ? err.message : 'Upload failed', 'error');
    } finally {
      setUploading(false);
    }
  };

  return (
    <Field label={label}>
      <div className="flex items-center gap-3">
        {value ? (
          <div className="relative">
            <img src={value} alt={label} className="h-16 w-16 rounded-xl border border-ink-100 object-cover" />
            <button
              type="button"
              title="Remove image"
              onClick={() => onChange('')}
              className="absolute -right-2 -top-2 flex h-5 w-5 items-center justify-center rounded-full bg-red-500 text-white shadow hover:bg-red-600"
            >
              <X className="h-3 w-3" />
            </button>
          </div>
        ) : (
          <div className="flex h-16 w-16 items-center justify-center rounded-xl border border-dashed border-ink-200 bg-ink-50 text-neutral-400">
            <ImageIcon className="h-5 w-5" />
          </div>
        )}
        <input ref={fileRef} type="file" accept="image/jpeg,image/png,image/webp,image/gif" className="hidden" onChange={handleFile} />
        <Button type="button" size="sm" variant="outline" disabled={uploading} onClick={() => fileRef.current?.click()}>
          {uploading ? 'Uploading…' : value ? 'Replace' : 'Upload'}
        </Button>
        {value && <p className="text-xs text-neutral-400">Removing clears the saved image.</p>}
      </div>
    </Field>
  );
}

export function ProfilePage() {
  const qc = useQueryClient();
  const { profile: stored } = useAuthStore();
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['vendor-profile'],
    queryFn: () => profileApi.me(),
  });

  const { data: mapsConfig } = useQuery({
    queryKey: ['maps-config'],
    queryFn: () => mapApi.config(),
    staleTime: 5 * 60 * 1000,
  });
  const publicKey = mapsConfig?.public_key ?? null;

  const vendor = data?.vendor ?? stored?.vendor;
  const [form, setForm] = useState<Record<string, string>>({});
  const hydrated = Object.keys(form).length > 0;
  const values = hydrated
    ? form
    : {
        business_name: vendor?.business_name ?? '',
        owner_name: vendor?.owner_name ?? '',
        email: vendor?.email ?? '',
        phone: vendor?.phone ?? '',
        address: vendor?.address ?? '',
        latitude: vendor?.latitude == null ? '' : String(vendor.latitude),
        longitude: vendor?.longitude == null ? '' : String(vendor.longitude),
        gst_number: vendor?.gst_number ?? '',
        pan_number: vendor?.pan_number ?? '',
        fssai_number: vendor?.fssai_number ?? '',
        logo: vendor?.logo ?? '',
        cover_image: vendor?.cover_image ?? '',
        bank_account_name: vendor?.bank_account_name ?? '',
        bank_account_number: vendor?.bank_account_number ?? '',
        bank_ifsc: vendor?.bank_ifsc ?? '',
        bank_name: vendor?.bank_name ?? '',
      };

  const isRestaurant = vendor?.vendor_type === 'restaurant';
  // A live (or suspended, previously live) store's zone is moved by an admin
  // only (the API ignores a pick).
  const geographyLocked = vendor?.status === 'approved' || vendor?.status === 'suspended' || Boolean(vendor?.approved_at);

  // State -> District -> Zone. Null until the vendor changes it.
  const [geography, setGeography] = useState<GeographyValue | null>(null);
  const geographyValues: GeographyValue = geography ?? {
    state_id: vendor?.state_id ?? null,
    district_id: vendor?.district_id ?? null,
    zone_id: vendor?.zone_id ?? null,
  };

  // The restaurant's preparation time and operating hours live on its outlet,
  // so load the saved values from the outlets endpoint.
  const { data: outlets } = useQuery({
    queryKey: ['vendor-outlets'],
    queryFn: () => outletsApi.list(),
    enabled: !!vendor && vendor.vendor_type === 'restaurant',
  });
  const restaurantOutlet = outlets?.find((o) => o.type === 'restaurant');

  const [schedule, setSchedule] = useState<Record<string, string> | null>(null);
  const [scheduleErrors, setScheduleErrors] = useState<Record<string, string>>({});

  // Opening hours (split shifts, holidays) are edited on the Hours & KYC page.
  const scheduleValues = schedule ?? {
    avg_prep_time_min: restaurantOutlet?.avg_prep_time_min
      ? String(Math.round(Number(restaurantOutlet.avg_prep_time_min)))
      : '20',
  };

  const setScheduleField = (key: string, value: string) => {
    setSchedule((prev) => ({ ...(prev ?? scheduleValues), [key]: value }));
    setScheduleErrors((prev) => ({ ...prev, [key]: '' }));
  };

  const validateSchedule = (): Record<string, string> => {
    const next: Record<string, string> = {};
    const minutes = Number(scheduleValues.avg_prep_time_min);

    if (!scheduleValues.avg_prep_time_min.trim() || !Number.isInteger(minutes) || minutes < 1 || minutes > 180) {
      next.avg_prep_time_min = 'Enter a whole number of minutes between 1 and 180.';
    }

    return next;
  };

  const handleSave = () => {
    if (isRestaurant) {
      const found = validateSchedule();
      setScheduleErrors(found);
      if (Object.keys(found).length > 0) {
        toast('Please fix the restaurant details', 'error');
        return;
      }
    }

    if (!geographyLocked && geography && geography.zone_id === null) {
      toast('Pick the state, district and zone where your business is', 'error');
      return;
    }

    const payload: Record<string, unknown> = hydrated ? { ...values } : {};
    // A changed FSSAI number must be the 14-digit licence customers see.
    if (typeof payload.fssai_number === 'string') {
      const fssai = payload.fssai_number.replace(/\s+/g, '');
      const current = String(vendor?.fssai_number ?? '').trim();
      if (payload.fssai_number.trim() !== current && fssai !== '' && !/^\d{14}$/.test(fssai)) {
        toast('The FSSAI licence number must be exactly 14 digits', 'error');
        return;
      }
      if (payload.fssai_number.trim() !== current && fssai !== '') payload.fssai_number = fssai;
    }
    // Business contact email/phone/FSSAI are optional; blank means "leave as is".
    for (const key of ['email', 'phone', 'fssai_number'] as const) {
      if (typeof payload[key] === 'string' && !(payload[key] as string).trim()) delete payload[key];
    }
    // Bank fields are only sent when they differ from the approved account: a
    // change waits for admin approval, so re-sending the same values (or a
    // blank field) must not touch it.
    let bankChanged = false;
    for (const key of BANK_KEYS) {
      if (!(key in payload)) continue;
      const next = String(payload[key] ?? '').trim();
      const current = String(vendor?.[key] ?? '').trim();
      if (!next || next === current) delete payload[key];
      else bankChanged = true;
    }
    if (geography && !geographyLocked) {
      payload.state_id = geography.state_id;
      payload.district_id = geography.district_id;
      payload.zone_id = geography.zone_id;
    }
    if (isRestaurant) {
      payload.avg_prep_time_min = Number(scheduleValues.avg_prep_time_min);
    }

    saveMutation.mutate({ payload, bankChanged });
  };

  // The first edit seeds the form from the loaded values so the other fields
  // keep their current contents instead of turning blank.
  const set = (k: string, v: string) => setForm((f) => ({ ...(Object.keys(f).length > 0 ? f : values), [k]: v }));

  const saveMutation = useMutation({
    mutationFn: ({ payload }: { payload: Record<string, unknown>; bankChanged: boolean }) => profileApi.update(payload),
    onSuccess: (saved, { bankChanged }) => {
      toast(
        bankChanged && saved?.pending_bank_change
          ? 'Profile updated. The new bank account will be used after admin approval.'
          : 'Profile updated'
      );
      setForm({});
      setSchedule(null);
      setGeography(null);
      void qc.invalidateQueries({ queryKey: ['vendor-profile'] });
      void qc.invalidateQueries({ queryKey: ['vendor-outlets'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Save failed', 'error'),
  });

  if (isLoading) return <Skeleton className="py-10" />;
  if (isError || !vendor) return <ErrorState onRetry={() => void refetch()} />;

  return (
    <>
      <PageHeader
        title="Profile & settings"
        description="Business information and payout details"
        actions={
          <div className="flex items-center gap-2">
            <StatusBadge status={vendor.status} />
            <Button onClick={handleSave} disabled={(!hydrated && !schedule && !geography) || saveMutation.isPending}>
              {saveMutation.isPending ? 'Saving…' : 'Save changes'}
            </Button>
          </div>
        }
      />

      <div className="grid gap-6 lg:grid-cols-2">
        <Card>
          <CardHeader className="px-0 pt-0">
            <CardTitle className="flex items-center gap-2">
              <Building2 className="h-4 w-4 text-brand-600" /> Business
            </CardTitle>
          </CardHeader>
          <div className="space-y-4">
            <Field label="Business name">
              <Input value={values.business_name} onChange={(e) => set('business_name', e.target.value)} />
            </Field>
            <Field label="Owner name">
              <Input value={values.owner_name} onChange={(e) => set('owner_name', e.target.value)} />
            </Field>
            <div className="grid gap-4 sm:grid-cols-2">
              <Field label="Business contact email">
                <Input type="email" value={values.email} onChange={(e) => set('email', e.target.value)} />
              </Field>
              <Field label="Business contact phone">
                <Input
                  type="tel"
                  inputMode="numeric"
                  value={values.phone}
                  onChange={(e) => set('phone', e.target.value.replace(/\D/g, '').slice(0, 15))}
                />
              </Field>
            </div>
            <Field label="Address">
              <Textarea rows={2} value={values.address} onChange={(e) => set('address', e.target.value)} />
            </Field>
            <OutletLocationPicker
              publicKey={publicKey}
              vendorType={vendor.vendor_type}
              latitude={values.latitude}
              longitude={values.longitude}
              address={values.address}
              onChange={set}
            />
            <div className="grid gap-4 sm:grid-cols-2">
              <Field label="GST number">
                <Input value={values.gst_number} onChange={(e) => set('gst_number', e.target.value)} />
              </Field>
              <Field label="PAN number">
                <Input value={values.pan_number} onChange={(e) => set('pan_number', e.target.value)} />
              </Field>
            </div>
            <Field
              label="FSSAI licence number (food only)"
              hint="14 digits. Shown to customers on your restaurant page as “FSSAI Lic. No.”."
            >
              <Input
                value={values.fssai_number}
                onChange={(e) => set('fssai_number', e.target.value)}
                inputMode="numeric"
                maxLength={20}
                placeholder="e.g. 22025010002429"
              />
            </Field>
            <ImageUploader label="Business logo" value={values.logo} type="logo" onChange={(v) => set('logo', v)} />
            <ImageUploader label="Cover image" value={values.cover_image} type="cover_image" onChange={(v) => set('cover_image', v)} />
          </div>
        </Card>

        <div className="space-y-6">
          <Card>
            <CardHeader className="px-0 pt-0">
              <CardTitle className="flex items-center gap-2">
                <MapPinned className="h-4 w-4 text-brand-600" /> Service location
              </CardTitle>
            </CardHeader>
            <p className="mb-3 text-xs text-neutral-400">
              {geographyLocked
                ? `Your ${isRestaurant ? 'restaurant' : 'store'} is live in this zone. To move it to another zone, contact Vooket support.`
                : `The state, district and zone your ${isRestaurant ? 'restaurant' : 'store'} serves. Customers in this zone can order from you.`}
            </p>
            <GeographyPicker
              value={geographyValues}
              disabled={geographyLocked}
              onChange={setGeography}
              service={isRestaurant ? 'food' : 'grocery'}
            />
          </Card>

          {isRestaurant && (
            <Card>
              <CardHeader className="px-0 pt-0">
                <CardTitle className="flex items-center gap-2">
                  <Clock className="h-4 w-4 text-brand-600" /> Restaurant details
                </CardTitle>
              </CardHeader>
              <div className="space-y-4">
                <Field
                  label="Average Food Preparation Time"
                  hint="How long your kitchen typically takes to prepare an order before it is ready for pickup."
                >
                  <Input
                    type="number"
                    min={1}
                    max={180}
                    step={1}
                    inputMode="numeric"
                    value={scheduleValues.avg_prep_time_min}
                    onChange={(e) => setScheduleField('avg_prep_time_min', e.target.value)}
                    placeholder="20"
                  />
                  {scheduleErrors.avg_prep_time_min && (
                    <span className="mt-1.5 block text-xs font-medium text-red-500">
                      {scheduleErrors.avg_prep_time_min}
                    </span>
                  )}
                </Field>
                <p className="text-xs text-neutral-500">
                  Opening hours, split shifts and holidays are set on the{' '}
                  <Link to="/store-settings" className="font-medium text-brand-700 hover:underline">
                    Hours &amp; KYC
                  </Link>{' '}
                  page.
                </p>
              </div>
            </Card>
          )}

          <Card>
            <CardHeader className="px-0 pt-0">
              <CardTitle className="flex items-center gap-2">
                <Landmark className="h-4 w-4 text-brand-600" /> Payout bank details
              </CardTitle>
            </CardHeader>
            {vendor.pending_bank_change && (
              <div className="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" role="status">
                <p className="font-semibold">Change pending admin approval</p>
                <p className="mt-0.5 text-xs text-amber-800">
                  New account {vendor.pending_bank_change.requested.bank_account_number ?? ''}
                  {vendor.pending_bank_change.requested.bank_ifsc ? ` · ${vendor.pending_bank_change.requested.bank_ifsc}` : ''}
                  {vendor.pending_bank_change.requested.bank_name ? ` · ${vendor.pending_bank_change.requested.bank_name}` : ''}.
                  Payouts keep going to the account below until an admin approves it.
                </p>
              </div>
            )}
            {!vendor.pending_bank_change && vendor.last_rejected_bank_change && (
              <div className="mb-4 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800" role="status">
                <p className="font-semibold">Your last bank account change was not approved</p>
                {vendor.last_rejected_bank_change.review_note && (
                  <p className="mt-0.5 text-xs">Reason: {vendor.last_rejected_bank_change.review_note}</p>
                )}
              </div>
            )}
            {vendor.bank_account_number && (
              <p className="mb-3 text-xs text-neutral-500">
                Showing your approved account. Changing it needs admin approval before payouts use the new account.
              </p>
            )}
            <div className="space-y-4">
              <Field label="Account name">
                <Input value={values.bank_account_name} onChange={(e) => set('bank_account_name', e.target.value)} />
              </Field>
              <Field label="Account number">
                <Input value={values.bank_account_number} onChange={(e) => set('bank_account_number', e.target.value)} />
              </Field>
              <div className="grid gap-4 sm:grid-cols-2">
                <Field label="IFSC">
                  <Input value={values.bank_ifsc} onChange={(e) => set('bank_ifsc', e.target.value.toUpperCase())} className="font-mono uppercase" />
                </Field>
                <Field label="Bank name">
                  <Input value={values.bank_name} onChange={(e) => set('bank_name', e.target.value)} />
                </Field>
              </div>
            </div>
          </Card>

          <Card>
            <CardHeader className="px-0 pt-0">
              <CardTitle className="flex items-center gap-2">
                <IdCard className="h-4 w-4 text-brand-600" /> Account
              </CardTitle>
            </CardHeader>
            <div className="space-y-3 text-sm">
              <div className="flex justify-between border-b border-ink-100 pb-2">
                <span className="text-neutral-500">Email</span>
                <span className="font-medium text-neutral-900">{data?.email ?? ''}</span>
              </div>
              <div className="flex justify-between border-b border-ink-100 pb-2">
                <span className="text-neutral-500">Phone</span>
                <span className="font-medium text-neutral-900">{data?.phone ?? '—'}</span>
              </div>
              <div className="flex justify-between border-b border-ink-100 pb-2">
                <span className="text-neutral-500">Business type</span>
                <span className="font-medium capitalize text-neutral-900">{vendor.vendor_type}</span>
              </div>
              <div className="flex justify-between">
                <span className="text-neutral-500">Platform commission</span>
                <span className="font-medium text-neutral-900">{Number(vendor.commission_rate)}%</span>
              </div>
            </div>
          </Card>
        </div>
      </div>
    </>
  );
}