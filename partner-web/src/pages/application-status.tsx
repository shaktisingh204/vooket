import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { CarTaxiFront, Bike, LogOut, RefreshCw, Hourglass } from 'lucide-react';
import { useAuthStore } from '@/store/authStore';
import { authApi, type PartnerRegistrationPayload } from '@/repositories/auth';
import { vehicleApi } from '@/repositories/driver';
import { ApiError } from '@/lib/api';
import { Button } from '@/components/ui/button';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { Field, Input, Select } from '@/components/ui/input';
import { StatusBadge } from '@/components/ui/status';
import { toast } from '@/components/ui/toast';
import { DocumentsSection } from '@/pages/profile';
import { cn } from '@/lib/utils';
import type { Driver, JobProfile } from '@/typings/models';

const STATUS_COPY: Record<string, { title: string; body: string }> = {
  pending: {
    title: 'Application under review',
    body: 'Our team is verifying your documents. Upload anything still missing below — you will be able to start working as soon as your profile is approved.',
  },
  rejected: {
    title: 'Application not approved',
    body: 'Your application was not approved. Fix the details below, upload any corrected documents and resubmit, or contact support for help.',
  },
  suspended: {
    title: 'Account suspended',
    body: 'Your account has been suspended. Contact support to resolve this before you can go online.',
  },
};

const PARTNER_VEHICLE_TYPES = ['bike', 'scooter', 'bicycle', 'car'] as const;

type ResubmitForm = {
  vehicle_type_id: string;
  vehicle_type: string;
  vehicle_number: string;
  vehicle_model: string;
  vehicle_color: string;
  license_number: string;
  license_expiry: string;
};

function initialForm(profile: JobProfile | null): ResubmitForm {
  const p = (profile ?? {}) as Partial<Driver> & { vehicle_type?: unknown };
  return {
    vehicle_type_id: p.vehicle_type_id != null ? String(p.vehicle_type_id) : '',
    vehicle_type: typeof p.vehicle_type === 'string' ? p.vehicle_type : '',
    vehicle_number: p.vehicle_number ?? '',
    vehicle_model: p.vehicle_model ?? '',
    vehicle_color: p.vehicle_color ?? '',
    license_number: p.license_number ?? '',
    license_expiry: p.license_expiry ? String(p.license_expiry).slice(0, 10) : '',
  };
}

/** Only send what the partner actually filled in; blanks would fail validation. */
function buildPayload(
  form: ResubmitForm,
  role: PartnerRegistrationPayload['role'],
): Partial<PartnerRegistrationPayload> {
  // `role` picks which profile to resubmit on an account holding both fleet roles.
  const payload: Partial<PartnerRegistrationPayload> = { role };
  const isDriver = role === 'driver';
  const text = (value: string) => value.trim();

  if (isDriver && form.vehicle_type_id) payload.vehicle_type_id = Number(form.vehicle_type_id);
  if (!isDriver && form.vehicle_type) payload.vehicle_type = form.vehicle_type;
  if (text(form.vehicle_number)) payload.vehicle_number = text(form.vehicle_number);
  if (text(form.vehicle_model)) payload.vehicle_model = text(form.vehicle_model);
  if (text(form.vehicle_color)) payload.vehicle_color = text(form.vehicle_color);
  if (text(form.license_number)) payload.license_number = text(form.license_number);
  if (form.license_expiry) payload.license_expiry = form.license_expiry;

  return payload;
}

