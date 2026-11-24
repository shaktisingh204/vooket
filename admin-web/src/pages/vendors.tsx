import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { Search, RefreshCw, Eye, LogIn, MoreHorizontal, Check, X, Ban, RotateCcw } from 'lucide-react';
import { vendorsApi, settingsApi } from '@/repositories/admin';
import type { AdminVendor } from '@/typings/models';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Avatar } from '@/components/ui/avatar';
import { Pagination } from '@/components/ui/pagination';
import { StatusBadge } from '@/components/ui/status';
import { VendorReviewModal } from '@/components/review/vendor-review-modal';
import { ImpersonateVendorModal } from '@/components/review/impersonate-vendor-modal';
import { toast } from '@/components/ui/toast';
import { Dropdown } from '@/components/ui/dropdown';
import { EMPTY_GEOGRAPHY, GeographySelects, type GeographyValue } from '@/components/stores/GeographySelects';
import { formatCompactCurrency, formatDate, timeFromNow } from '@/lib/utils';

const typeLabel: Record<string, string> = { restaurant: 'Restaurant', grocery: 'Grocery store' };

export function VendorsPage() {
  const qc = useQueryClient();
  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState('');
  const [vendorType, setVendorType] = useState<'' | 'restaurant' | 'grocery'>('');
  const [geography, setGeography] = useState<GeographyValue>(EMPTY_GEOGRAPHY);
  const [impersonateTarget, setImpersonateTarget] = useState<AdminVendor | null>(null);

  // Store rows link here with ?review=<vendor id> to open the vendor's details.
  const [searchParams, setSearchParams] = useSearchParams();
  const reviewParam = Number(searchParams.get('review'));
  const [reviewId, setReviewIdState] = useState<number | null>(reviewParam > 0 ? reviewParam : null);
  const setReviewId = (id: number | null) => {
    setReviewIdState(id);
    if (id === null && searchParams.has('review')) {
      searchParams.delete('review');
      setSearchParams(searchParams, { replace: true });
    }
  };

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-vendors', page, search, status, vendorType, geography],
    queryFn: () =>
      vendorsApi.list({ page, search: search || null, status: status || null, vendor_type: vendorType || null, ...geography }),
  });

  const { data: commissionSettings } = useQuery({
    queryKey: ['admin-app-settings-commission'],
    queryFn: () => settingsApi.list('commission'),
  });
  const foodCommissionSetting = commissionSettings?.data?.find((s) => s.key === 'food_commission');
  const foodCommissionDefault =
    foodCommissionSetting?.value !== undefined && foodCommissionSetting?.value !== null
      ? Number(foodCommissionSetting.value)
      : null;

  const reviewMutation = useMutation({
    mutationFn: ({
      id,
      action,
      reason,
      commissionRate,
    }: {
      id: number;
      action: 'approve' | 'reject' | 'suspend' | 'reactivate';
      reason?: string;
      commissionRate?: number;
    }) => {
      const body: {
        action: typeof action;
        rejection_reason?: string;
        suspension_reason?: string;
        commission_rate?: number;
      } = { action };
      if (action === 'reject') body.rejection_reason = reason ?? window.prompt('Rejection reason', 'Documents incomplete') ?? undefined;
      if (action === 'suspend') body.suspension_reason = window.prompt('Suspension reason', 'Policy violation') ?? undefined;
      if (commissionRate !== undefined) body.commission_rate = commissionRate;
      return vendorsApi.review(id, body);
    },
    onSuccess: (_d, vars) => {
      toast(`Vendor ${vars.action === 'suspend' ? 'suspended' : `${vars.action}d`}`);
      setReviewId(null);
      void qc.invalidateQueries({ queryKey: ['admin-vendors'] });
      void qc.invalidateQueries({ queryKey: ['admin-dashboard'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Action failed', 'error'),
  });

  const commissionMutation = useMutation({
    mutationFn: ({ id, rate }: { id: number; rate: number }) => vendorsApi.updateCommission(id, rate),
    onSuccess: () => {
      toast('Commission updated');
      void qc.invalidateQueries({ queryKey: ['admin-vendors'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Could not update commission', 'error'),
  });

  const editCommission = (id: number, current: string | number | null | undefined) => {
    const input = window.prompt('Commission rate (%) for this vendor', current != null ? String(current) : '');
    if (input === null) return;
    const rate = Number(input);
    if (!Number.isFinite(rate) || rate < 0 || rate > 100) {
      toast('Enter a commission between 0 and 100', 'error');
      return;
    }
    commissionMutation.mutate({ id, rate });
  };

  /**
   * Start a vendor impersonation session.
   *
   * The vendor panel opens in a NEW tab. The admin tab keeps its own session
   * untouched, so the administrator simply closes the vendor tab - or uses the
   * in-app "Exit vendor login" - and lands back on an authenticated Admin
   * panel. The URL is built by the backend, so the target origin is never
   * client-controlled.
   */
  const impersonateMutation = useMutation({
    mutationFn: ({ id, reason }: { id: number; reason?: string }) => vendorsApi.impersonate(id, reason),
    onSuccess: (res) => {
      setImpersonateTarget(null);
      const win = window.open(res.handoff_url, '_blank', 'noopener,noreferrer');
      if (!win) {
        // Popup blocked: still tell the user where to go rather than failing silently.
        toast('Allow pop-ups to open the vendor panel, or use the link below.', 'error');
        return;
      }
      toast(`Opened vendor panel as ${res.vendor.business_name}`);
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Could not start vendor session', 'error'),
  });

  return (
    <>
      <PageHeader
        title="Vendors"
        description="Restaurant and grocery vendor onboarding, approvals and commission"
        actions={
          <Button variant="outline" size="sm" onClick={() => void refetch()}>
            <RefreshCw className="h-3.5 w-3.5" /> Refresh
          </Button>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="relative">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <Input
            placeholder="Search partners…"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                setSearch(query.trim());
                setPage(1);
              }
            }}
            className="w-64 pl-9"
          />
        </div>
        <select
          className="h-10 rounded-lg border border-ink-200 bg-white px-3 text-sm"
          value={status}
          onChange={(e) => {
            setStatus(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All statuses</option>
          <option value="pending">Pending</option>
          <option value="approved">Approved</option>
          <option value="rejected">Rejected</option>
          <option value="suspended">Suspended</option>
        </select>
        <select
          className="h-10 rounded-lg border border-ink-200 bg-white px-3 text-sm"
          value={vendorType}
          onChange={(e) => {
            setVendorType(e.target.value as '' | 'restaurant' | 'grocery');
            setPage(1);
          }}
        >
          <option value="">All types</option>
          <option value="restaurant">Restaurants</option>
          <option value="grocery">Grocery stores</option>
        </select>
        <GeographySelects
          value={geography}
          onChange={(next) => {
            setGeography(next);
            setPage(1);
          }}
        />
      </div>

      <Card className="px-0 py-0">
        {isLoading ? (
          <Skeleton className="p-6" />
        ) : isError || !data ? (
          <ErrorState onRetry={() => void refetch()} />
        ) : (
          <>
            <Table className="table-fixed">
              <THead>
                <THeadRow>
                  <THeadCell compact className="w-[26%]">Vendor</THeadCell>
                  <THeadCell compact className="w-[16%]">Owner</THeadCell>
                  <THeadCell compact className="w-[17%]">Location</THeadCell>
                  <THeadCell compact className="w-[16%]">Business</THeadCell>
                  <THeadCell compact className="w-[12%]">Status</THeadCell>
                  <THeadCell compact className="w-[13%] text-right">
                    <span className="sr-only">Actions</span>
                  </THeadCell>
                </THeadRow>
              </THead>
              <TBody>
                {data.data.map((v) => (
                  <TRow key={v.id}>
                    <TCell compact>
                      <div className="flex items-start gap-2.5">
                        {v.logo ? <img src={v.logo} alt="" className="h-9 w-9 shrink-0 rounded-lg object-cover" /> : <Avatar name={v.business_name} />}
                        <div className="min-w-0">
                          <Link to={`/vendors/${v.id}`} className="font-semibold leading-snug text-neutral-900 hover:text-brand-700 hover:underline">
                            {v.business_name}
                          </Link>
                          <p className="text-xs text-neutral-400">
                            #{v.id} · {typeLabel[v.vendor_type] ?? v.vendor_type} ·{' '}
                            <button
                              type="button"
                              className="underline decoration-dotted hover:text-brand-700"
                              disabled={commissionMutation.isPending}
                              onClick={() => editCommission(v.id, v.commission_rate)}
                              title="Edit commission"
                            >
                              {v.commission_rate}%
                            </button>
                          </p>
                        </div>
                      </div>
                    </TCell>
                    <TCell compact>
                      <p className="text-sm">{v.owner_name ?? '—'}</p>
                      <p className="text-xs text-neutral-400">{v.phone ?? v.user?.phone}</p>
                    </TCell>
                    <TCell compact className="text-sm">
                      {v.zone ? (
                        <>
                          <p className="font-medium text-neutral-800">{v.zone.name}</p>
                          <p className="text-xs text-neutral-400">{[v.district?.name, v.state?.name].filter(Boolean).join(', ') || '—'}</p>
                        </>
                      ) : (
                        <span className="text-xs text-amber-600">Location not set</span>
                      )}
                    </TCell>
                    <TCell compact className="text-sm">
                      <p className="font-medium text-neutral-800">
                        {(v.restaurants_count ?? 0) + (v.stores_count ?? 0)} outlets · {v.orders_count ?? 0} orders
                      </p>
                      <p className="text-xs text-neutral-400">
                        {v.gross_order_value ? formatCompactCurrency(v.gross_order_value) : '₹0'} sales
                        {v.commission ? ` · ${formatCompactCurrency(v.commission)} commission` : ''}
                      </p>
                    </TCell>
                    <TCell compact>
                      <StatusBadge status={v.status} />
                      <p className="mt-1 text-xs text-neutral-400" title={timeFromNow(v.created_at)}>
                        Joined {formatDate(v.created_at)}
                      </p>
                    </TCell>
                    <TCell compact className="text-right">
                      <div className="flex items-center justify-end gap-1">
                        <Button size="sm" variant="outline" className="px-2" onClick={() => setReviewId(v.id)}>
                          <Eye className="h-3.5 w-3.5" /> Review
                        </Button>
                        <Dropdown
                          trigger={
                            <Button size="sm" variant="outline" className="px-2" aria-label={`More actions for ${v.business_name}`}>
                              <MoreHorizontal className="h-4 w-4" />
                            </Button>
                          }
                          items={[
                            ...(v.status === 'pending'
                              ? [
                                  {
                                    label: 'Approve',
                                    icon: <Check className="h-4 w-4" />,
                                    disabled: reviewMutation.isPending,
                                    onSelect: () =>
                                      reviewMutation.mutate({
                                        id: v.id,
                                        action: 'approve' as const,
                                        commissionRate: v.vendor_type === 'restaurant' ? (foodCommissionDefault ?? v.commission_rate) : undefined,
                                      }),
                                  },
                                  {
                                    label: 'Reject',
                                    icon: <X className="h-4 w-4" />,
                                    tone: 'danger' as const,
                                    disabled: reviewMutation.isPending,
                                    onSelect: () => reviewMutation.mutate({ id: v.id, action: 'reject' as const }),
                                  },
                                ]
                              : []),
                            ...(v.status === 'approved'
                              ? [
                                  {
                                    label: 'Suspend',
                                    icon: <Ban className="h-4 w-4" />,
                                    tone: 'danger' as const,
                                    disabled: reviewMutation.isPending,
                                    onSelect: () => reviewMutation.mutate({ id: v.id, action: 'suspend' as const }),
                                  },
                                ]
                              : []),
                            ...(v.status === 'suspended'
                              ? [
                                  {
                                    label: 'Reactivate',
                                    icon: <RotateCcw className="h-4 w-4" />,
                                    disabled: reviewMutation.isPending,
                                    onSelect: () => reviewMutation.mutate({ id: v.id, action: 'reactivate' as const }),
                                  },
                                ]
                              : []),
                            {
                              label: 'Login as vendor',
                              icon: <LogIn className="h-4 w-4" />,
                              disabled: impersonateMutation.isPending,
                              onSelect: () => setImpersonateTarget(v),
                            },
                          ]}
                        />
                      </div>
                    </TCell>
                  </TRow>
                ))}
              </TBody>
            </Table>
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </>
        )}
      </Card>

      <VendorReviewModal
        open={reviewId !== null}
        onOpenChange={(open) => {
          if (!open) setReviewId(null);
        }}
        id={reviewId ?? 0}
        busy={reviewMutation.isPending}
        onApprove={(commissionRate) => reviewId !== null && reviewMutation.mutate({ id: reviewId, action: 'approve', commissionRate })}
        onReject={(reason) => reviewId !== null && reviewMutation.mutate({ id: reviewId, action: 'reject', reason })}
        onSuspend={() => reviewId !== null && reviewMutation.mutate({ id: reviewId, action: 'suspend' })}
      />

      <ImpersonateVendorModal
        open={impersonateTarget !== null}
        onOpenChange={(open) => {
          if (!open) setImpersonateTarget(null);
        }}
        vendorId={impersonateTarget?.id ?? null}
        businessName={impersonateTarget?.business_name ?? ''}
        vendorType={impersonateTarget?.vendor_type ?? ''}
        vendorStatus={impersonateTarget?.status ?? ''}
        busy={impersonateMutation.isPending}
        onSubmit={(reason) =>
          impersonateTarget && impersonateMutation.mutate({ id: impersonateTarget.id, reason })
        }
      />
    </>
  );
}