import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Search, Plus, MoreHorizontal, Power, Star, Pencil, LogIn, Store as StoreIcon, X, ReceiptText, Package, FolderTree } from 'lucide-react';
import { restaurantsApi, storesApi, vendorsApi } from '@/repositories/admin';
import type { AdminRestaurant, AdminStore } from '@/typings/models';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { Dropdown } from '@/components/ui/dropdown';
import { Badge } from '@/components/ui/badge';
import { toast } from '@/components/ui/toast';
import { ImpersonateVendorModal } from '@/components/review/impersonate-vendor-modal';
import { EMPTY_GEOGRAPHY, GeographySelects, type GeographyValue } from '@/components/stores/GeographySelects';
import { OutletFormModal, STORE_TYPE_OPTIONS } from '@/components/outlets/outlet-form-modal';
import { formatCompactCurrency, openInNewTab } from '@/lib/utils';

type Outlet = AdminRestaurant | AdminStore;

/** Dark stores are platform-run and live on their own page (Dark stores). */
export type OutletKind = 'restaurant' | 'store';

interface ImpersonateTarget {
  vendorId: number;
  businessName: string;
  vendorType: string;
  vendorStatus: string;
}

const PAGE_COPY: Record<OutletKind, { title: string; description: string; search: string; add: string; empty: string }> = {
  restaurant: {
    title: 'Restaurants',
    description: 'Restaurant partners by state, district and zone',
    search: 'Search restaurants…',
    add: 'Add restaurant',
    empty: 'No restaurants match these filters.',
  },
  store: {
    title: 'Grocery Stores',
    description: 'Grocery store partners by state, district and zone',
    search: 'Search stores…',
    add: 'Add store',
    empty: 'No grocery stores match these filters.',
  },
};

const storeTypeLabel = (type?: string | null) => STORE_TYPE_OPTIONS.find((o) => o.value === type)?.label ?? type ?? '';

/**
 * Shared list for Restaurants and Grocery stores (dark stores have their own
 * admin-only page).
 *
 * Built to fit a 1366px laptop without horizontal scrolling: a fixed table
 * layout, wrapping cells, merged columns (location, performance) and one
 * actions menu per row instead of a row of buttons.
 */
