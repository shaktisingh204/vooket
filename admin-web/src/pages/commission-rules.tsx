import { useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus, Trash2 } from 'lucide-react';
import { commissionRulesApi } from '@/repositories/adminTools';
import type { CommissionRule, CommissionRulePayload } from '@/repositories/adminTools';
import { vendorsApi } from '@/repositories/admin';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input, Select } from '@/components/ui/input';
import { Modal } from '@/components/ui/modal';
import { Switch } from '@/components/ui/controls';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Badge } from '@/components/ui/badge';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';

type Form = {
  name: string;
  service: 'food' | 'grocery';
  type: 'percentage' | 'fixed';
  percentage_rate: string;
  fixed_amount: string;
  min_amount: string;
  max_amount: string;
  vendor_id: string;
  effective_from: string;
  effective_to: string;
  priority: string;
  is_active: boolean;
};

const EMPTY: Form = {
  name: '',
  service: 'food',
  type: 'percentage',
  percentage_rate: '',
  fixed_amount: '',
  min_amount: '',
  max_amount: '',
  vendor_id: '',
  effective_from: '',
  effective_to: '',
  priority: '0',
  is_active: true,
};

const numOrNull = (v: string): number | null => (v.trim() === '' ? null : Number(v));

function errorText(err: unknown): string {
  if (err instanceof ApiError && err.errors) return Object.values(err.errors).flat()[0] ?? err.message;
  return err instanceof Error ? err.message : 'Save failed';
}

function describe(rule: CommissionRule): string {
  if (rule.type === 'fixed') return `${formatCurrency(rule.fixed_amount ?? 0)} per order`;
  const parts = [`${Number(rule.percentage_rate ?? 0)}% of food/item value`];
  if (rule.max_amount) parts.push(`capped at ${formatCurrency(rule.max_amount)}`);
  if (rule.min_amount) parts.push(`orders from ${formatCurrency(rule.min_amount)}`);
  return parts.join(', ');
}

