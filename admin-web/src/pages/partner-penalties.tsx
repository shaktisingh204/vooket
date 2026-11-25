import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Plus, RefreshCw, Settings2 } from 'lucide-react';
import { partnerPenaltiesApi, partnerPenaltyReasonsApi, PARTY_LABELS } from '@/repositories/partner-penalties';
import type { PartnerPenalty, PartnerPenaltyStatus, PartyType } from '@/repositories/partner-penalties';
import { zonesApi } from '@/repositories/admin';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Pagination } from '@/components/ui/pagination';
import { DateRangeFilter } from '@/components/ui/date-range-filter';
import { STATUS_LABELS } from '@/components/penalties/penalty-meta';
import { PartnerPenaltiesTable, PartnerPenaltySummaryCards, canApplyPartnerPenalties, canWaivePartnerPenalties } from '@/components/partner-penalties/partner-penalties-table';
import { ApplyPartnerPenaltyModal, WaivePartnerPenaltyModal } from '@/components/partner-penalties/partner-penalty-modals';
import { useAuthStore } from '@/store/authStore';

/**
 * Delivery partner and rider penalties. Filters narrow Zone -> Partner ->
 * Reason -> Status; the partner list follows the chosen zone.
 */
export function PartnerPenaltiesPage() {
  const profile = useAuthStore((s) => s.profile);
  const canApply = canApplyPartnerPenalties(profile);
  const canWaive = canWaivePartnerPenalties(profile);
  const [params, setParams] = useSearchParams();
  const partyType: PartyType = params.get('party_type') === 'driver' ? 'driver' : 'delivery_partner';
  const zoneId = Number(params.get('zone_id')) || null;
  const partyId = Number(params.get('party_id')) || null;
  const [reason, setReason] = useState('');
  const [status, setStatus] = useState<PartnerPenaltyStatus | ''>('');
  const [range, setRange] = useState({ from: '', to: '' });
  const [page, setPage] = useState(1);
  const [adding, setAdding] = useState(false);
  const [waiving, setWaiving] = useState<PartnerPenalty | null>(null);

  const setParam = (changes: Record<string, string | null>) => {
    const next = new URLSearchParams(params);
    for (const [key, value] of Object.entries(changes)) {
      if (value) next.set(key, value);
      else next.delete(key);
    }
    setParams(next, { replace: true });
    setPage(1);
  };

  const { data, isLoading, isError, refetch, isFetching } = useQuery({
    queryKey: ['admin-partner-penalties', 'list', { page, partyType, zoneId, partyId, reason, status, ...range }],
    queryFn: () =>
      partnerPenaltiesApi.list({
        page,
        party_type: partyType,
        zone_id: zoneId,
        delivery_partner_id: partyType === 'delivery_partner' ? partyId : null,
        driver_id: partyType === 'driver' ? partyId : null,
        reason: reason || null,
        status,
        from: range.from || null,
        to: range.to || null,
      }),
    placeholderData: keepPreviousData,
  });

  const zones = useQuery({ queryKey: ['admin-zones-for-partner-penalties'], queryFn: () => zonesApi.list({ per_page: 100 }), staleTime: 5 * 60_000 });
  const parties = useQuery({
    queryKey: ['admin-partner-penalty-parties', partyType, zoneId],
    queryFn: () => partnerPenaltiesApi.parties(partyType, zoneId),
    staleTime: 60_000,
  });
  const reasons = useQuery({ queryKey: ['admin-partner-penalty-reasons'], queryFn: () => partnerPenaltyReasonsApi.list(), staleTime: 60_000 });

  const partyOptions = (parties.data ?? []).map((p) => ({ type: partyType, id: p.id, name: p.name ?? `${PARTY_LABELS[partyType]} #${p.id}` }));
  const selected = partyOptions.find((p) => p.id === partyId) ?? null;
  const who = partyType === 'driver' ? 'riders' : 'partners';

  return (
    <>
      <PageHeader
        title="Partner penalties"
        description="Penalties for delivery partners and riders. Applied penalties are deducted from their wallet and next payout; waiving one credits back anything already taken."
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" size="sm" onClick={() => void refetch()}>
              <RefreshCw className="h-3.5 w-3.5" /> Refresh
            </Button>
            <Button asChild variant="outline" size="sm">
              <Link to="/partner-penalty-reasons">
                <Settings2 className="h-3.5 w-3.5" /> Reasons
              </Link>
            </Button>
            {canApply && (
              <Button size="sm" variant="danger" onClick={() => setAdding(true)}>
                <Plus className="h-3.5 w-3.5" /> Apply penalty
              </Button>
            )}
          </div>
        }
      />

      <div className="mb-3 inline-flex rounded-xl border border-ink-100 bg-white p-1" role="tablist" aria-label="Partner type">
        {(['delivery_partner', 'driver'] as PartyType[]).map((type) => (
          <button
            key={type}
            type="button"
            role="tab"
            aria-selected={partyType === type}
            onClick={() => setParam({ party_type: type === 'driver' ? 'driver' : null, party_id: null })}
            className={`rounded-lg px-3 py-1.5 text-sm font-semibold ${partyType === type ? 'bg-brand-600 text-white' : 'text-neutral-600 hover:bg-ink-50'}`}
          >
            {type === 'driver' ? 'Riders' : 'Delivery partners'}
          </button>
        ))}
      </div>

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Select aria-label="Filter by zone" className="w-48" value={zoneId ? String(zoneId) : ''} onChange={(e) => setParam({ zone_id: e.target.value || null, party_id: null })}>
          <option value="">All zones</option>
          {(zones.data?.data ?? []).map((z) => (
            <option key={z.id} value={z.id}>
              {z.name}
            </option>
          ))}
        </Select>
        <Select aria-label="Filter by partner" className="w-60" value={partyId ? String(partyId) : ''} onChange={(e) => setParam({ party_id: e.target.value || null })}>
          <option value="">{zoneId ? `All ${who} in zone` : `All ${who}`}</option>
          {partyOptions.map((p) => (
            <option key={p.id} value={p.id}>
              {p.name}
            </option>
          ))}
        </Select>
        <Select
          aria-label="Filter by reason"
          className="w-56"
          value={reason}
          onChange={(e) => {
            setReason(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All reasons</option>
          {(reasons.data?.reasons ?? []).map((r) => (
            <option key={r.id} value={r.code}>
              {r.label}
            </option>
          ))}
        </Select>
        <Select
          aria-label="Filter by status"
          className="w-40"
          value={status}
          onChange={(e) => {
            setStatus(e.target.value as PartnerPenaltyStatus | '');
            setPage(1);
          }}
        >
          <option value="">All statuses</option>
          {(Object.keys(STATUS_LABELS) as PartnerPenaltyStatus[]).map((s) => (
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
          <PartnerPenaltySummaryCards summary={data.summary} />
          <Card className="mt-4 px-0 py-0">
            <PartnerPenaltiesTable rows={data.data} canWaive={canWaive} onWaive={setWaiving} />
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </Card>
        </div>
      )}

      <WaivePartnerPenaltyModal penalty={waiving} onClose={() => setWaiving(null)} />
      <ApplyPartnerPenaltyModal open={adding} onOpenChange={setAdding} party={selected} options={partyOptions} />
    </>
  );
}
