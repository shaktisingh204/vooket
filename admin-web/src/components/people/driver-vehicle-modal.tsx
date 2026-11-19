import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { settingsApi } from '@/repositories/admin';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Field, Input, Select } from '@/components/ui/input';
import { toast } from '@/components/ui/toast';
import type { AdminDriverDetail } from '@/typings/models';

interface Props {
  driver: AdminDriverDetail;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}

/** Admin correction of a driver's vehicle; every change is audit-logged by the API. */
export function DriverVehicleModal({ driver, open, onOpenChange }: Props) {
  const qc = useQueryClient();
  const [form, setForm] = useState({ vehicle_type_id: '', vehicle_number: '', vehicle_model: '', vehicle_color: '' });

  useEffect(() => {
    if (!open) return;
    setForm({
      vehicle_type_id: String(driver.vehicle_type_id ?? driver.vehicle_type?.id ?? ''),
      vehicle_number: driver.vehicle_number ?? '',
      vehicle_model: driver.vehicle_model ?? '',
      vehicle_color: driver.vehicle_color ?? '',
    });
  }, [open, driver]);

  const types = useQuery({ queryKey: ['admin-vehicle-types'], queryFn: settingsApi.vehicleTypes, enabled: open });

  const save = useMutation({
    mutationFn: () =>
      settingsApi.updateDriverVehicle(driver.id, {
        vehicle_type_id: form.vehicle_type_id ? Number(form.vehicle_type_id) : undefined,
        vehicle_number: form.vehicle_number.trim(),
        vehicle_model: form.vehicle_model.trim() || null,
        vehicle_color: form.vehicle_color.trim() || null,
      }),
    onSuccess: () => {
      toast('Vehicle updated');
      void qc.invalidateQueries({ queryKey: ['admin-driver', driver.id] });
      void qc.invalidateQueries({ queryKey: ['admin-drivers'] });
      onOpenChange(false);
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Update failed', 'error'),
  });

  const set = (key: keyof typeof form, value: string) => setForm((f) => ({ ...f, [key]: value }));

  const onSubmit = (e: FormEvent) => {
    e.preventDefault();
    save.mutate();
  };

  return (
    <Modal open={open} onOpenChange={onOpenChange} title="Edit vehicle" description="Changes are recorded in the audit log.">
      <form className="space-y-4" onSubmit={onSubmit}>
        <Field label="Vehicle type" required>
          <Select value={form.vehicle_type_id} onChange={(e) => set('vehicle_type_id', e.target.value)} required>
            <option value="" disabled>
              Select type
            </option>
            {(types.data ?? []).map((t) => (
              <option key={t.id} value={t.id}>
                {t.name}
                {t.is_active ? '' : ' (inactive)'}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Vehicle number" required hint="Spaces and dashes are removed; must not belong to another driver.">
          <Input value={form.vehicle_number} onChange={(e) => set('vehicle_number', e.target.value)} required maxLength={20} />
        </Field>
        <Field label="Model">
          <Input value={form.vehicle_model} onChange={(e) => set('vehicle_model', e.target.value)} maxLength={100} />
        </Field>
        <Field label="Colour">
          <Input value={form.vehicle_color} onChange={(e) => set('vehicle_color', e.target.value)} maxLength={50} />
        </Field>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>
            Cancel
          </Button>
          <Button type="submit" disabled={save.isPending}>
            {save.isPending ? 'Saving…' : 'Save vehicle'}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
