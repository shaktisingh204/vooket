import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Switch } from '@/components/ui/controls';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { storeStatusApi } from '@/repositories/operations';

/** Header toggle that opens / closes the store for new orders. */
export function StoreOpenToggle() {
  const queryClient = useQueryClient();
  const statusQ = useQuery({ queryKey: ['vendor-store-status'], queryFn: storeStatusApi.get, staleTime: 30_000 });

  const mutation = useMutation({
    mutationFn: (isOpen: boolean) => storeStatusApi.set(isOpen),
    onSuccess: (data) => {
      queryClient.setQueryData(['vendor-store-status'], (old: { is_open: boolean; vendor_status: string } | undefined) => ({
        vendor_status: old?.vendor_status ?? 'approved',
        is_open: data.is_open,
      }));
      toast(data.is_open ? 'Store is open for orders' : 'Store is closed for new orders');
    },
    onError: (e) => toast(e instanceof ApiError ? e.message : 'Could not update store status', 'error'),
  });

  if (!statusQ.data) return null;
  const isOpen = mutation.isPending ? !!mutation.variables : statusQ.data.is_open;

  return (
    <div className="flex items-center gap-2 rounded-lg border border-ink-100 bg-white px-3 py-1.5">
      <span className={`text-xs font-semibold ${isOpen ? 'text-emerald-600' : 'text-neutral-500'}`}>
        {isOpen ? 'Open' : 'Closed'}
      </span>
      <Switch checked={isOpen} disabled={mutation.isPending} onChange={(next) => mutation.mutate(next)} />
    </div>
  );
}
