import { useMemo, useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  listStateOverrides,
  upsertStateOverride,
  deleteStateOverride,
} from '@/repositories/penalties';
import type { VendorPenaltyRuleStateOverride } from '@/repositories/penalties';
import { geoApi } from '@/repositories/admin';
import type { AdminGeoState } from '@/typings/models';
import { Button } from '@/components/ui/button';
import { Field, Input, Select } from '@/components/ui/input';
import { Switch } from '@/components/ui/controls';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';

interface Props {
  ruleId: number;
}

type EditDraft = {
  state_id: string;
  amount: string;
  is_active: boolean;
};

const emptyDraft: EditDraft = { state_id: '', amount: '', is_active: true };

/**
 * Per-state amount overrides editor for a single vendor penalty rule.
 *
 * Shows a table of existing overrides (state, amount, active) with inline
 * amount + active edits and a delete action, plus a row to add a new override
 * from a dropdown of states that do not yet have one.
 */
export function StateOverridesSection({ ruleId }: Props) {
  const queryClient = useQueryClient();
  const key = ['admin-vendor-penalty-rule-state-overrides', ruleId] as const;

  const overridesQuery = useQuery({
    queryKey: key,
    queryFn: () => listStateOverrides(ruleId),
    enabled: Number.isFinite(ruleId) && ruleId > 0,
  });

  const statesQuery = useQuery<AdminGeoState[]>({
    queryKey: ['admin-geo-states'],
    queryFn: () => geoApi.states(),
    staleTime: 5 * 60 * 1000,
  });

  const [editing, setEditing] = useState<Record<number, EditDraft>>({});
  const [newDraft, setNewDraft] = useState<EditDraft>(emptyDraft);

  const overrides = overridesQuery.data ?? [];
  const states = statesQuery.data ?? [];

  const stateName = useMemo(() => {
    const map = new Map<number, string>();
    for (const s of states) map.set(s.id, s.name);
    return (id: number) => map.get(id) ?? `State #${id}`;
  }, [states]);

  const takenStateIds = useMemo(() => new Set(overrides.map((o) => o.state_id)), [overrides]);
  const availableStates = useMemo(
    () => states.filter((s) => !takenStateIds.has(s.id)),
    [states, takenStateIds],
  );

  const upsertMutation = useMutation({
    mutationFn: (body: { state_id: number; amount: number; is_active: boolean }) =>
      upsertStateOverride(ruleId, body),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: key });
      toast('State override saved');
    },
    onError: (err: unknown) => {
      toast(err instanceof ApiError ? err.message : 'Could not save the state override.', 'error');
    },
  });

  const deleteMutation = useMutation({
    mutationFn: (overrideId: number) => deleteStateOverride(ruleId, overrideId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: key });
      toast('State override removed');
    },
    onError: (err: unknown) => {
      toast(err instanceof ApiError ? err.message : 'Could not remove the state override.', 'error');
    },
  });

  const beginEdit = (row: VendorPenaltyRuleStateOverride) => {
    setEditing((prev) => ({
      ...prev,
      [row.id]: { state_id: String(row.state_id), amount: String(row.amount), is_active: row.is_active },
    }));
  };

  const cancelEdit = (id: number) => {
    setEditing((prev) => {
      const next = { ...prev };
      delete next[id];
      return next;
    });
  };

  const saveEdit = (row: VendorPenaltyRuleStateOverride) => {
    const draft = editing[row.id];
    if (!draft) return;
    const amount = Number(draft.amount);
    if (!Number.isFinite(amount) || amount < 0) {
      toast('Amount must be 0 or more.', 'error');
      return;
    }
    upsertMutation.mutate(
      { state_id: row.state_id, amount, is_active: draft.is_active },
      {
        onSuccess: () => cancelEdit(row.id),
      },
    );
  };

  const addOverride = (e: FormEvent) => {
    e.preventDefault();
    const stateId = Number(newDraft.state_id);
    const amount = Number(newDraft.amount);
    if (!Number.isFinite(stateId) || stateId <= 0) {
      toast('Pick a state.', 'error');
      return;
    }
    if (!Number.isFinite(amount) || amount < 0) {
      toast('Amount must be 0 or more.', 'error');
      return;
    }
    upsertMutation.mutate(
      { state_id: stateId, amount, is_active: newDraft.is_active },
      {
        onSuccess: () => setNewDraft(emptyDraft),
      },
    );
  };

  if (!Number.isFinite(ruleId) || ruleId <= 0) {
    return (
      <div className="rounded-md border border-dashed border-muted p-3 text-sm text-muted-foreground">
        Save the rule first to configure state-specific amounts.
      </div>
    );
  }

  if (overridesQuery.isLoading || statesQuery.isLoading) {
    return <Skeleton className="h-24 w-full" />;
  }

  if (overridesQuery.isError) {
    return <ErrorState onRetry={() => overridesQuery.refetch()} />;
  }

  return (
    <div className="space-y-3">
      <div className="flex items-center justify-between">
        <h4 className="text-sm font-semibold">State overrides</h4>
        <span className="text-xs text-muted-foreground">
          {overrides.length} state{overrides.length === 1 ? '' : 's'}
        </span>
      </div>

      {overrides.length === 0 ? (
        <p className="text-sm text-muted-foreground">No state overrides. Add one below.</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="min-w-full text-sm">
            <thead>
              <tr className="text-left text-xs uppercase text-muted-foreground">
                <th className="py-2 pr-3">State</th>
                <th className="py-2 pr-3">Amount</th>
                <th className="py-2 pr-3">Active</th>
                <th className="py-2 pr-3 text-right">Actions</th>
              </tr>
            </thead>
            <tbody>
              {overrides.map((row) => {
                const draft = editing[row.id];
                const isEditing = !!draft;
                return (
                  <tr key={row.id} className="border-t">
                    <td className="py-2 pr-3">{row.state?.name ?? stateName(row.state_id)}</td>
                    <td className="py-2 pr-3">
                      {isEditing ? (
                        <Input
                          type="number"
                          min={0}
                          step="0.01"
                          value={draft.amount}
                          onChange={(e) =>
                            setEditing((prev) => ({
                              ...prev,
                              [row.id]: { ...draft, amount: e.target.value },
                            }))
                          }
                          className="w-28"
                        />
                      ) : (
                        <span>{row.amount}</span>
                      )}
                    </td>
                    <td className="py-2 pr-3">
                      {isEditing ? (
                        <Switch
                          checked={draft.is_active}
                          onChange={(checked: boolean) =>
                            setEditing((prev) => ({
                              ...prev,
                              [row.id]: { ...draft, is_active: checked },
                            }))
                          }
                        />
                      ) : row.is_active ? (
                        'Yes'
                      ) : (
                        'No'
                      )}
                    </td>
                    <td className="py-2 pr-3 text-right">
                      {isEditing ? (
                        <div className="flex justify-end gap-2">
                          <Button
                            type="button"
                            size="sm"
                            onClick={() => saveEdit(row)}
                            disabled={upsertMutation.isPending}
                          >
                            Save
                          </Button>
                          <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => cancelEdit(row.id)}
                          >
                            Cancel
                          </Button>
                        </div>
                      ) : (
                        <div className="flex justify-end gap-2">
                          <Button type="button" size="sm" variant="outline" onClick={() => beginEdit(row)}>
                            Edit
                          </Button>
                          <Button
                            type="button"
                            size="sm"
                            variant="danger"
                            onClick={() => {
                              if (window.confirm(`Remove override for ${row.state?.name ?? stateName(row.state_id)}?`)) {
                                deleteMutation.mutate(row.id);
                              }
                            }}
                            disabled={deleteMutation.isPending}
                          >
                            Delete
                          </Button>
                        </div>
                      )}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}

      <form
        onSubmit={addOverride}
        className="grid grid-cols-1 gap-3 rounded-md border border-dashed border-muted p-3 sm:grid-cols-4 sm:items-end"
      >
        <Field label="State">
          <Select
            value={newDraft.state_id}
            onChange={(e) => setNewDraft((prev) => ({ ...prev, state_id: e.target.value }))}
          >
            <option value="">Select a state</option>
            {availableStates.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Amount">
          <Input
            type="number"
            min={0}
            step="0.01"
            value={newDraft.amount}
            onChange={(e) => setNewDraft((prev) => ({ ...prev, amount: e.target.value }))}
          />
        </Field>
        <Field label="Active">
          <Switch
            checked={newDraft.is_active}
            onChange={(checked: boolean) => setNewDraft((prev) => ({ ...prev, is_active: checked }))}
          />
        </Field>
        <Button type="submit" disabled={upsertMutation.isPending || availableStates.length === 0}>
          Add override
        </Button>
      </form>
    </div>
  );
}

export default StateOverridesSection;
