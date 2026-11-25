import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Download, MapPinPlus, RefreshCw, Search, Users, Vote } from 'lucide-react';
import { areaRequestsApi, AREA_SERVICES, createZoneLink } from '@/repositories/areaRequests';
import type { AreaRequest, AreaService } from '@/repositories/areaRequests';
import { mapsApi } from '@/repositories/admin';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input, Select } from '@/components/ui/input';
import { Pagination } from '@/components/ui/pagination';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { StatCard } from '@/components/ui/stat';
import { DateRangeFilter } from '@/components/ui/date-range-filter';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { toast } from '@/components/ui/toast';
import { AreaRequestsMap } from '@/components/zones/AreaRequestsMap';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';
import { cn } from '@/lib/utils';

const PER_PAGE = 25;

const SERVICE_LABELS: Record<AreaService, string> = {
  food: 'Food',
  grocery: 'Grocery',
  ride: 'Rides',
  all: 'Everything',
};

function formatDate(value: string | null): string {
  if (!value) return '—';
  const date = new Date(value.replace(' ', 'T'));
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

function ServicesWanted({ area }: { area: AreaRequest }) {
  const wanted = AREA_SERVICES.filter((s) => area.services[s] > 0);
  if (wanted.length === 0) return <span className="text-xs text-neutral-400">—</span>;
  return (
    <div className="flex flex-wrap gap-1">
      {wanted.map((s) => (
        <Badge key={s} tone={s === 'food' ? 'info' : s === 'grocery' ? 'accent' : s === 'ride' ? 'violet' : 'neutral'} className="normal-case">
          {SERVICE_LABELS[s]} <span className="tabular-nums">{area.services[s]}</span>
        </Badge>
      ))}
    </div>
  );
}

/**
 * "Area requests": unserved areas ranked by customer votes ("Vote to bring
 * Vooket to your area"), with a map and a shortcut to open a zone there.
 */
export function AreaRequestsPage() {
  const navigate = useNavigate();
  const profile = useAuthStore((s) => s.profile);
  const canExport = hasPermission(profile, 'area_requests.export');
  const canCreateZone = hasPermission(profile, 'zones.create');
  const [state, setState] = useState('');
  const [district, setDistrict] = useState('');
  const [service, setService] = useState<AreaService | ''>('');
  const [search, setSearch] = useState('');
  const [range, setRange] = useState({ from: '', to: '' });
  const [page, setPage] = useState(1);
  const [selectedKey, setSelectedKey] = useState<string | null>(null);
  const [downloading, setDownloading] = useState(false);

  const filters = {
    state: state || undefined,
    district: district || undefined,
    service: service || undefined,
    search: search.trim() || undefined,
    from: range.from || undefined,
    to: range.to || undefined,
  };

  const { data, isLoading, isError, refetch, isFetching } = useQuery({
    queryKey: ['admin-area-requests', { page, ...filters }],
    queryFn: () => areaRequestsApi.list({ page, per_page: PER_PAGE, ...filters }),
    placeholderData: keepPreviousData,
  });

  const options = useQuery({
    queryKey: ['admin-area-requests-filters', state],
    queryFn: () => areaRequestsApi.filterOptions(state || undefined),
    staleTime: 5 * 60_000,
  });

  const maps = useQuery({ queryKey: ['maps-config'], queryFn: () => mapsApi.config(), staleTime: 5 * 60_000 });
  const publicKey = maps.data?.public_key ?? null;

  const download = async () => {
    setDownloading(true);
    try {
      await areaRequestsApi.download(filters);
    } catch (err) {
      toast(err instanceof Error ? err.message : 'Could not export area requests', 'error');
    } finally {
      setDownloading(false);
    }
  };

  const reset = (fn: () => void) => {
    fn();
    setPage(1);
  };

  const rows = data?.data ?? [];

  return (
    <>
      <PageHeader
        title="Area requests"
        description="Unserved areas where customers voted to bring Vooket. The most-voted areas are where to open next."
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" size="sm" onClick={() => void refetch()}>
              <RefreshCw className="h-3.5 w-3.5" /> Refresh
            </Button>
            {canExport && (
              <Button variant="outline" size="sm" loading={downloading} onClick={() => void download()}>
                <Download className="h-3.5 w-3.5" /> Export CSV
              </Button>
            )}
          </div>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="relative w-full max-w-xs">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <Input
            aria-label="Search areas"
            placeholder="Locality, district or pincode…"
            value={search}
            onChange={(e) => reset(() => setSearch(e.target.value))}
            className="pl-9"
          />
        </div>
        <Select
          aria-label="Filter by state"
          className="w-44"
          value={state}
          onChange={(e) =>
            reset(() => {
              setState(e.target.value);
              setDistrict('');
            })
          }
        >
          <option value="">All states</option>
          {(options.data?.states ?? []).map((s) => (
            <option key={s} value={s}>
              {s}
            </option>
          ))}
        </Select>
        <Select aria-label="Filter by district" className="w-44" value={district} onChange={(e) => reset(() => setDistrict(e.target.value))}>
          <option value="">All districts</option>
          {(options.data?.districts ?? []).map((d) => (
            <option key={d} value={d}>
              {d}
            </option>
          ))}
        </Select>
        <Select
          aria-label="Filter by service"
          className="w-40"
          value={service}
          onChange={(e) => reset(() => setService(e.target.value as AreaService | ''))}
        >
          <option value="">All services</option>
          {AREA_SERVICES.map((s) => (
            <option key={s} value={s}>
              {SERVICE_LABELS[s]}
            </option>
          ))}
        </Select>
        <DateRangeFilter from={range.from} to={range.to} onChange={(r) => reset(() => setRange(r))} />
      </div>

      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <div className={cn('space-y-4 transition-opacity', isFetching && 'opacity-70')}>
          <div className="grid gap-3 sm:grid-cols-2">
            <StatCard label="Votes" value={data.summary.total_votes} icon={Vote} tone="brand" />
            <StatCard label="Areas requested" value={data.summary.areas} icon={Users} tone="violet" />
          </div>

          <AreaRequestsMap publicKey={publicKey} areas={rows} selectedKey={selectedKey} onSelect={(a) => setSelectedKey(a.area_key)} />

          <Card className="px-0 py-0">
            {rows.length === 0 ? (
              <div className="p-6 text-center text-sm text-neutral-500">No votes match these filters yet.</div>
            ) : (
              <Table className="table-fixed">
                <THead>
                  <THeadRow>
                    <THeadCell compact className="w-12">#</THeadCell>
                    <THeadCell compact className="w-[26%]">Area</THeadCell>
                    <THeadCell compact className="w-[11%] text-right">Votes</THeadCell>
                    <THeadCell compact className="w-[13%] text-right">Unique voters</THeadCell>
                    <THeadCell compact className="w-[20%]">Services wanted</THeadCell>
                    <THeadCell compact className="w-[15%]">Last vote</THeadCell>
                    <THeadCell compact className="w-36 text-right">
                      <span className="sr-only">Actions</span>
                    </THeadCell>
                  </THeadRow>
                </THead>
                <TBody>
                  {rows.map((area, index) => (
                    <TRow
                      key={area.area_key}
                      clickable
                      selected={area.area_key === selectedKey}
                      onClick={() => setSelectedKey(area.area_key)}
                    >
                      <TCell compact className="tabular-nums text-neutral-400">
                        {(data.current_page - 1) * data.per_page + index + 1}
                      </TCell>
                      <TCell compact>
                        <p className="font-semibold leading-snug text-neutral-900">{area.area_label ?? area.area_key}</p>
                        <p className="text-xs text-neutral-400">
                          {[area.district, area.state, area.pincode].filter(Boolean).join(' · ') || 'Location grid cell'}
                        </p>
                      </TCell>
                      <TCell compact className="text-right text-base font-semibold tabular-nums text-neutral-900">
                        {area.votes}
                      </TCell>
                      <TCell compact className="text-right tabular-nums">
                        {area.unique_voters}
                        <p className="text-[10px] text-neutral-400">{area.signed_in_voters} signed in</p>
                      </TCell>
                      <TCell compact>
                        <ServicesWanted area={area} />
                      </TCell>
                      <TCell compact className="text-xs text-neutral-500">
                        {formatDate(area.last_vote_at)}
                      </TCell>
                      <TCell compact className="text-right">
                        {canCreateZone && (
                          <Button
                            size="sm"
                            variant="outline"
                            aria-label={`Create zone at ${area.area_label ?? area.area_key}`}
                            onClick={(e) => {
                              e.stopPropagation();
                              navigate(createZoneLink(area));
                            }}
                          >
                            <MapPinPlus className="h-3.5 w-3.5" /> Create zone here
                          </Button>
                        )}
                      </TCell>
                    </TRow>
                  ))}
                </TBody>
              </Table>
            )}
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </Card>
        </div>
      )}
    </>
  );
}

export default AreaRequestsPage;
