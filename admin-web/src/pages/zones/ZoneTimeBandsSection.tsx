import { useEffect, useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input, Select } from '@/components/ui/input';
import { Modal } from '@/components/ui/modal';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Badge } from '@/components/ui/badge';
import { toast } from '@/components/ui/toast';
import {
  createTimeBand,
  deleteTimeBand,
  listTimeBands,
  updateTimeBand,
  type ZoneTimeBand,
  type ZoneTimeBandPayload,
} from '@/repositories/zoneTimeBands';

const SERVICES = ['food', 'grocery', 'ride'] as const;
const DAY_LABELS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

type Draft = {
  service: string;
  day_of_week: string;
  starts_at: string;
  ends_at: string;
  radius_km: string;
  cod_enabled: boolean;
  online_enabled: boolean;
  label: string;
  priority: string;
  is_active: boolean;
};

function emptyDraft(): Draft {
  return {
    service: 'food',
    day_of_week: '',
    starts_at: '16:30',
    ends_at: '17:30',
    radius_km: '7',
    cod_enabled: true,
    online_enabled: true,
    label: '',
    priority: '100',
    is_active: true,
  };
}

function draftFromBand(band: ZoneTimeBand): Draft {
  return {
    service: band.service,
    day_of_week: band.day_of_week === null ? '' : String(band.day_of_week),
    starts_at: band.starts_at ?? '',
    ends_at: band.ends_at ?? '',
    radius_km: String(band.radius_km),
    cod_enabled: band.cod_enabled,
    online_enabled: band.online_enabled,
    label: band.label ?? '',
    priority: String(band.priority),
    is_active: band.is_active,
  };
}

function payloadFromDraft(draft: Draft): ZoneTimeBandPayload {
  return {
    service: draft.service,
    day_of_week: draft.day_of_week === '' ? null : Number(draft.day_of_week),
    starts_at: draft.starts_at,
    ends_at: draft.ends_at,
    radius_km: Number(draft.radius_km),
    cod_enabled: draft.cod_enabled,
    online_enabled: draft.online_enabled,
    label: draft.label.trim() === '' ? null : draft.label.trim(),
    priority: Number(draft.priority) || 0,
    is_active: draft.is_active,
  };
}

interface ZoneTimeBandsSectionProps {
  zoneId: number;
}

/**
 * CRUD surface for the time-of-day bands attached to a zone (R4-1). Mount this
 * inside the Zone detail page; it manages its own data-fetching and modal.
 */