export function CommissionRulesPage() {
  const qc = useQueryClient();
  const profile = useAuthStore((s) => s.profile);
  const canCreate = hasPermission(profile, 'commissions.create') || hasPermission(profile, 'commissions.update');
  const canUpdate = hasPermission(profile, 'commissions.update');
  const canDelete = hasPermission(profile, 'commissions.delete');
  const [service, setService] = useState('');
  const [editing, setEditing] = useState<CommissionRule | null>(null);
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState<Form>(EMPTY);

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-commission-rules', service],
    queryFn: () => commissionRulesApi.list({ service: service || null }),
  });

  const vendorType = form.service === 'food' ? 'restaurant' : 'grocery';
  const { data: vendors } = useQuery({
    queryKey: ['admin-vendors-for-commission', vendorType],
    queryFn: () => vendorsApi.list({ per_page: 500, status: 'approved', vendor_type: vendorType }),
    enabled: open,
  });
  // Keep the rule's current vendor selectable even when it is not in the
  // fetched list (e.g. no longer approved), so editing never hides it.
  const vendorOptions = [
    ...(editing?.vendor && editing.service === form.service && !(vendors?.data ?? []).some((v) => v.id === editing.vendor?.id)
      ? [{ id: editing.vendor.id, business_name: editing.vendor.business_name, vendor_type: editing.vendor.vendor_type }]
      : []),
    ...(vendors?.data ?? []).filter((v) => v.vendor_type === vendorType),
  ];

  const invalidate = () => void qc.invalidateQueries({ queryKey: ['admin-commission-rules'] });

  const save = useMutation({
    mutationFn: () => {
      const body: CommissionRulePayload = {
        name: form.name.trim(),
        service: form.service,
        type: form.type,
        percentage_rate: form.type === 'percentage' ? numOrNull(form.percentage_rate) : null,
        fixed_amount: form.type === 'fixed' ? numOrNull(form.fixed_amount) : null,
        min_amount: form.type === 'percentage' ? numOrNull(form.min_amount) : null,
        max_amount: form.type === 'percentage' ? numOrNull(form.max_amount) : null,
        vendor_id: form.vendor_id ? Number(form.vendor_id) : null,
        effective_from: form.effective_from || null,
        effective_to: form.effective_to || null,
        priority: Number(form.priority) || 0,
        is_active: form.is_active,
      };
      return editing ? commissionRulesApi.update(editing.id, body) : commissionRulesApi.create(body);
    },
    onSuccess: () => {
      toast(editing ? 'Commission rule updated' : 'Commission rule created');
      setOpen(false);
      invalidate();
    },
    onError: (err) => toast(errorText(err), 'error'),
  });

  const toggle = useMutation({
    mutationFn: (rule: CommissionRule) => commissionRulesApi.update(rule.id, { is_active: !rule.is_active }),
    onSuccess: invalidate,
    onError: (err) => toast(errorText(err), 'error'),
  });

  const remove = useMutation({
    mutationFn: (id: number) => commissionRulesApi.remove(id),
    onSuccess: () => {
      toast('Commission rule deleted');
      invalidate();
    },
    onError: (err) => toast(errorText(err), 'error'),
  });

  const openForm = (rule: CommissionRule | null) => {
    setEditing(rule);
    setForm(
      rule
        ? {
            name: rule.name,
            service: rule.service,
            type: rule.type,
            percentage_rate: rule.percentage_rate != null ? String(Number(rule.percentage_rate)) : '',
            fixed_amount: rule.fixed_amount != null ? String(Number(rule.fixed_amount)) : '',
            min_amount: rule.min_amount != null ? String(Number(rule.min_amount)) : '',
            max_amount: rule.max_amount != null ? String(Number(rule.max_amount)) : '',
            vendor_id: rule.vendor_id ? String(rule.vendor_id) : '',
            effective_from: rule.effective_from ?? '',
            effective_to: rule.effective_to ?? '',
            priority: String(rule.priority ?? 0),
            is_active: rule.is_active,
          }
        : EMPTY
    );
    setOpen(true);
  };

  const set = <K extends keyof Form>(key: K, value: Form[K]) => setForm((f) => ({ ...f, [key]: value }));
  const submit = (e: FormEvent) => {
    e.preventDefault();
    save.mutate();
  };

  const rules = data ?? [];

  return (
    <>
      <PageHeader
        title="Commission rules"
        description="Advanced commission for food and grocery orders. The active rule with the highest priority that matches the order's service (and vendor, when set) wins; otherwise the vendor's own rate applies, then the platform default in Settings. Commission is charged on the item value after discounts — never on delivery fees, tips or packaging."
        actions={
          canCreate ? (
            <Button size="sm" onClick={() => openForm(null)}>
              <Plus className="h-4 w-4" /> Add rule
            </Button>
          ) : undefined
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Select className="w-48" aria-label="Filter by service" value={service} onChange={(e) => setService(e.target.value)}>
          <option value="">All services</option>
          <option value="food">Food</option>
          <option value="grocery">Grocery</option>
        </Select>
      </div>

      <Card className="px-0 py-0">
        {isLoading ? (
          <Skeleton className="p-6" />
        ) : isError ? (
          <ErrorState onRetry={() => void refetch()} />
        ) : rules.length === 0 ? (
          <p className="p-6 text-sm text-neutral-500">No commission rules. Vendor rates and the platform default apply.</p>
        ) : (
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>Rule</THeadCell>
                <THeadCell>Applies to</THeadCell>
                <THeadCell>Commission</THeadCell>
                <THeadCell>Window</THeadCell>
                <THeadCell className="text-right">Priority</THeadCell>
                <THeadCell>Status</THeadCell>
                <THeadCell className="text-right">Actions</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {rules.map((rule) => (
                <TRow key={rule.id}>
                  <TCell>
                    <p className="font-semibold text-neutral-900">{rule.name}</p>
                    <p className="text-xs capitalize text-neutral-400">{rule.service}</p>
                  </TCell>
                  <TCell className="text-sm">{rule.vendor ? rule.vendor.business_name : `All ${rule.service} vendors`}</TCell>
                  <TCell className="text-sm">{describe(rule)}</TCell>
                  <TCell className="text-xs text-neutral-500">
                    {rule.effective_from || rule.effective_to ? `${rule.effective_from ?? '…'} → ${rule.effective_to ?? 'open'}` : 'Always'}
                  </TCell>
                  <TCell className="text-right">{rule.priority}</TCell>
                  <TCell>
                    {rule.is_live ? <Badge tone="success">Live</Badge> : rule.is_active ? <Badge tone="warning">Scheduled / expired</Badge> : <Badge>Off</Badge>}
                  </TCell>
                  <TCell className="text-right">
                    <div className="flex items-center justify-end gap-1">
                      {canUpdate && (
                        <>
                          <Button size="sm" variant="ghost" disabled={toggle.isPending} onClick={() => toggle.mutate(rule)}>
                            {rule.is_active ? 'Disable' : 'Enable'}
                          </Button>
                          <Button size="sm" variant="ghost" onClick={() => openForm(rule)}>
                            Edit
                          </Button>
                        </>
                      )}
                      {canDelete && (
                        <Button
                          size="sm"
                          variant="ghost"
                          aria-label={`Delete ${rule.name}`}
                          disabled={remove.isPending}
                          onClick={() => {
                            if (window.confirm(`Delete commission rule "${rule.name}"?`)) remove.mutate(rule.id);
                          }}
                        >
                          <Trash2 className="h-4 w-4 text-red-500" />
                        </Button>
                      )}
                    </div>
                  </TCell>
                </TRow>
              ))}
            </TBody>
          </Table>
        )}
      </Card>

      <Modal open={open} onOpenChange={setOpen} wide title={editing ? 'Edit commission rule' : 'Add commission rule'}>
        <form className="space-y-4" onSubmit={submit}>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <Field label="Name" required className="sm:col-span-2">
              <Input value={form.name} onChange={(e) => set('name', e.target.value)} required maxLength={255} placeholder="e.g. Launch offer for new restaurants" />
            </Field>
            <Field label="Service" required>
              <Select
                value={form.service}
                onChange={(e) => setForm((f) => ({ ...f, service: e.target.value as Form['service'], vendor_id: '' }))}
              >
                <option value="food">Food</option>
                <option value="grocery">Grocery (incl. dark stores)</option>
              </Select>
            </Field>
            <Field label="Vendor" hint="Leave blank to apply to every vendor of this service">
              <Select value={form.vendor_id} onChange={(e) => set('vendor_id', e.target.value)}>
                <option value="">All vendors</option>
                {vendorOptions.map((v) => (
                  <option key={v.id} value={v.id}>
                    {v.business_name}
                  </option>
                ))}
              </Select>
            </Field>
            <Field label="Type" required>
              <Select value={form.type} onChange={(e) => set('type', e.target.value as Form['type'])}>
                <option value="percentage">Percentage of item value</option>
                <option value="fixed">Fixed amount per order</option>
              </Select>
            </Field>
            {form.type === 'percentage' ? (
              <Field label="Rate %" required>
                <Input type="number" min={0} max={100} step="0.01" value={form.percentage_rate} onChange={(e) => set('percentage_rate', e.target.value)} required />
              </Field>
            ) : (
              <Field label="Amount (₹)" required hint="Never more than the order's item value">
                <Input type="number" min={0} step="0.01" value={form.fixed_amount} onChange={(e) => set('fixed_amount', e.target.value)} required />
              </Field>
            )}
            {form.type === 'percentage' && (
              <>
                <Field label="Minimum order (₹)" hint="No commission below this item value">
                  <Input type="number" min={0} step="0.01" value={form.min_amount} onChange={(e) => set('min_amount', e.target.value)} />
                </Field>
                <Field label="Commission cap (₹)" hint="Maximum commission per order">
                  <Input type="number" min={0} step="0.01" value={form.max_amount} onChange={(e) => set('max_amount', e.target.value)} />
                </Field>
              </>
            )}
            <Field label="Starts on">
              <Input type="date" value={form.effective_from} onChange={(e) => set('effective_from', e.target.value)} />
            </Field>
            <Field label="Ends on">
              <Input type="date" value={form.effective_to} min={form.effective_from || undefined} onChange={(e) => set('effective_to', e.target.value)} />
            </Field>
            <Field label="Priority" hint="Higher wins when several rules match">
              <Input type="number" min={-1000} max={1000} value={form.priority} onChange={(e) => set('priority', e.target.value)} />
            </Field>
            <div className="flex items-end pb-2">
              <Switch checked={form.is_active} onChange={(v) => set('is_active', v)} label="Active" />
            </div>
          </div>
          <div className="flex justify-end gap-2">
            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={save.isPending}>
              {save.isPending ? 'Saving…' : editing ? 'Save changes' : 'Create rule'}
            </Button>
          </div>
        </form>
      </Modal>
    </>
  );
}
