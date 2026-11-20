import { useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Field, Input, Select, Textarea } from '@/components/ui/input';
import { toast } from '@/components/ui/toast';
import { staffApi, staffTasksApi, TASK_PRIORITIES } from '@/repositories/staff';
import type { StaffTask, TaskPayload, TaskPriority } from '@/repositories/staff';
import { PRIORITY_LABELS, fromLocalInput, toLocalInput } from './staff-meta';
import { errorMessage } from './task-badges';

interface TaskFormModalProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Edit this task; omitted to assign a new one. */
  task?: StaffTask | null;
  /** Preselect the assignee when assigning from a staff member's page. */
  defaultAssignee?: number | null;
  onSaved?: (task: StaffTask) => void;
}

/** Assign a new task to a staff member, or edit one (managers only). */
export function TaskFormModal({ open, onOpenChange, task, defaultAssignee, onSaved }: TaskFormModalProps) {
  return (
    <Modal open={open} onOpenChange={onOpenChange} title={task ? `Edit ${task.task_number}` : 'Assign a task'} wide>
      {open && <TaskForm task={task ?? null} defaultAssignee={defaultAssignee ?? null} onClose={() => onOpenChange(false)} onSaved={onSaved} />}
    </Modal>
  );
}

function TaskForm({
  task,
  defaultAssignee,
  onClose,
  onSaved,
}: {
  task: StaffTask | null;
  defaultAssignee: number | null;
  onClose: () => void;
  onSaved?: (task: StaffTask) => void;
}) {
  const qc = useQueryClient();
  const options = useQuery({ queryKey: ['admin-staff-options'], queryFn: staffApi.options, staleTime: 60_000 });
  const [title, setTitle] = useState(task?.title ?? '');
  const [description, setDescription] = useState(task?.description ?? '');
  const [assignee, setAssignee] = useState(String(task?.assigned_to ?? defaultAssignee ?? ''));
  const [department, setDepartment] = useState(String(task?.department_id ?? ''));
  const [priority, setPriority] = useState<TaskPriority>(task?.priority ?? 'medium');
  const [due, setDue] = useState(toLocalInput(task?.due_at));
  const [error, setError] = useState<string | null>(null);

  const save = useMutation({
    mutationFn: () => {
      const body: TaskPayload = {
        title: title.trim(),
        description: description.trim() || null,
        assigned_to: Number(assignee),
        department_id: department ? Number(department) : null,
        priority,
        due_at: fromLocalInput(due),
      };
      return task ? staffTasksApi.update(task.id, body) : staffTasksApi.create(body);
    },
    onSuccess: (saved) => {
      toast(task ? 'Task updated' : 'Task assigned');
      void qc.invalidateQueries({ queryKey: ['admin-staff-tasks'] });
      void qc.invalidateQueries({ queryKey: ['admin-staff'] });
      void qc.invalidateQueries({ queryKey: ['admin-staff-task'] });
      onSaved?.(saved);
      onClose();
    },
    onError: (err) => setError(errorMessage(err, 'Could not save the task')),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (title.trim().length < 3) return setError('Enter a task title (at least 3 characters).');
    if (!assignee) return setError('Choose who the task is for.');
    if (!task && due && new Date(due).getTime() <= Date.now()) return setError('The due date must be in the future.');
    setError(null);
    save.mutate();
  };

  const departments = (options.data?.departments ?? []).filter((d) => d.is_active || String(d.id) === department);

  return (
    <form className="space-y-4" onSubmit={submit} noValidate>
      <Field label="Title" required htmlFor="task-title">
        <Input id="task-title" value={title} maxLength={200} onChange={(e) => setTitle(e.target.value)} placeholder="e.g. Verify pending vendor documents" autoFocus />
      </Field>
      <Field label="Description" htmlFor="task-description">
        <Textarea id="task-description" rows={3} maxLength={5000} value={description} onChange={(e) => setDescription(e.target.value)} />
      </Field>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Assign to" required htmlFor="task-assignee">
          <Select id="task-assignee" value={assignee} onChange={(e) => setAssignee(e.target.value)}>
            <option value="">Choose staff…</option>
            {(options.data?.staff ?? []).map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
                {s.email ? ` (${s.email})` : ''}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Department / section" htmlFor="task-department">
          <Select id="task-department" value={department} onChange={(e) => setDepartment(e.target.value)}>
            <option value="">None</option>
            {departments.map((d) => (
              <option key={d.id} value={d.id}>
                {d.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Priority" htmlFor="task-priority">
          <Select id="task-priority" value={priority} onChange={(e) => setPriority(e.target.value as TaskPriority)}>
            {TASK_PRIORITIES.map((p) => (
              <option key={p} value={p}>
                {PRIORITY_LABELS[p]}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Due" htmlFor="task-due">
          <Input id="task-due" type="datetime-local" value={due} onChange={(e) => setDue(e.target.value)} />
        </Field>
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
          {task ? 'Save changes' : 'Assign task'}
        </Button>
      </div>
    </form>
  );
}
