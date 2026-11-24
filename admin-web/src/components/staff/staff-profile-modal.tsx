import { useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Field, Input, Select, Textarea } from '@/components/ui/input';
import { toast } from '@/components/ui/toast';
import { departmentsApi, staffApi } from '@/repositories/staff';
import type { StaffMember } from '@/repositories/staff';
import { useAuthStore } from '@/store/authStore';
import { errorMessage } from './task-badges';
import { isSuperAdmin } from './staff-meta';

/** Department, staff ID, designation and responsibilities of one staff member. */
export function StaffProfileModal({ staff, onClose }: { staff: StaffMember | null; onClose: () => void }) {
  return (
    <Modal open={staff !== null} onOpenChange={(open) => !open && onClose()} title="Staff details" description={staff?.name}>
      {staff && <ProfileForm staff={staff} onClose={onClose} />}
    </Modal>
  );
}

function ProfileForm({ staff, onClose }: { staff: StaffMember; onClose: () => void }) {
  const qc = useQueryClient();
  const canEditCode = isSuperAdmin(useAuthStore((s) => s.profile));
  const departments = useQuery({ queryKey: ['admin-staff-departments'], queryFn: departmentsApi.list });
  const [department, setDepartment] = useState(String(staff.department?.id ?? ''));
  const [code, setCode] = useState(staff.employee_code ?? '');
  const [designation, setDesignation] = useState(staff.designation ?? '');
  const [responsibilities, setResponsibilities] = useState(staff.responsibilities.join('\n'));
  const [error, setError] = useState<string | null>(null);

  const save = useMutation({
    mutationFn: () =>
      staffApi.updateProfile(staff.id, {
        department_id: department ? Number(department) : null,
        // Only a super admin may change the Staff ID; others never send it.
        ...(canEditCode && code.trim() !== (staff.employee_code ?? '') ? { employee_code: code.trim() } : {}),
        designation: designation.trim() || null,
        responsibilities: responsibilities
          .split('\n')
          .map((line) => line.trim())
          .filter(Boolean),
      }),
    onSuccess: () => {
      toast('Staff details saved');
      void qc.invalidateQueries({ queryKey: ['admin-staff'] });
      void qc.invalidateQueries({ queryKey: ['admin-staff-departments'] });
      onClose();
    },
    onError: (err) => setError(errorMessage(err, 'Could not save the staff details')),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (canEditCode && !code.trim()) return setError('Staff ID is required.');
    if (code.trim() && !/^[A-Za-z0-9_\-/]+$/.test(code.trim())) return setError('Staff ID may only use letters, numbers, - _ and /.');
    setError(null);
    save.mutate();
  };

  return (
    <form className="space-y-4" onSubmit={submit} noValidate>
      <Field label="Department / section" htmlFor="staff-department">
        <Select id="staff-department" value={department} onChange={(e) => setDepartment(e.target.value)}>
          <option value="">Not assigned</option>
          {(departments.data ?? [])
            .filter((d) => d.is_active || String(d.id) === department)
            .map((d) => (
              <option key={d.id} value={d.id}>
                {d.name}
              </option>
            ))}
        </Select>
      </Field>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Staff ID" htmlFor="staff-code" hint={canEditCode ? 'Unique, for example VKT-STF-0001.' : 'Only a super admin can change the Staff ID.'}>
          <Input id="staff-code" value={code} maxLength={40} disabled={!canEditCode} onChange={(e) => setCode(e.target.value)} />
        </Field>
        <Field label="Designation" htmlFor="staff-designation">
          <Input id="staff-designation" value={designation} maxLength={120} onChange={(e) => setDesignation(e.target.value)} />
        </Field>
      </div>
      <Field label="Responsibilities" htmlFor="staff-responsibilities" hint="One per line.">
        <Textarea id="staff-responsibilities" rows={4} value={responsibilities} onChange={(e) => setResponsibilities(e.target.value)} />
      </Field>
      {error && (
        <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
          {error}
        </p>
      )}
      <div className="flex justify-end gap-2">
        <Button type="button" variant="outline" onClick={onClose}>
          Cancel
        </Button>
        <Button type="submit" loading={save.isPending}>
          Save
        </Button>
      </div>
    </form>
  );
}
