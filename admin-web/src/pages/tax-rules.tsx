import { useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus, Trash2 } from 'lucide-react';
import { taxRulesApi } from '@/repositories/management';
import type { TaxRule } from '@/repositories/management';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input, Select } from '@/components/ui/input';
import { Modal } from '@/components/ui/modal';
import { Switch } from '@/components/ui/controls';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';

type Form = { name: string; service: TaxRule['service']; type: TaxRule['type']; rate: string; is_active: boolean };
const EMPTY: Form = { name: '', service: 'all', type: 'percentage', rate: '', is_active: true };

function errorText(err: unknown): string {
  if (err instanceof ApiError && err.errors) return Object.values(err.errors).flat()[0] ?? err.message;
  return err instanceof Error ? err.message : 'Save failed';
}

export function TaxRulesPage() {
  const qc = useQueryClient();
  const [editing, setEditing] = useState<TaxRule | null>(null);
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState<Form>(EMPTY);

  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['admin-tax-rules'], queryFn: taxRulesApi.list });
  const invalidate = () => void qc.invalidateQueries({ queryKey: ['admin-tax-rules'] });

  const save = useMutation({
    mutationFn: () => {
      const body = { name: form.name.trim(), service: form.service, type: form.type, rate: Number(form.rate), is_active: form.is_active };
      return editing ? taxRulesApi.update(editing.id, body) : taxRulesApi.create(body);
    },
    onSuccess: () => {
      toast(editing ? 'Tax rule updated' : 'Tax rule created');
      setOpen(false);
      invalidate();
    },
    onError: (err) => toast(errorText(err), 'error'),
  });

  const toggle = useMutation({
    mutationFn: (rule: TaxRule) => taxRulesApi.update(rule.id, { is_active: !rule.is_active }),
    onSuccess: invalidate,
    onError: (err) => toast(errorText(err), 'error'),
  });

  const remove = useMutation({
    mutationFn: (id: number) => taxRulesApi.remove(id),
    onSuccess: () => {
      toast('Tax rule deleted');
      invalidate();
    },
    onError: (err) => toast(errorText(err), 'error'),
  });

  const openForm = (rule: TaxRule | null) => {
    setEditing(rule);
    setForm(rule ? { name: rule.name, service: rule.service, type: rule.type, rate: String(rule.rate), is_active: rule.is_active } : EMPTY);
    setOpen(true);
  };

  const submit = (e: FormEvent) => {
    e.preventDefault();
    save.mutate();
  };

  return (
    <>
      <PageHeader
        title="Tax rules"
        description="Default GST per service: used for items without their own tax rate (food, grocery; prices stay tax-inclusive) and for ride fares whose fare rule has no tax rate. Only active percentage rules apply, and a service-specific rule beats an all-services rule. Delivery GST is set in delivery settings."
        actions={
          <Button size="sm" onClick={() => openForm(null)}>
            <Plus className="h-4 w-4" /> Add tax rule
          </Button>
        }
      />

      <Card className="px-0 py-0">
        {isLoading ? (
          <Skeleton className="p-6" />
        ) : isError || !data ? (
          <ErrorState onRetry={() => void refetch()} />
        ) : data.length === 0 ? (
          <p className="p-6 text-sm text-neutral-500">No tax rules configured.</p>
        ) : (
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>Name</THeadCell>
                <THeadCell>Service</THeadCell>
                <THeadCell>Rate</THeadCell>
                <THeadCell>Active</THeadCell>
                <THeadCell className="text-right">Actions</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {data.map((rule) => (
                <TRow key={rule.id}>
                  <TCell className="font-semibold">{rule.name}</TCell>
                  <TCell className="capitalize">{rule.service}</TCell>
                  <TCell>
                    {rule.type === 'percentage' ? `${Number(rule.rate)}%` : `₹${Number(rule.rate)} (fixed, not applied)`}
                  </TCell>
                  <TCell>
                    <Switch checked={rule.is_active} disabled={toggle.isPending} onChange={() => toggle.mutate(rule)} />
                  </TCell>
                  <TCell className="text-right">
                    <div className="flex items-center justify-end gap-1">
                      <Button size="sm" variant="ghost" onClick={() => openForm(rule)}>
                        Edit
                      </Button>
                      <Button
                        size="sm"
                        variant="ghost"
                        aria-label={`Delete ${rule.name}`}
                        disabled={remove.isPending}
                        onClick={() => {
                          if (window.confirm(`Delete tax rule "${rule.name}"?`)) remove.mutate(rule.id);
                        }}
                      >
                        <Trash2 className="h-4 w-4 text-red-500" />
                      </Button>
                    </div>
                  </TCell>
                </TRow>
              ))}
            </TBody>
          </Table>
        )}
      </Card>

      <Modal open={open} onOpenChange={setOpen} title={editing ? 'Edit tax rule' : 'Add tax rule'}>
        <form className="space-y-3" onSubmit={submit}>
          <Field label="Name" required>
            <Input value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} required placeholder="GST on food" />
          </Field>
          <Field label="Service" required>
            <Select value={form.service} onChange={(e) => setForm((f) => ({ ...f, service: e.target.value as Form['service'] }))}>
              <option value="all">All services</option>
              <option value="food">Food</option>
              <option value="grocery">Grocery</option>
              <option value="ride">Rides</option>
            </Select>
          </Field>
          <div className="grid grid-cols-2 gap-3">
            <Field label="Type">
              <Select value={form.type} onChange={(e) => setForm((f) => ({ ...f, type: e.target.value as Form['type'] }))}>
                <option value="percentage">Percentage</option>
                {form.type === 'fixed' && <option value="fixed" disabled>Fixed amount (not applied)</option>}
              </Select>
            </Field>
            <Field label="Rate" required>
              <Input type="number" min={0} step="0.01" value={form.rate} onChange={(e) => setForm((f) => ({ ...f, rate: e.target.value }))} required />
            </Field>
          </div>
          <Switch checked={form.is_active} onChange={(v) => setForm((f) => ({ ...f, is_active: v }))} label="Active" />
          <div className="flex justify-end gap-2 pt-2">
            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={save.isPending}>
              {save.isPending ? 'Saving…' : 'Save'}
            </Button>
          </div>
        </form>
      </Modal>
    </>
  );
}