export function ApplicationStatusPage() {
  const navigate = useNavigate();
  const { profile, role, user } = useAuthStore();
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState<ResubmitForm>(() => initialForm(profile));
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});

  const status = profile?.status ?? 'pending';
  const key = status.toLowerCase().replace(/\s+/g, '_');
  const copy = STATUS_COPY[key] ?? STATUS_COPY.pending;
  const isRejected = key === 'rejected';
  const canUploadDocuments = key === 'pending' || key === 'rejected';
  const isDriver = role === 'driver';
  const BrandIcon = isDriver ? CarTaxiFront : Bike;

  const vehicleTypes = useQuery({
    queryKey: ['vehicle-types'],
    queryFn: () => vehicleApi.list(),
    enabled: isRejected && isDriver,
  });

  const set = (field: keyof ResubmitForm, value: string) => {
    setForm((current) => ({ ...current, [field]: value }));
    setFieldErrors((current) => ({ ...current, [field]: '' }));
  };

  const reapply = async () => {
    setBusy(true);
    setFieldErrors({});
    try {
      await authApi.reapply(buildPayload(form, isDriver ? 'driver' : 'delivery_partner'));
      await useAuthStore.getState().refreshProfile();
      toast('Application resubmitted for review.');
    } catch (err) {
      if (err instanceof ApiError && err.errors) {
        setFieldErrors(Object.fromEntries(Object.entries(err.errors).map(([field, messages]) => [field, messages[0] ?? ''])));
      }
      toast(err instanceof Error ? err.message : 'Resubmit failed', 'error');
    } finally {
      setBusy(false);
    }
  };

  const logout = () => {
    useAuthStore.getState().logout();
    navigate('/login', { replace: true });
  };

  const fieldHint = (field: keyof ResubmitForm) =>
    fieldErrors[field] ? <span className="text-red-600">{fieldErrors[field]}</span> : undefined;

  return (
    <div className="flex min-h-dvh justify-center bg-ink-50 px-4 py-10">
      <div className={cn('w-full max-w-xl space-y-6', isDriver ? 'p-driver' : 'p-delivery')}>
        <div className="rounded-2xl border border-ink-100 bg-white p-8 shadow-card">
          <div className="mx-auto mb-5 flex h-14 w-14 items-center justify-center rounded-2xl bg-brand-600 text-white">
            <BrandIcon className="h-7 w-7" />
          </div>
          <div className="mb-3 flex items-center justify-center gap-2">
            <StatusBadge status={status === 'on_delivery' ? 'offline' : status} />
          </div>
          <h1 className="mb-2 text-center text-xl font-black text-neutral-900">{copy.title}</h1>
          <p className="mb-5 text-center text-sm leading-relaxed text-neutral-500">{copy.body}</p>

          {isRejected && profile?.rejection_reason && (
            <div className="mb-5 rounded-xl border border-red-100 bg-red-50 p-4">
              <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-red-600">Reason</p>
              <p className="text-sm text-red-800">{profile.rejection_reason}</p>
            </div>
          )}

          <div className="flex flex-col gap-2">
            {key === 'pending' && (
              <div className="flex items-center justify-center gap-2 text-sm font-medium text-neutral-500">
                <Hourglass className="h-4 w-4" /> We&apos;ll notify you here once reviewed
              </div>
            )}
            <Button variant="ghost" className="w-full text-red-600" onClick={logout}>
              <LogOut className="h-4 w-4" /> Sign out
            </Button>
          </div>

          {user && (
            <p className="mt-6 text-center text-xs text-neutral-400">
              Signed in as {user.name} ({user.email ?? user.phone})
            </p>
          )}
        </div>

        {canUploadDocuments && <DocumentsSection />}

        {isRejected && (
          <Card>
            <CardHeader className="px-0 pt-0">
              <CardTitle>Update your details</CardTitle>
            </CardHeader>
            <form
              className="space-y-4"
              onSubmit={(e) => {
                e.preventDefault();
                void reapply();
              }}
            >
              {isDriver ? (
                <Field label="Vehicle type" hint={fieldHint('vehicle_type_id')}>
                  <Select value={form.vehicle_type_id} onChange={(e) => set('vehicle_type_id', e.target.value)}>
                    <option value="">Select vehicle type</option>
                    {(vehicleTypes.data ?? []).map((v) => (
                      <option key={v.id} value={v.id}>
                        {v.name}
                      </option>
                    ))}
                  </Select>
                </Field>
              ) : (
                <Field label="Vehicle type" hint={fieldHint('vehicle_type')}>
                  <Select value={form.vehicle_type} onChange={(e) => set('vehicle_type', e.target.value)}>
                    <option value="">Select vehicle type</option>
                    {PARTNER_VEHICLE_TYPES.map((t) => (
                      <option key={t} value={t} className="capitalize">
                        {t}
                      </option>
                    ))}
                  </Select>
                </Field>
              )}
              <div className="grid gap-4 sm:grid-cols-2">
                <Field label="Vehicle number" hint={fieldHint('vehicle_number')}>
                  <Input value={form.vehicle_number} onChange={(e) => set('vehicle_number', e.target.value)} />
                </Field>
                <Field label="Colour" hint={fieldHint('vehicle_color')}>
                  <Input value={form.vehicle_color} onChange={(e) => set('vehicle_color', e.target.value)} />
                </Field>
              </div>
              <Field label="Vehicle model" hint={fieldHint('vehicle_model')}>
                <Input value={form.vehicle_model} onChange={(e) => set('vehicle_model', e.target.value)} />
              </Field>
              <div className="grid gap-4 sm:grid-cols-2">
                <Field label="Licence number" hint={fieldHint('license_number')}>
                  <Input value={form.license_number} onChange={(e) => set('license_number', e.target.value)} />
                </Field>
                <Field label="Licence expiry" hint={fieldHint('license_expiry')}>
                  <Input type="date" value={form.license_expiry} onChange={(e) => set('license_expiry', e.target.value)} />
                </Field>
              </div>
              <Button type="submit" className="w-full" disabled={busy}>
                <RefreshCw className="h-4 w-4" />
                {busy ? 'Resubmitting…' : 'Resubmit application'}
              </Button>
            </form>
          </Card>
        )}
      </div>
    </div>
  );
}
