import { useState } from 'react';
import { Link } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { Plus } from 'lucide-react';
import { partnerPenaltiesApi } from '@/repositories/partner-penalties';
import type { PartnerPenalty } from '@/repositories/partner-penalties';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Pagination } from '@/components/ui/pagination';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { useAuthStore } from '@/store/authStore';
import { hasPermission } from '@/lib/permissions';
import { formatCurrency } from '@/lib/utils';
import { PartnerPenaltiesTable, canApplyPartnerPenalties, canWaivePartnerPenalties } from './partner-penalties-table';
import { ApplyPartnerPenaltyModal, WaivePartnerPenaltyModal } from './partner-penalty-modals';
import type { PenaltyPartyRef } from './partner-penalty-modals';

/**
 * Penalties card on a delivery partner's or rider's detail page: their
 * penalties, apply a new one and waive an applied one.
 */
export function PartnerPenaltyPanel({ party }: { party: PenaltyPartyRef }) {
  const profile = useAuthStore((s) => s.profile);
  const canView = hasPermission(profile, 'partner_penalties.view');
  const canApply = canApplyPartnerPenalties(profile);
  const canWaive = canWaivePartnerPenalties(profile);
  const [page, setPage] = useState(1);
  const [adding, setAdding] = useState(false);
  const [waiving, setWaiving] = useState<PartnerPenalty | null>(null);
  const filter = party.type === 'driver' ? { driver_id: party.id } : { delivery_partner_id: party.id };

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-partner-penalties', party.type, party.id, page],
    queryFn: () => partnerPenaltiesApi.list({ ...filter, party_type: party.type, page, per_page: 10 }),
    enabled: canView,
  });

  if (!canView) return null;

  const listLink = `/partner-penalties?${new URLSearchParams({ party_type: party.type, party_id: String(party.id) }).toString()}`;

  return (
    <Card className="mb-4 px-0 py-0" aria-label="Penalties">
      <div className="flex flex-wrap items-center justify-between gap-2 px-5 pt-4">
        <div>
          <p className="text-sm font-semibold text-neutral-900">Penalties</p>
          {data && (
            <p className="text-xs text-neutral-500">
              {data.summary.total_count} applied · {formatCurrency(data.summary.total_amount)}
              {data.summary.waived_count > 0 ? ` · ${data.summary.waived_count} waived` : ''}
            </p>
          )}
        </div>
        <div className="flex items-center gap-2">
          <Link to={listLink} className="text-sm font-semibold text-brand-600 hover:underline">
            Open in Partner penalties
          </Link>
          {canApply && (
            <Button size="sm" variant="danger" onClick={() => setAdding(true)}>
              <Plus className="h-3.5 w-3.5" /> Apply penalty
            </Button>
          )}
        </div>
      </div>
      <div className="mt-3">
        {isLoading ? (
          <Skeleton className="p-6" />
        ) : isError || !data ? (
          <ErrorState onRetry={() => void refetch()} />
        ) : (
          <>
            <PartnerPenaltiesTable rows={data.data} showParty={false} canWaive={canWaive} onWaive={setWaiving} empty="No penalties yet." />
            {data.last_page > 1 && <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}
          </>
        )}
      </div>
      <ApplyPartnerPenaltyModal open={adding} onOpenChange={setAdding} party={party} />
      <WaivePartnerPenaltyModal penalty={waiving} onClose={() => setWaiving(null)} />
    </Card>
  );
}
