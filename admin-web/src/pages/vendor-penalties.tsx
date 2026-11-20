import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Plus, RefreshCw, Settings2 } from 'lucide-react';
import { penaltiesApi, PENALTY_REASONS } from '@/repositories/penalties';
import type { PenaltyReason, PenaltyStatus, VendorPenalty } from '@/repositories/penalties';
import { vendorsApi, zonesApi } from '@/repositories/admin';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Pagination } from '@/components/ui/pagination';
import { DateRangeFilter } from '@/components/ui/date-range-filter';
import { PenaltiesTable, PenaltySummaryCards } from '@/components/penalties/penalties-table';
import { WaivePenaltyModal } from '@/components/penalties/waive-penalty-modal';
import { AddPenaltyModal } from '@/components/penalties/add-penalty-modal';
import { REASON_LABELS, STATUS_LABELS, canManagePenalties, canWaivePenalties } from '@/components/penalties/penalty-meta';
import { useAuthStore } from '@/store/authStore';

export function VendorPenaltiesPage() {
  const profile = useAuthStore((s) => s.profile);
  const canManage = canManagePenalties(profile);
  const canWaive = canWaivePenalties(profile);
  const [params, setParams] = useSearchParams();
  const vendorId = Number(params.get('vendor_id')) || null;
  const zoneId = Number(params.get('zone_id')) || null;
  const [reason, setReason] = useState<PenaltyReason | ''>(() => (PENALTY_REASONS.includes(params.get('reason') as PenaltyReason) ? (params.get('reason') as PenaltyReason) : ''));
  const [status, setStatus] = useState<PenaltyStatus | ''>('');
  const [range, setRange] = useState({ from: '', to: '' });
  const [page, setPage] = useState(1);
  const [waiving, setWaiving] = useState<VendorPenalty | null>(null);
  const [adding, setAdding] = useState(false);

  const { data, isLoading, isError, refetch, isFetching } = useQuery({
    queryKey: ['admin-vendor-penalties', 'list', { page, zoneId, vendorId, reason, status, ...range }],
    queryFn: () =>
      penaltiesApi.list({ page, zone_id: zoneId, vendor_id: vendorId, reason, status, from: range.from || null, to: range.to || null }),
    placeholderData: keepPreviousData,
  });

  const zones = useQuery({
    queryKey: ['admin-zones-for-penalties'],
    queryFn: () => zonesApi.list({ per_page: 100 }),
    staleTime: 5 * 60_000,
  });

  // The vendor list follows the zone filter: only vendors in the chosen zone.
  const vendors = useQuery({
    queryKey: ['admin-vendors-for-penalties', zoneId],
    queryFn: () => vendorsApi.list({ per_page: 500, zone_id: zoneId }),
    staleTime: 5 * 60_000,
  });
  const selectedVendor = vendors.data?.data.find((v) => v.id === vendorId) ?? null;

  const setVendor = (id: string) => {
    const next = new URLSearchParams(params);
    if (id) next.set('vendor_id', id);
    else next.delete('vendor_id');
    setParams(next, { replace: true });
    setPage(1);
  };

  const setZone = (id: string) => {
    const next = new URLSearchParams(params);
    if (id) next.set('zone_id', id);
    else next.delete('zone_id');
    // A vendor picked under another zone no longer matches the list.
    next.delete('vendor_id');
    setParams(next, { replace: true });
    setPage(1);
  };

  return (
    <>
      <PageHeader
        title="Vendor penalties"
        description="Charges for out-of-stock items, closed stores and other vendor-side issues. Applied penalties are deducted from the vendor's next settlement; waiving one credits it back."
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" size="sm" onClick={() => void refetch()}>
              <RefreshCw className="h-3.5 w-3.5" /> Refresh
            </Button>
            <Button asChild variant="outline" size="sm">
              <Link to="/vendor-penalty-rules">
                <Settings2 className="h-3.5 w-3.5" /> Rules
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

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Select aria-label="Filter by zone" className="w-48" value={zoneId ? String(zoneId) : ''} onChange={(e) => setZone(e.target.value)}>
          <option value="">All zones</option>
          {(zones.data?.data ?? []).map((z) => (
            <option key={z.id} value={z.id}>
              {z.name}
            </option>
          ))}
        </Select>
        <Select aria-label="Filter by vendor" className="w-60" value={vendorId ? String(vendorId) : ''} onChange={(e) => setVendor(e.target.value)}>
          <option value="">{zoneId ? 'All vendors in zone' : 'All vendors'}</option>
          {(vendors.data?.data ?? []).map((v) => (
            <option key={v.id} value={v.id}>
              {v.business_name}
            </option>
          ))}
        </Select>
        <Select
          aria-label="Filter by reason"
          className="w-44"
          value={reason}
          onChange={(e) => {
            setReason(e.target.value as PenaltyReason | '');
            setPage(1);
          }}
        >
          <option value="">All reasons</option>
          {PENALTY_REASONS.map((r) => (
            <option key={r} value={r}>
              {REASON_LABELS[r]}
            </option>
          ))}
        </Select>
        <Select
          aria-label="Filter by status"
          className="w-40"
          value={status}
          onChange={(e) => {
            setStatus(e.target.value as PenaltyStatus | '');
            setPage(1);
          }}
        >
          <option value="">All statuses</option>
          {(Object.keys(STATUS_LABELS) as PenaltyStatus[]).map((s) => (
            <option key={s} value={s}>
              {STATUS_LABELS[s]}
            </option>
          ))}
        </Select>
        <DateRangeFilter
          from={range.from}
          to={range.to}
          onChange={(r) => {
            setRange(r);
            setPage(1);
          }}
        />
      </div>

      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <div className={isFetching ? 'opacity-70 transition-opacity' : 'transition-opacity'}>
          <PenaltySummaryCards summary={data.summary} />
          <Card className="mt-4 px-0 py-0">
            <PenaltiesTable rows={data.data} canWaive={canWaive} onWaive={setWaiving} />
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </Card>
        </div>
      )}

      <WaivePenaltyModal penalty={waiving} onClose={() => setWaiving(null)} />
      <AddPenaltyModal
        open={adding}
        onOpenChange={setAdding}
        vendor={selectedVendor ? { id: selectedVendor.id, business_name: selectedVendor.business_name, vendor_type: selectedVendor.vendor_type } : null}
        vendorOptions={(vendors.data?.data ?? []).map((v) => ({ id: v.id, business_name: v.business_name, vendor_type: v.vendor_type }))}
      />
    </>
  );
}
