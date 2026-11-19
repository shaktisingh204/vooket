import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { FileUp, Trash2 } from 'lucide-react';
import { Modal } from '@/components/ui/modal';
import { Field, Input, Select } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/controls';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { settingsApi, zonesApi } from '@/repositories/admin';
import { partnerOnboardingApi } from '@/repositories/adminTools';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';
import type { KycDocumentType, KycUpload } from '@/repositories/adminTools';

type Kind = 'delivery_partner' | 'driver';

export const KYC_TYPE_LABELS: Record<KycDocumentType, string> = {
  license: 'Driving licence',
  aadhar: 'Aadhaar',
  rc: 'Registration (RC)',
  insurance: 'Insurance',
  profile_photo: 'Profile photo',
};

const MAX_BYTES = 5 * 1024 * 1024;
const ACCEPTED = ['application/pdf', 'image/jpeg', 'image/png'];

type FormState = {
  name: string;
  email: string;
  phone: string;
  password: string;
  approve: boolean;
  vehicle_type: 'bike' | 'scooter' | 'bicycle' | 'car';
  vehicle_type_id: string;
  service_food: boolean;
  service_grocery: boolean;
  zone_id: string;
  vehicle_number: string;
  vehicle_model: string;
  vehicle_color: string;
  license_number: string;
  license_expiry: string;
  aadhar_number: string;
  pan_number: string;
  bank_account_name: string;
  bank_account_number: string;
  bank_ifsc: string;
  bank_name: string;
};

const EMPTY: FormState = {
  name: '',
  email: '',
  phone: '',
  password: '',
  approve: true,
  vehicle_type: 'bike',
  vehicle_type_id: '',
  service_food: true,
  service_grocery: false,
  zone_id: '',
  vehicle_number: '',
  vehicle_model: '',
  vehicle_color: '',
  license_number: '',
  license_expiry: '',
  aadhar_number: '',
  pan_number: '',
  bank_account_name: '',
  bank_account_number: '',
  bank_ifsc: '',
  bank_name: '',
};

/** Validates a picked KYC file the same way the server does (JPG/PNG/PDF, 5 MB; photo must be an image). */
export function kycFileProblem(type: KycDocumentType, file: File): string | null {
  if (!ACCEPTED.includes(file.type)) return 'Only PDF, JPG or PNG files are accepted.';
  if (file.size > MAX_BYTES) return 'Files must be 5 MB or smaller.';
  if (type === 'profile_photo' && file.type === 'application/pdf') return 'The profile photo must be a JPG or PNG image.';
  return null;
}

/** Pick a document type and file, building a list of KYC uploads. */
export function KycDocumentPicker({ value, onChange }: { value: KycUpload[]; onChange: (docs: KycUpload[]) => void }) {
  const [type, setType] = useState<KycDocumentType>('license');

  return (
    <div className="space-y-2">
      {value.length > 0 && (
        <ul className="divide-y divide-ink-100 rounded-xl border border-ink-100">
          {value.map((doc, i) => (
            <li key={`${doc.type}-${doc.file.name}-${i}`} className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
              <span className="min-w-0">
                <span className="font-medium text-neutral-900">{KYC_TYPE_LABELS[doc.type]}</span>
                <span className="block truncate text-xs text-neutral-400">
                  {doc.file.name} · {(doc.file.size / 1024).toFixed(0)} KB
                </span>
              </span>
              <button
                type="button"
                aria-label={`Remove ${doc.file.name}`}
                className="rounded p-1 text-red-500 hover:bg-red-50"
                onClick={() => onChange(value.filter((_, j) => j !== i))}
              >
                <Trash2 className="h-4 w-4" />
              </button>
            </li>
          ))}
        </ul>
      )}
      <div className="flex flex-wrap items-center gap-2">
        <Select className="w-48" value={type} onChange={(e) => setType(e.target.value as KycDocumentType)} aria-label="Document type">
          {(Object.keys(KYC_TYPE_LABELS) as KycDocumentType[]).map((t) => (
            <option key={t} value={t}>
              {KYC_TYPE_LABELS[t]}
            </option>
          ))}
        </Select>
        <label className="inline-flex h-10 cursor-pointer items-center gap-2 rounded-lg border border-dashed border-ink-300 px-3 text-sm font-medium text-neutral-700 hover:bg-ink-50">
          <FileUp className="h-4 w-4" /> Choose file
          <input
            type="file"
            accept="application/pdf,image/jpeg,image/png"
            className="hidden"
            onChange={(e) => {
              const file = e.target.files?.[0];
              e.target.value = '';
              if (!file) return;
              const problem = kycFileProblem(type, file);
              if (problem) {
                toast(problem, 'error');
                return;
              }
              if (value.length >= 10) {
                toast('Up to 10 documents per upload.', 'error');
                return;
              }
              onChange([...value, { type, file }]);
            }}
          />
        </label>
        <span className="text-xs text-neutral-400">PDF, JPG or PNG up to 5 MB. Stored privately.</span>
      </div>
    </div>
  );
}

