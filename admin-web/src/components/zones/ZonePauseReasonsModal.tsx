import { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus, Trash2 } from 'lucide-react';
import { zonesApi } from '@/repositories/admin';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { toast } from '@/components/ui/toast';
import { apiErrorMessage } from '@/components/zones/ZonePauseModal';

type Row = { code?: string; label: string };

/**
 * Settings dialog for the preset reasons offered when pausing a zone.
 * "Other" is always offered by the backend, so it is not editable here.
 */
export function ZonePauseReasonsModal({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
  const qc = useQueryClient();
  const [rows, setRows] = useState<Row[]>([]);

  const reasonsQuery = useQuery({
    queryKey: ['admin-zone-closure-reasons'],
    queryFn: () => zonesApi.closures.reasons(),
    enabled: open,
  });

  useEffect(() => {
    if (!open || !reasonsQuery.data) return;
    setRows(reasonsQuery.data.reasons.filter((r) => r.code !== 'other'));
  }, [open, reasonsQuery.data]);

  const saveMutation = useMutation({
    mutationFn: () =>
      zonesApi.closures.updateReasons(
        rows.map((r) => ({ ...r, label: r.label.trim() })).filter((r) => r.label !== '')
      ),
    onSuccess: () => {
      toast('Pause reasons saved');
      void qc.invalidateQueries({ queryKey: ['admin-zone-closure-reasons'] });
      onOpenChange(false);
    },
    onError: (err) => toast(apiErrorMessage(err, 'Could not save the reasons'), 'error'),
  });

  const canSave = rows.some((r) => r.label.trim() !== '') && !saveMutation.isPending;

  return (
    <Modal
      open={open}
      onOpenChange={onOpenChange}
      title="Pause reasons"
      description="Preset reasons offered when pausing a service in a zone. “Other” (with your own text) is always available."
    >
      <div className="space-y-2">
        {rows.map((row, index) => (
          <div key={row.code ?? `new-${index}`} className="flex items-center gap-2">
            <Input
              value={row.label}
              maxLength={120}
              onChange={(e) =>
                setRows((current) => current.map((r, i) => (i === index ? { ...r, label: e.target.value } : r)))
              }
              placeholder="e.g. Curfew"
            />
            <Button
              size="sm"
              variant="ghost"
              title="Remove reason"
              onClick={() => setRows((current) => current.filter((_, i) => i !== index))}
            >
              <Trash2 className="h-4 w-4 text-red-500" />
            </Button>
          </div>
        ))}
        <Button size="sm" variant="outline" onClick={() => setRows((current) => [...current, { label: '' }])}>
          <Plus className="h-4 w-4" /> Add reason
        </Button>
      </div>

      <div className="mt-6 flex justify-end gap-2 border-t border-ink-100 pt-4">
        <Button variant="ghost" size="sm" onClick={() => onOpenChange(false)}>
          Cancel
        </Button>
        <Button size="sm" disabled={!canSave} onClick={() => saveMutation.mutate()}>
          {saveMutation.isPending ? 'Saving…' : 'Save reasons'}
        </Button>
      </div>
    </Modal>
  );
}
