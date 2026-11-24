import { useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Field, Input, Select } from '@/components/ui/input';
import { toast } from '@/components/ui/toast';
import { departmentsApi, staffApi } from '@/repositories/staff';
import type { StaffMember } from '@/repositories/staff';
import { errorMessage } from './task-badges';

/**
 * Create a staff account, or edit an existing one's login details (super
 * admin only): name, designation, mobile number, Staff ID, role, email and
 * password. A new account's Staff ID is generated (VKT-STF-0001) when left
 * blank.
 */
export function StaffAccountModal({
  open,
  staff,
  onClose,
}: {
  open: boolean;
  staff?: StaffMember | null;
  onClose: () => void;
}) {
  return (
    <Modal
      open={open}
      onOpenChange={(next) => !next && onClose()}
      title={staff ? 'Edit staff account' : 'Add staff'}
      description={staff ? `${staff.name} · ${staff.staff_code}` : 'Name, designation, mobile, Staff ID, role, email and password.'}
      wide
    >
      {open && <AccountForm staff={staff ?? null} onClose={onClose} />}
    </Modal>
  );
}

function AccountForm({ staff, onClose }: { staff: StaffMember | null; onClose: () => void }) {
  const qc = useQueryClient();
  const options = useQuery({ queryKey: ['admin-staff-options'], queryFn: staffApi.options, staleTime: 60_000 });
  const departments = useQuery({ queryKey: ['admin-staff-departments'], queryFn: departmentsApi.list, enabled: !staff });

  const [name, setName] = useState(staff?.name ?? '');
  const [designation, setDesignation] = useState(staff?.designation ?? '');
  const [phone, setPhone] = useState(staff?.phone ?? '');
  const [email, setEmail] = useState(staff?.email ?? '');
  const [password, setPassword] = useState('');
  const [roleId, setRoleId] = useState(String(staff?.roles[0]?.id ?? ''));
  const [code, setCode] = useState(staff?.employee_code ?? '');
  const [department, setDepartment] = useState('');
  const [error, setError] = useState<string | null>(null);

  const save = useMutation({
    mutationFn: () => {
      if (staff) {
        return staffApi.updateAccount(staff.id, {
          name: name.trim(),
          designation: designation.trim(),
          phone: phone.trim(),
          email: email.trim(),
          role_id: Number(roleId),
          employee_code: code.trim(),
          ...(password ? { password } : {}),
        });
      }

      return staffApi.createAccount({
        name: name.trim(),
        designation: designation.trim(),
        phone: phone.trim(),
        email: email.trim(),
        password,
        role_id: Number(roleId),
        employee_code: code.trim() || null,
        department_id: department ? Number(department) : null,
      });
    },
    onSuccess: (saved) => {
      toast(staff ? 'Staff account updated' : `Staff account created (${saved.staff_code})`);
      void qc.invalidateQueries({ queryKey: ['admin-staff'] });
      onClose();
    },
    onError: (err) => setError(errorMessage(err, 'Could not save the staff account')),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (!name.trim() || !designation.trim() || !phone.trim() || !email.trim() || !roleId) {
      return setError('Name, designation, mobile number, email and role are required.');
    }
    if (!/^\d{7,15}$/.test(phone.trim())) return setError('Enter a valid mobile number (digits only).');
    if (!staff && password.length < 8) return setError('Password must be at least 8 characters.');
    if (staff && password && password.length < 8) return setError('New password must be at least 8 characters.');
    if (staff && !code.trim()) return setError('Staff ID is required.');
    if (code.trim() && !/^[A-Za-z0-9_\-/]+$/.test(code.trim())) return setError('Staff ID may only use letters, numbers, - _ and /.');
    setError(null);
    save.mutate();
  };

  return (
    <form className="space-y-4" onSubmit={submit} noValidate>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Name" htmlFor="account-name" required>
          <Input id="account-name" value={name} maxLength={120} onChange={(e) => setName(e.target.value)} />
        </Field>
        <Field label="Designation" htmlFor="account-designation" required>
          <Input id="account-designation" value={designation} maxLength={120} onChange={(e) => setDesignation(e.target.value)} />
        </Field>
        <Field label="Mobile number" htmlFor="account-phone" required>
          <Input id="account-phone" inputMode="numeric" value={phone} maxLength={15} onChange={(e) => setPhone(e.target.value.replace(/\D/g, ''))} />
        </Field>
        <Field
          label="Staff ID"
          htmlFor="account-code"
          required={!!staff}
          hint={staff ? 'Must be unique.' : 'Leave blank to generate the next ID (VKT-STF-0001).'}
        >
          <Input id="account-code" value={code} maxLength={40} onChange={(e) => setCode(e.target.value)} />
        </Field>
        <Field label="Role" htmlFor="account-role" required>
          <Select id="account-role" value={roleId} onChange={(e) => setRoleId(e.target.value)}>
            <option value="">Select a role</option>
            {(options.data?.roles ?? []).map((role) => (
              <option key={role.id} value={role.id}>
                {role.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Email" htmlFor="account-email" required>
          <Input id="account-email" type="email" value={email} maxLength={190} onChange={(e) => setEmail(e.target.value)} />
        </Field>
        <Field
          label={staff ? 'New password' : 'Password'}
          htmlFor="account-password"
          required={!staff}
          hint={staff ? 'Leave blank to keep the current password. Changing it signs the staff member out.' : 'At least 8 characters.'}
        >
          <Input id="account-password" type="password" autoComplete="new-password" value={password} maxLength={100} onChange={(e) => setPassword(e.target.value)} />
        </Field>
        {!staff && (
          <Field label="Department / section" htmlFor="account-department">
            <Select id="account-department" value={department} onChange={(e) => setDepartment(e.target.value)}>
              <option value="">Not assigned</option>
              {(departments.data ?? [])
                .filter((d) => d.is_active)
                .map((d) => (
                  <option key={d.id} value={d.id}>
                    {d.name}
                  </option>
                ))}
            </Select>
          </Field>
        )}
      </div>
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
          {staff ? 'Save account' : 'Create staff account'}
        </Button>
      </div>
    </form>
  );
}
