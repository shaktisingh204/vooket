import { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/controls';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { hoursApi, type DayHours } from '@/repositories/operations';

const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

/** Weekly operating hours for restaurants and grocery / dark stores. */
export function HoursEditor({ readOnly = false }: { readOnly?: boolean }) {
  const queryClient = useQueryClient();
  const hoursQ = useQuery({ queryKey: ['vendor-hours'], queryFn: hoursApi.get });
  const [rows, setRows] = useState<DayHours[]>([]);

  useEffect(() => {
    if (hoursQ.data) setRows(hoursQ.data.hours);
  }, [hoursQ.data]);

  const save = useMutation({
    mutationFn: () => hoursApi.save(rows),
    onSuccess: (data) => {
      queryClient.setQueryData(['vendor-hours'], data);
      toast('Operating hours saved');
    },
    onError: (e) => toast(e instanceof ApiError ? e.message : 'Could not save hours', 'error'),
  });

  const update = (day: number, patch: Partial<DayHours>) =>
    setRows((current) =>
      current.map((r) => {
        if (r.day !== day) return r;
        const next = { ...r, ...patch };
        if (patch.closed === false) {
          next.open = next.open ?? '09:00';
          next.close = next.close ?? '22:00';
        }
        return next;
      })
    );

  if (hoursQ.isLoading) return <Skeleton className="py-6" rows={4} />;
  if (hoursQ.isError) return <ErrorState onRetry={() => void hoursQ.refetch()} />;

  return (
    <Card>
      <div className="mb-4 flex items-center justify-between gap-3">
        <div>
          <h2 className="font-bold text-neutral-900">Operating hours</h2>
          <p className="text-xs text-neutral-500">
            Customers can order only while you are open. A closing time earlier than opening runs past midnight.
          </p>
        </div>
        {!readOnly && (
          <Button size="sm" loading={save.isPending} onClick={() => save.mutate()}>
            Save hours
          </Button>
        )}
      </div>
      <div className="divide-y divide-ink-100">
        {rows.map((r) => (
          <div key={r.day} className="flex flex-wrap items-center gap-3 py-2.5">
            <span className="w-28 text-sm font-medium text-neutral-800">{DAY_NAMES[r.day]}</span>
            <Switch
              checked={!r.closed}
              disabled={readOnly}
              onChange={(open) => update(r.day, { closed: !open })}
              label={r.closed ? 'Closed' : 'Open'}
            />
            {!r.closed && (
              <div className="flex items-center gap-2">
                <Input
                  type="time"
                  className="w-32"
                  value={r.open ?? ''}
                  disabled={readOnly}
                  onChange={(e) => update(r.day, { open: e.target.value })}
                  aria-label={`${DAY_NAMES[r.day]} opening time`}
                />
                <span className="text-xs text-neutral-400">to</span>
                <Input
                  type="time"
                  className="w-32"
                  value={r.close ?? ''}
                  disabled={readOnly}
                  onChange={(e) => update(r.day, { close: e.target.value })}
                  aria-label={`${DAY_NAMES[r.day]} closing time`}
                />
              </div>
            )}
          </div>
        ))}
      </div>
    </Card>
  );
}
