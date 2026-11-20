import { useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Trash2 } from 'lucide-react';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/controls';
import { Skeleton } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { departmentsApi } from '@/repositories/staff';
import { errorMessage } from './task-badges';

/** Manage the staff departments / sections list. */
export function DepartmentsModal({
  open,
  onOpenChange,
  canEdit,
  canDelete = false,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  canEdit: boolean;
  /** Deleting needs `staff.delete`; editing (add / activate) `staff.update`. */
  canDelete?: boolean;
}) {
  return (
    <Modal open={open} onOpenChange={onOpenChange} title="Departments" description="Sections staff and tasks belong to. Deactivate a department that is still in use instead of deleting it.">
      {open && <Departments canEdit={canEdit} canDelete={canDelete} />}
    </Modal>
  );
}

function Departments({ canEdit, canDelete }: { canEdit: boolean; canDelete: boolean }) {
  const qc = useQueryClient();
  const { data, isLoading } = useQuery({ queryKey: ['admin-staff-departments'], queryFn: departmentsApi.list });
  const [name, setName] = useState('');
  const [error, setError] = useState<string | null>(null);

  const invalidate = () => {
    void qc.invalidateQueries({ queryKey: ['admin-staff-departments'] });
    void qc.invalidateQueries({ queryKey: ['admin-staff-options'] });
  };

  const create = useMutation({
    mutationFn: () => departmentsApi.create({ name: name.trim() }),
    onSuccess: () => {
      toast('Department added');
      setName('');
      setError(null);
      invalidate();
    },
    onError: (err) => setError(errorMessage(err, 'Could not add the department')),
  });

  const toggle = useMutation({
    mutationFn: ({ id, is_active }: { id: number; is_active: boolean }) => departmentsApi.update(id, { is_active }),
    onSuccess: invalidate,
    onError: (err) => setError(errorMessage(err, 'Could not update the department')),
  });

  const remove = useMutation({
    mutationFn: (id: number) => departmentsApi.remove(id),
    onSuccess: () => {
      toast('Department deleted');
      invalidate();
    },
    onError: (err) => setError(errorMessage(err, 'Could not delete the department')),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (name.trim().length < 2) return setError('Enter a department name.');
    create.mutate();
  };

  if (isLoading) return <Skeleton rows={5} />;

  return (
    <div className="space-y-4">
      <ul className="divide-y divide-ink-100 rounded-xl border border-ink-100">
        {(data ?? []).map((d) => (
          <li key={d.id} className="flex items-center gap-3 px-3 py-2.5">
            <div className="min-w-0 flex-1">
              <p className={`text-sm font-medium ${d.is_active ? 'text-neutral-900' : 'text-neutral-400 line-through'}`}>{d.name}</p>
              <p className="text-xs text-neutral-400">
                {d.staff_count ?? 0} staff · {d.open_tasks ?? 0} open tasks
              </p>
            </div>
            {canEdit && <Switch checked={d.is_active} onChange={(is_active) => toggle.mutate({ id: d.id, is_active })} disabled={toggle.isPending} />}
            {canDelete && (
              <button
                type="button"
                aria-label={`Delete ${d.name}`}
                className="rounded-lg p-1.5 text-neutral-400 hover:bg-red-50 hover:text-red-600"
                disabled={remove.isPending}
                onClick={() => {
                  if (window.confirm(`Delete the ${d.name} department?`)) remove.mutate(d.id);
                }}
              >
                <Trash2 className="h-4 w-4" />
              </button>
            )}
          </li>
        ))}
      </ul>
      {canEdit && (
        <form className="flex gap-2" onSubmit={submit} noValidate>
          <Input aria-label="New department name" value={name} maxLength={80} onChange={(e) => setName(e.target.value)} placeholder="New department, e.g. Fleet" />
          <Button type="submit" loading={create.isPending}>
            Add
          </Button>
        </form>
      )}
      {error && (
        <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
          {error}
        </p>
      )}
    </div>
  );
}