interface OnboardPartnerModalProps {
  kind: Kind;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onCreated: (id: number) => void;
}

/**
 * Admin onboarding of a delivery partner or ride driver: account, vehicle,
 * KYC numbers, optional bank details and KYC document uploads. The admin can
 * approve the account straight away or leave it pending review.
 */
export function OnboardPartnerModal({ kind, open, onOpenChange, onCreated }: OnboardPartnerModalProps) {
  const [form, setForm] = useState<FormState>(EMPTY);
  const [documents, setDocuments] = useState<KycUpload[]>([]);
  const label = kind === 'driver' ? 'rider' : 'delivery partner';
  const profile = useAuthStore((s) => s.profile);
  const permModule = kind === 'driver' ? 'drivers' : 'delivery_partners';
  // Approving on the spot needs the same right as the review flow (server enforces it too).
  const canApprove = hasPermission(profile, `${permModule}.update`) || hasPermission(profile, `${permModule}.approve`);

  useEffect(() => {
    if (open) {
      setForm({ ...EMPTY, approve: canApprove });
      setDocuments([]);
    }
  }, [open, canApprove]);

  const { data: zones } = useQuery({
    queryKey: ['admin-zones-options'],
    queryFn: () => zonesApi.list({ per_page: 100 }),
    enabled: open && kind === 'delivery_partner',
  });
  const { data: vehicleTypes } = useQuery({
    queryKey: ['admin-vehicle-types'],
    queryFn: () => settingsApi.vehicleTypes(),
    enabled: open && kind === 'driver',
  });

  const set = <K extends keyof FormState>(key: K, value: FormState[K]) => setForm((f) => ({ ...f, [key]: value }));

  const save = useMutation({
    mutationFn: async () => {
      const common = {
        name: form.name.trim(),
        email: form.email.trim(),
        phone: form.phone.replace(/\D/g, ''),
        password: form.password,
        approve: canApprove && form.approve,
        vehicle_number: form.vehicle_number.trim().toUpperCase(),
        vehicle_model: form.vehicle_model.trim() || undefined,
        vehicle_color: form.vehicle_color.trim() || undefined,
        license_number: form.license_number.trim(),
        license_expiry: form.license_expiry,
        aadhar_number: form.aadhar_number.replace(/\s/g, ''),
        bank_account_name: form.bank_account_name.trim() || undefined,
        bank_account_number: form.bank_account_number.trim() || undefined,
        bank_ifsc: form.bank_ifsc.trim().toUpperCase() || undefined,
        bank_name: form.bank_name.trim() || undefined,
      };
      if (kind === 'driver') {
        return partnerOnboardingApi.createDriver(
          { ...common, vehicle_type_id: Number(form.vehicle_type_id), pan_number: form.pan_number.trim().toUpperCase() || undefined },
          documents
        );
      }
      const services = [form.service_food ? 'food' : null, form.service_grocery ? 'grocery' : null].filter(Boolean) as ('food' | 'grocery')[];
      return partnerOnboardingApi.createDeliveryPartner(
        { ...common, vehicle_type: form.vehicle_type, service_types: services, zone_id: Number(form.zone_id) },
        documents
      );
    },
    onSuccess: (created) => {
      toast(`${label[0].toUpperCase()}${label.slice(1)} onboarded`);
      onOpenChange(false);
      onCreated(created.id);
    },
    onError: (err) => {
      const first = err instanceof ApiError && err.errors ? Object.values(err.errors).flat()[0] : null;
      toast(first ?? (err instanceof Error ? err.message : 'Could not onboard'), 'error');
    },
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (kind === 'delivery_partner' && !form.service_food && !form.service_grocery) {
      toast('Pick at least one service (food or grocery).', 'error');
      return;
    }
    save.mutate();
  };

  const today = new Date().toISOString().slice(0, 10);

  return (
    <Modal open={open} onOpenChange={onOpenChange} wide title={`Add ${label}`} description="Create the account, vehicle and KYC record. They sign in with the phone or email and password you set.">
      <form className="space-y-5" onSubmit={submit}>
        <section>
          <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-neutral-500">Account</h3>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <Field label="Full name" required>
              <Input value={form.name} onChange={(e) => set('name', e.target.value)} required maxLength={255} />
            </Field>
            <Field label="Mobile number" required hint="10-digit number, used to sign in">
              <Input inputMode="numeric" value={form.phone} onChange={(e) => set('phone', e.target.value)} required minLength={7} maxLength={15} />
            </Field>
            <Field label="Email" required>
              <Input type="email" value={form.email} onChange={(e) => set('email', e.target.value)} required />
            </Field>
            <Field label="Initial password" required hint="At least 8 characters; share it securely">
              <Input type="password" autoComplete="new-password" minLength={8} value={form.password} onChange={(e) => set('password', e.target.value)} required />
            </Field>
          </div>
        </section>

        <section>
          <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-neutral-500">Vehicle &amp; service</h3>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            {kind === 'driver' ? (
              <Field label="Vehicle type" required>
                <Select value={form.vehicle_type_id} onChange={(e) => set('vehicle_type_id', e.target.value)} required>
                  <option value="">Select…</option>
                  {(vehicleTypes ?? []).filter((v) => v.is_active !== false).map((v) => (
                    <option key={v.id} value={v.id}>
                      {v.name}
                    </option>
                  ))}
                </Select>
              </Field>
            ) : (
              <>
                <Field label="Vehicle" required>
                  <Select value={form.vehicle_type} onChange={(e) => set('vehicle_type', e.target.value as FormState['vehicle_type'])}>
                    <option value="bike">Motorbike</option>
                    <option value="scooter">Scooter</option>
                    <option value="bicycle">Bicycle</option>
                    <option value="car">Car</option>
                  </Select>
                </Field>
                <Field label="Operating zone" required>
                  <Select value={form.zone_id} onChange={(e) => set('zone_id', e.target.value)} required>
                    <option value="">Select a zone…</option>
                    {(zones?.data ?? []).map((z) => (
                      <option key={z.id} value={z.id}>
                        {z.name}
                      </option>
                    ))}
                  </Select>
                </Field>
                <div className="flex items-center gap-6 sm:col-span-2">
                  <Switch checked={form.service_food} onChange={(v) => set('service_food', v)} label="Food delivery" />
                  <Switch checked={form.service_grocery} onChange={(v) => set('service_grocery', v)} label="Grocery delivery" />
                </div>
              </>
            )}
            <Field label="Vehicle number" required>
              <Input value={form.vehicle_number} onChange={(e) => set('vehicle_number', e.target.value)} required maxLength={20} placeholder="RJ14AB1234" />
            </Field>
            <Field label="Model">
              <Input value={form.vehicle_model} onChange={(e) => set('vehicle_model', e.target.value)} maxLength={100} />
            </Field>
            <Field label="Colour">
              <Input value={form.vehicle_color} onChange={(e) => set('vehicle_color', e.target.value)} maxLength={50} />
            </Field>
          </div>
        </section>

        <section>
          <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-neutral-500">Licence &amp; KYC</h3>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <Field label="Driving licence number" required>
              <Input value={form.license_number} onChange={(e) => set('license_number', e.target.value)} required maxLength={50} />
            </Field>
            <Field label="Licence valid until" required>
              <Input type="date" min={today} value={form.license_expiry} onChange={(e) => set('license_expiry', e.target.value)} required />
            </Field>
            <Field label="Aadhaar number" required>
              <Input inputMode="numeric" value={form.aadhar_number} onChange={(e) => set('aadhar_number', e.target.value)} required maxLength={20} />
            </Field>
            {kind === 'driver' && (
              <Field label="PAN">
                <Input value={form.pan_number} onChange={(e) => set('pan_number', e.target.value)} maxLength={20} />
              </Field>
            )}
          </div>
          <div className="mt-3">
            <KycDocumentPicker value={documents} onChange={setDocuments} />
          </div>
        </section>

        <section>
          <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-neutral-500">Payout bank (optional)</h3>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <Field label="Account holder">
              <Input value={form.bank_account_name} onChange={(e) => set('bank_account_name', e.target.value)} />
            </Field>
            <Field label="Bank">
              <Input value={form.bank_name} onChange={(e) => set('bank_name', e.target.value)} />
            </Field>
            <Field label="Account number">
              <Input inputMode="numeric" value={form.bank_account_number} onChange={(e) => set('bank_account_number', e.target.value)} maxLength={40} />
            </Field>
            <Field label="IFSC">
              <Input value={form.bank_ifsc} onChange={(e) => set('bank_ifsc', e.target.value)} maxLength={20} />
            </Field>
          </div>
        </section>

        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-ink-100 pt-4">
          {canApprove ? (
            <Switch
              checked={form.approve}
              onChange={(v) => set('approve', v)}
              label={form.approve ? 'Approve now (documents marked verified)' : 'Leave pending review'}
            />
          ) : (
            <span className="text-xs text-neutral-500">The account will be created pending review.</span>
          )}
          <div className="flex gap-2">
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={save.isPending}>
              {save.isPending ? 'Creating…' : `Create ${label}`}
            </Button>
          </div>
        </div>
      </form>
    </Modal>
  );
}
