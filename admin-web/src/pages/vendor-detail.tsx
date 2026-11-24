import { useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Plus, ReceiptText } from 'lucide-react';
import { vendorsApi } from '@/repositories/admin';
import { penaltiesApi } from '@/repositories/penalties';
import type { VendorPenalty } from '@/repositories/penalties';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { StatusBadge } from '@/components/ui/status';
import { Badge } from '@/components/ui/badge';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Pagination } from '@/components/ui/pagination';
import { BackLink, InfoGrid } from '@/components/people/history';
import { PenaltiesTable, PenaltySummaryCards } from '@/components/penalties/penalties-table';
import { WaivePenaltyModal } from '@/components/penalties/waive-penalty-modal';
import { AddPenaltyModal } from '@/components/penalties/add-penalty-modal';
import { canManagePenalties, canWaivePenalties } from '@/components/penalties/penalty-meta';
import { ChangeRequestList } from '@/components/vendors/change-requests';
import { useAuthStore } from '@/store/authStore';
import { cn, formatCompactCurrency, formatDateTime, formatNumber } from '@/lib/utils';
import type { AdminVendorDetail } from '@/typings/models';

const typeLabel: Record<string, string> = { restaurant: 'Restaurant', grocery: 'Grocery store' };
type Tab = 'overview' | 'penalties' | 'approvals';
const TABS: Tab[] = ['overview', 'penalties', 'approvals'];

export function VendorDetailPage() {
  const { id } = useParams();
  const vendorId = Number(id);
  const [params, setParams] = useSearchParams();
  const tab: Tab = TABS.includes(params.get('tab') as Tab) ? (params.get('tab') as Tab) : 'overview';
  const profile = useAuthStore((s) => s.profile);
  const canManage = canManagePenalties(profile);
  const canWaive = canWaivePenalties(profile);
  const [adding, setAdding] = useState(false);

  const { data: vendor, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-vendor-review', vendorId],
    queryFn: () => vendorsApi.get(vendorId),
    enabled: Number.isFinite(vendorId) && vendorId > 0,
  });

  if (!Number.isFinite(vendorId) || vendorId <= 0) return <ErrorState message="Unknown vendor" />;
  if (isLoading) return <Skeleton className="p-6" />;
  if (isError || !vendor) return <ErrorState onRetry={() => void refetch()} />;

  const selectTab = (next: Tab) => {
    const p = new URLSearchParams(params);
    if (next === 'overview') p.delete('tab');
    else p.set('tab', next);
    setParams(p, { replace: true });
  };

  return (
    <>
      <BackLink to="/vendors" label="Vendors" />
      <PageHeader
        title={vendor.business_name}
        description={`${typeLabel[vendor.vendor_type] ?? vendor.vendor_type} · #${vendor.id}`}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <StatusBadge status={vendor.status} />
            <Button asChild variant="outline" size="sm">
              <Link to={`/orders?vendor_id=${vendor.id}&vendor_name=${encodeURIComponent(vendor.business_name)}`}>
                <ReceiptText className="h-3.5 w-3.5" /> Orders
              </Link>
            </Button>
            {canManage && (
              <Button size="sm" variant="danger" onClick={() => setAdding(true)}>
                <Plus className="h-3.5 w-3.5" /> Add penalty
              </Button>
            )}
          </div>
        }
      />

      <div role="tablist" aria-label="Vendor sections" className="mb-4 flex gap-1 border-b border-ink-100">
        {TABS.map((t) => (
          <button
            key={t}
            type="button"
            role="tab"
            aria-selected={tab === t}
            onClick={() => selectTab(t)}
            className={cn(
              '-mb-px border-b-2 px-4 py-2 text-sm font-semibold capitalize transition-colors',
              tab === t ? 'border-brand-600 text-brand-700' : 'border-transparent text-neutral-500 hover:text-neutral-800',
            )}
          >
            {t}
            {t === 'approvals' && (vendor.pending_change_requests_count ?? 0) > 0 && (
              <span className="ml-1.5 rounded-full bg-amber-100 px-1.5 py-0.5 text-[11px] font-bold text-amber-800" aria-label="pending approvals">
                {vendor.pending_change_requests_count}
              </span>
            )}
          </button>
        ))}
      </div>

      {tab === 'overview' && <Overview vendor={vendor} />}
      {tab === 'penalties' && <VendorPenaltiesTab vendorId={vendor.id} canWaive={canWaive} />}
      {tab === 'approvals' && (
        <ChangeRequestList
          filters={{ vendor_id: vendor.id, status: 'all' }}
          showVendor={false}
          empty="This vendor has not asked to change its opening hours or bank account."
        />
      )}

      <AddPenaltyModal
        open={adding}
        onOpenChange={setAdding}
        vendor={{ id: vendor.id, business_name: vendor.business_name, vendor_type: vendor.vendor_type }}
        onCreated={() => selectTab('penalties')}
      />
    </>
  );
}

function Overview({ vendor }: { vendor: AdminVendorDetail }) {
  const outlets = [...(vendor.restaurants ?? []), ...(vendor.stores ?? [])];
  return (
    <div className="grid gap-4 lg:grid-cols-2">
      <Card>
        <InfoGrid
          rows={[
            ['Owner', vendor.owner_name ?? vendor.user?.name ?? '—'],
            ['Phone', vendor.phone ?? vendor.user?.phone ?? '—'],
            ['Email', vendor.email ?? vendor.user?.email ?? '—'],
            ['Commission', `${vendor.commission_rate}%`],
            ['Orders', formatNumber(vendor.orders_count ?? 0)],
            ['Gross sales', vendor.gross_order_value ? formatCompactCurrency(vendor.gross_order_value) : '—'],
            ['Joined', formatDateTime(vendor.created_at)],
            ['Address', vendor.address ?? '—'],
          ]}
        />
      </Card>
      <Card>
        <p className="mb-3 text-sm font-semibold text-neutral-900">Outlets</p>
        {outlets.length === 0 ? (
          <p className="text-sm text-neutral-500">No outlets yet.</p>
        ) : (
          <ul className="space-y-2">
            {outlets.map((o) => (
              <li key={`${o.id}-${o.name}`} className="flex items-center justify-between rounded-lg border border-ink-100 px-3 py-2 text-sm">
                <span className="font-medium text-neutral-900">{o.name}</span>
                {o.is_open ? <Badge tone="success">Open</Badge> : <Badge>Closed</Badge>}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </div>
  );
}

function VendorPenaltiesTab({ vendorId, canWaive }: { vendorId: number; canWaive: boolean }) {
  const [page, setPage] = useState(1);
  const [waiving, setWaiving] = useState<VendorPenalty | null>(null);
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-vendor-penalties', 'vendor', vendorId, page],
    queryFn: () => penaltiesApi.list({ vendor_id: vendorId, page }),
    placeholderData: keepPreviousData,
  });

  if (isLoading) return <Skeleton className="p-6" />;
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />;

  return (
    <>
      <PenaltySummaryCards summary={data.summary} />
      <Card className="mt-4 px-0 py-0">
        <PenaltiesTable rows={data.data} showVendor={false} canWaive={canWaive} onWaive={setWaiving} empty="This vendor has no penalties." />
        <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
      </Card>
      <p className="mt-3 text-xs text-neutral-500">
        <Link to={`/vendor-penalties?vendor_id=${vendorId}`} className="text-brand-700 hover:underline">
          Open in Vendor penalties
        </Link>{' '}
        for date and status filters.
      </p>
      <WaivePenaltyModal penalty={waiving} onClose={() => setWaiving(null)} />
    </>
  );
}