export function ZoneTimeBandsSection({ zoneId }: ZoneTimeBandsSectionProps) {
  const qc = useQueryClient();
  const queryKey = useMemo(() => ['admin-zone-time-bands', zoneId] as const, [zoneId]);

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey,
    queryFn: () => listTimeBands(zoneId),
  });

  const [open, setOpen] = useState(false);
  const [editing, setEditing] = useState<ZoneTimeBand | null>(null);
  const [draft, setDraft] = useState<Draft>(emptyDraft);

  useEffect(() => {
    setDraft(editing ? draftFromBand(editing) : emptyDraft());
  }, [editing, open]);

  const save = useMutation({
    mutationFn: (payload: ZoneTimeBandPayload) =>
      editing ? updateTimeBand(zoneId, editing.id, payload) : createTimeBand(zoneId, payload),
    onSuccess: () => {
      toast(editing ? 'Time band updated' : 'Time band created');
      void qc.invalidateQueries({ queryKey });
      setOpen(false);
      setEditing(null);
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Save failed', 'error'),
  });

  const remove = useMutation({
    mutationFn: (bandId: number) => deleteTimeBand(zoneId, bandId),
    onSuccess: () => {
      toast('Time band deleted');
      void qc.invalidateQueries({ queryKey });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Delete failed', 'error'),
  });

  const bands = data?.bands ?? [];

  const openCreate = () => {
    setEditing(null);
    setOpen(true);
  };

  const openEdit = (band: ZoneTimeBand) => {
    setEditing(band);
    setOpen(true);
  };

  const set = <K extends keyof Draft>(key: K, value: Draft[K]) =>
    setDraft((d) => ({ ...d, [key]: value }));

  return (
    <Card className="p-0">
      <div className="flex items-center justify-between gap-3 border-b border-ink-100 p-4">
        <div>
          <h3 className="text-sm font-semibold text-neutral-900">Time-of-day bands</h3>
          <p className="text-xs text-neutral-500">
            Narrow the delivery radius and restrict payment methods inside a window.
          </p>
        </div>
        <Button size="sm" onClick={openCreate}>
          <Plus className="h-4 w-4" /> New band
        </Button>
      </div>

      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : bands.length === 0 ? (
        <div className="p-6 text-center text-sm text-neutral-500">No time bands configured yet.</div>
      ) : (
        <Table>
          <THead>
            <THeadRow>
              <THeadCell compact>Service</THeadCell>
              <THeadCell compact>Day</THeadCell>
              <THeadCell compact>Window</THeadCell>
              <THeadCell compact>Radius (km)</THeadCell>
              <THeadCell compact>Payments</THeadCell>
              <THeadCell compact>Label</THeadCell>
              <THeadCell compact>Priority</THeadCell>
              <THeadCell compact className="text-right">
                <span className="sr-only">Actions</span>
              </THeadCell>
            </THeadRow>
          </THead>
          <TBody>
            {bands.map((band) => (
              <TRow key={band.id}>
                <TCell compact className="capitalize">{band.service}</TCell>
                <TCell compact>
                  {band.day_of_week === null ? 'Every day' : (DAY_LABELS[band.day_of_week] ?? band.day_of_week)}
                </TCell>
                <TCell compact>
                  {band.starts_at ?? '—'} – {band.ends_at ?? '—'}
                </TCell>
                <TCell compact className="tabular-nums">{band.radius_km}</TCell>
                <TCell compact>
                  <div className="flex gap-1">
                    <Badge tone={band.cod_enabled ? 'success' : 'danger'}>
                      COD {band.cod_enabled ? 'on' : 'off'}
                    </Badge>
                    <Badge tone={band.online_enabled ? 'success' : 'danger'}>
                      Online {band.online_enabled ? 'on' : 'off'}
                    </Badge>
                  </div>
                </TCell>
                <TCell compact className="text-neutral-600">{band.label ?? '—'}</TCell>
                <TCell compact className="tabular-nums">{band.priority}</TCell>
                <TCell compact className="text-right">
                  <div className="flex justify-end gap-1">
                    <Button size="sm" variant="outline" onClick={() => openEdit(band)} aria-label="Edit band">
                      <Pencil className="h-4 w-4" />
                    </Button>
                    <Button
                      size="sm"
                      variant="outline"
                      disabled={remove.isPending}
                      onClick={() => {
                        if (window.confirm('Delete this time band?')) remove.mutate(band.id);
                      }}
                      aria-label="Delete band"
                    >
                      <Trash2 className="h-4 w-4" />
                    </Button>
                  </div>
                </TCell>
              </TRow>
            ))}
          </TBody>
        </Table>
      )}

      <Modal
        open={open}
        onOpenChange={(next) => {
          setOpen(next);
          if (!next) setEditing(null);
        }}
        wide
        title={editing ? 'Edit time band' : 'New time band'}
        description="The band narrows the zone's radius and controls which payment methods are allowed during the window."
      >
        <div className="grid gap-3 sm:grid-cols-2">
          <div>
            <label className="mb-1.5 block text-sm font-medium text-neutral-700">Service</label>
            <Select value={draft.service} onChange={(e) => set('service', e.target.value)}>
              {SERVICES.map((s) => (
                <option key={s} value={s}>
                  {s}
                </option>
              ))}
            </Select>
          </div>
          <div>
            <label className="mb-1.5 block text-sm font-medium text-neutral-700">Day of week</label>
            <Select value={draft.day_of_week} onChange={(e) => set('day_of_week', e.target.value)}>
              <option value="">Every day</option>
              {DAY_LABELS.map((label, idx) => (
                <option key={label} value={idx}>
                  {label}
                </option>
              ))}
            </Select>
          </div>
          <div>
            <label className="mb-1.5 block text-sm font-medium text-neutral-700">Starts at (HH:MM)</label>
            <Input type="time" value={draft.starts_at} onChange={(e) => set('starts_at', e.target.value)} />
          </div>
          <div>
            <label className="mb-1.5 block text-sm font-medium text-neutral-700">Ends at (HH:MM)</label>
            <Input type="time" value={draft.ends_at} onChange={(e) => set('ends_at', e.target.value)} />
          </div>
          <div>
            <label className="mb-1.5 block text-sm font-medium text-neutral-700">Radius (km)</label>
            <Input
              type="number"
              step="0.01"
              value={draft.radius_km}
              onChange={(e) => set('radius_km', e.target.value)}
            />
          </div>
          <div>
            <label className="mb-1.5 block text-sm font-medium text-neutral-700">Priority</label>
            <Input
              type="number"
              value={draft.priority}
              onChange={(e) => set('priority', e.target.value)}
            />
          </div>
          <div className="sm:col-span-2">
            <label className="mb-1.5 block text-sm font-medium text-neutral-700">
              Customer-facing label
            </label>
            <Input
              value={draft.label}
              onChange={(e) => set('label', e.target.value)}
              placeholder="e.g. Online payments only until 5:30 PM"
            />
          </div>
          <label className="flex items-center gap-2 text-sm text-neutral-800">
            <input
              type="checkbox"
              checked={draft.cod_enabled}
              onChange={(e) => set('cod_enabled', e.target.checked)}
            />
            Allow COD during this window
          </label>
          <label className="flex items-center gap-2 text-sm text-neutral-800">
            <input
              type="checkbox"
              checked={draft.online_enabled}
              onChange={(e) => set('online_enabled', e.target.checked)}
            />
            Allow online payment during this window
          </label>
          <label className="flex items-center gap-2 text-sm text-neutral-800">
            <input
              type="checkbox"
              checked={draft.is_active}
              onChange={(e) => set('is_active', e.target.checked)}
            />
            Active
          </label>
        </div>

        <div className="mt-6 flex items-center justify-end gap-2 border-t border-ink-100 pt-4">
          <Button variant="ghost" size="sm" onClick={() => setOpen(false)}>
            Cancel
          </Button>
          <Button
            size="sm"
            disabled={save.isPending}
            onClick={() => save.mutate(payloadFromDraft(draft))}
          >
            {save.isPending ? 'Saving…' : editing ? 'Save changes' : 'Create band'}
          </Button>
        </div>
      </Modal>
    </Card>
  );
}

export default ZoneTimeBandsSection;