export function OutletListPage({ kind }: { kind: OutletKind }) {
  const qc = useQueryClient();
  const navigate = useNavigate();
  const copy = PAGE_COPY[kind];
  const isRestaurant = kind === 'restaurant';
  const queryKey = isRestaurant ? 'admin-restaurants' : 'admin-stores';

  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [geography, setGeography] = useState<GeographyValue>(EMPTY_GEOGRAPHY);
  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<Outlet | null>(null);
  const [impersonateTarget, setImpersonateTarget] = useState<ImpersonateTarget | null>(null);

  const filters = { page, search: search || null, ...geography };

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: [queryKey, kind, filters],
    queryFn: (): Promise<{ data: Outlet[]; current_page: number; last_page: number; total: number }> =>
      isRestaurant ? restaurantsApi.list(filters) : storesApi.list({ ...filters, dark: false }),
  });

  const toggleMutation = useMutation({
    mutationFn: ({ id, field }: { id: number; field: 'is_open' | 'is_featured' }) =>
      isRestaurant ? restaurantsApi.toggle(id, field) : storesApi.toggle(id, field),
    onSuccess: (_d, vars) => {
      toast(vars.field === 'is_open' ? 'Open status updated' : 'Featured status updated');
      void qc.invalidateQueries({ queryKey: [queryKey] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Update failed', 'error'),
  });

  /**
   * Always impersonate the row's VENDOR id (never the restaurant/store id),
   * so the vendor panel opens the outlet that was clicked.
   */
  const impersonateMutation = useMutation({
    mutationFn: ({ vendorId, reason }: { vendorId: number; reason?: string }) => vendorsApi.impersonate(vendorId, reason),
    onSuccess: (res) => {
      setImpersonateTarget(null);
      if (!openInNewTab(res.handoff_url)) {
        // Only a real pop-up block lands here (see openInNewTab).
        toast('Allow pop-ups to open the vendor panel.', 'error');
        return;
      }
      toast(`Opened vendor panel as ${res.vendor.business_name}`);
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Could not start vendor session', 'error'),
  });

  const hasFilters = !!search || geography.state_id !== null || geography.zone_id !== null;

  const rowActions = (o: Outlet) => {
    const vendorId = o.vendor_id ?? o.vendor?.id ?? null;
    return [
      {
        label: o.is_open ? 'Close now' : 'Open now',
        icon: <Power className="h-4 w-4" />,
        onSelect: () => toggleMutation.mutate({ id: o.id, field: 'is_open' }),
        disabled: toggleMutation.isPending,
      },
      {
        label: o.is_featured ? 'Remove from featured' : 'Mark as featured',
        icon: <Star className="h-4 w-4" />,
        onSelect: () => toggleMutation.mutate({ id: o.id, field: 'is_featured' }),
        disabled: toggleMutation.isPending,
      },
      {
        label: 'Edit details & location',
        icon: <Pencil className="h-4 w-4" />,
        onSelect: () => {
          setEditing(o);
          setFormOpen(true);
        },
      },
      {
        label: 'View orders',
        icon: <ReceiptText className="h-4 w-4" />,
        disabled: !vendorId,
        onSelect: () => vendorId && navigate(`/orders?vendor_id=${vendorId}&vendor_name=${encodeURIComponent(o.name)}`),
      },
      {
        label: 'View products',
        icon: <Package className="h-4 w-4" />,
        disabled: !vendorId,
        onSelect: () => vendorId && navigate(`/products?vendor_id=${vendorId}&vendor_name=${encodeURIComponent(o.name)}`),
      },
      {
        label: 'View categories',
        icon: <FolderTree className="h-4 w-4" />,
        disabled: !vendorId,
        onSelect: () => vendorId && navigate(`/categories?vendor_id=${vendorId}&vendor_name=${encodeURIComponent(o.name)}`),
      },
      {
        label: 'Login as vendor',
        icon: <LogIn className="h-4 w-4" />,
        disabled: !vendorId,
        onSelect: () =>
          vendorId &&
          setImpersonateTarget({
            vendorId,
            businessName: o.vendor?.business_name ?? o.name,
            vendorType: o.vendor?.vendor_type ?? (isRestaurant ? 'restaurant' : 'grocery'),
            vendorStatus: o.vendor?.status ?? '',
          }),
      },
      {
        label: 'View vendor',
        icon: <StoreIcon className="h-4 w-4" />,
        disabled: !vendorId,
        onSelect: () => vendorId && navigate(`/vendors?review=${vendorId}`),
      },
    ];
  };

  return (
    <>
      <PageHeader
        title={copy.title}
        description={copy.description}
        actions={
          <Button
            size="sm"
            onClick={() => {
              setEditing(null);
              setFormOpen(true);
            }}
          >
            <Plus className="h-4 w-4" /> {copy.add}
          </Button>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-2">
        <div className="relative w-full sm:w-60">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <Input
            placeholder={copy.search}
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                setSearch(query.trim());
                setPage(1);
              }
            }}
            className="pl-9"
          />
        </div>
        <GeographySelects
          value={geography}
          onChange={(next) => {
            setGeography(next);
            setPage(1);
          }}
        />
        {hasFilters && (
          <Button
            variant="ghost"
            size="sm"
            onClick={() => {
              setQuery('');
              setSearch('');
              setGeography(EMPTY_GEOGRAPHY);
              setPage(1);
            }}
          >
            <X className="h-3.5 w-3.5" /> Clear
          </Button>
        )}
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
                  <THeadCell compact className="w-[30%]">{isRestaurant ? 'Restaurant' : 'Store'}</THeadCell>
                  <THeadCell compact className="w-[22%]">Location</THeadCell>
                  <THeadCell compact className="w-[18%]">Vendor</THeadCell>
                  <THeadCell compact className="w-[15%]">Orders</THeadCell>
                  <THeadCell compact className="w-[10%]">Status</THeadCell>
                  <THeadCell compact className="w-14 text-right">
                    <span className="sr-only">Actions</span>
                  </THeadCell>
                </THeadRow>
              </THead>
              <TBody>
                {data.data.length === 0 && (
                  <TRow>
                    <TCell compact colSpan={6} className="py-10 text-center text-sm text-neutral-400">
                      {copy.empty}
                    </TCell>
                  </TRow>
                )}
                {data.data.map((o) => {
                  const subtitle = isRestaurant
                    ? (o as AdminRestaurant).cuisine_type
                    : storeTypeLabel((o as AdminStore).store_type);
                  return (
                    <TRow key={o.id}>
                      <TCell compact>
                        <div className="flex items-start gap-2.5">
                          {o.logo ? (
                            <img src={o.logo} alt="" className="h-9 w-9 shrink-0 rounded-lg object-cover" />
                          ) : (
                            <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-brand-100 text-sm font-bold text-brand-700">
                              {o.name?.charAt(0)}
                            </span>
                          )}
                          <div className="min-w-0">
                            <p className="font-semibold leading-snug text-neutral-900">{o.name}</p>
                            <p className="text-xs text-neutral-400">
                              #{o.id}
                              {subtitle ? ` · ${subtitle}` : ''}
                              {o.rating && Number(o.rating) > 0 ? ` · ★ ${Number(o.rating).toFixed(1)}` : ''}
                            </p>
                          </div>
                        </div>
                      </TCell>
                      <TCell compact className="text-sm">
                        {o.zone || o.district || o.state ? (
                          <>
                            <p className="font-medium text-neutral-800">{o.zone?.name ?? 'No zone'}</p>
                            <p className="text-xs text-neutral-400">
                              {[o.district?.name, o.state?.name].filter(Boolean).join(', ') || '—'}
                            </p>
                          </>
                        ) : (
                          <span className="text-xs text-amber-600">Location not set</span>
                        )}
                      </TCell>
                      <TCell compact className="text-sm">
                        {o.vendor ? (
                          <button
                            type="button"
                            className="text-left font-medium text-neutral-800 hover:text-brand-700 hover:underline"
                            onClick={() => navigate(`/vendors?review=${o.vendor_id ?? o.vendor?.id}`)}
                          >
                            {o.vendor.business_name}
                          </button>
                        ) : (
                          '—'
                        )}
                        {o.vendor?.status && <p className="text-xs capitalize text-neutral-400">{o.vendor.status}</p>}
                      </TCell>
                      <TCell compact className="text-sm">
                        <p className="font-medium text-neutral-800">{o.orders_count ?? 0} orders</p>
                        <p className="text-xs text-neutral-400">
                          {o.orders_sum_total_amount ? formatCompactCurrency(o.orders_sum_total_amount) : '₹0'} revenue
                        </p>
                      </TCell>
                      <TCell compact>
                        <div className="flex flex-col items-start gap-1">
                          <Badge tone={o.is_open ? 'success' : 'neutral'}>
                            {o.is_open ? 'Open' : 'Closed'}
                          </Badge>
                          {o.is_featured && <Badge tone="warning">Featured</Badge>}
                        </div>
                      </TCell>
                      <TCell compact className="text-right">
                        <Dropdown
                          trigger={
                            <Button size="sm" variant="outline" aria-label={`Actions for ${o.name}`} className="px-2">
                              <MoreHorizontal className="h-4 w-4" />
                            </Button>
                          }
                          items={rowActions(o)}
                        />
                      </TCell>
                    </TRow>
                  );
                })}
              </TBody>
            </Table>
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </>
        )}
      </Card>

      <OutletFormModal
        kind={isRestaurant ? 'restaurant' : 'grocery'}
        open={formOpen}
        onOpenChange={(open) => {
          setFormOpen(open);
          if (!open) setEditing(null);
        }}
        outlet={editing}
        onSaved={() => void qc.invalidateQueries({ queryKey: [queryKey] })}
      />

      <ImpersonateVendorModal
        open={impersonateTarget !== null}
        onOpenChange={(open) => {
          if (!open) setImpersonateTarget(null);
        }}
        vendorId={impersonateTarget?.vendorId ?? null}
        businessName={impersonateTarget?.businessName ?? ''}
        vendorType={impersonateTarget?.vendorType ?? ''}
        vendorStatus={impersonateTarget?.vendorStatus ?? ''}
        busy={impersonateMutation.isPending}
        onSubmit={(reason) =>
          impersonateTarget && impersonateMutation.mutate({ vendorId: impersonateTarget.vendorId, reason })
        }
      />
    </>
  );
}
