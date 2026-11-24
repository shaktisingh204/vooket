import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { Search } from 'lucide-react';
import { productsApi } from '@/repositories/admin';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { StatusBadge } from '@/components/ui/status';
import { toast } from '@/components/ui/toast';
import { StockModal } from '@/components/products/StockModal';
import { MealTimesModal } from '@/components/products/MealTimesModal';
import { mealTimesLabel } from '@/lib/mealTimes';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';
import type { AdminProduct } from '@/typings/models';
import { EMPTY_GEOGRAPHY, GeographySelects, type GeographyValue } from '@/components/stores/GeographySelects';

export function ProductsPage() {
  const qc = useQueryClient();
  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [lowStock, setLowStock] = useState(false);
  const [stockFor, setStockFor] = useState<AdminProduct | null>(null);
  const [mealsFor, setMealsFor] = useState<AdminProduct | null>(null);
  const canEditStock = hasPermission(useAuthStore((s) => s.profile), 'products.update');
  const [params, setParams] = useSearchParams();
  const vendorId = Number(params.get('vendor_id')) || null;
  const vendorName = params.get('vendor_name');
  const [geography, setGeography] = useState<GeographyValue>(EMPTY_GEOGRAPHY);

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-products', page, search, vendorId, lowStock, geography],
    queryFn: () => productsApi.list({ page, search: search || null, vendor_id: vendorId, low_stock: lowStock, ...geography }),
  });

  const toggleMutation = useMutation({
    mutationFn: (id: number) => productsApi.toggle(id, 'is_active'),
    onSuccess: () => {
      toast('Product updated');
      void qc.invalidateQueries({ queryKey: ['admin-products'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Update failed', 'error'),
  });

  return (
    <>
      <PageHeader
        title="Products"
        description={vendorId ? `Catalog and stock for ${vendorName ?? `store #${vendorId}`}` : 'Catalog items and stock across all partners'}
      />

      <div className="mb-4 flex flex-wrap items-center gap-2">
        <div className="relative">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <Input
            placeholder="Search products…"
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
        <GeographySelects
          value={geography}
          onChange={(next) => {
            setGeography(next);
            setPage(1);
          }}
        />
        <label className="flex items-center gap-2 text-sm text-neutral-700">
          <input
            type="checkbox"
            checked={lowStock}
            onChange={(e) => {
              setLowStock(e.target.checked);
              setPage(1);
            }}
          />
          Low stock only
        </label>
        {vendorId && (
          <Button
            size="sm"
            variant="outline"
            onClick={() => {
              setParams({});
              setPage(1);
            }}
          >
            Showing {vendorName ?? `store #${vendorId}`} · Clear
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
            <Table>
              <THead>
                <THeadRow>
                  <THeadCell compact>Product</THeadCell>
                  <THeadCell compact>Outlet</THeadCell>
                  <THeadCell compact>Category</THeadCell>
                  <THeadCell compact>Price</THeadCell>
                  <THeadCell compact>Stock</THeadCell>
                  <THeadCell compact>Availability</THeadCell>
                  <THeadCell compact>Active</THeadCell>
                  <THeadCell compact className="text-right">Actions</THeadCell>
                </THeadRow>
              </THead>
              <TBody>
                {data.data.map((p) => (
                  <TRow key={p.id}>
                    <TCell compact>
                      <div className="flex items-center gap-3">
                        {p.image ? <img src={p.image} alt={p.name} className="h-10 w-10 rounded-lg object-cover" /> : <span className="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-ink-50 text-xs font-bold text-neutral-400">{p.name?.charAt(0)}</span>}
                        <div>
                          <p className="font-semibold text-neutral-900">{p.name}</p>
                          <p className="text-xs text-neutral-400">#{p.id} · {p.type ?? p.category?.name ?? '—'}</p>
                          {p.type === 'food' && (
                            <p className="text-xs text-neutral-500" title={p.meal_times_inferred ? 'Picked from the dish name' : 'Chosen by the store or admin'}>
                              {mealTimesLabel(p.meal_times) || 'No meal times'}
                              {p.meal_times_inferred && p.meal_times?.length ? ' (auto)' : ''}
                            </p>
                          )}
                        </div>
                      </div>
                    </TCell>
                    <TCell compact className="text-sm">
                      {p.vendor?.business_name ?? p.restaurant?.name ?? p.store?.name ?? '—'}
                    </TCell>
                    <TCell compact className="text-sm">{p.category?.name ?? '—'}</TCell>
                    <TCell compact className="font-medium">
                      {p.price ? `₹${Number(p.price).toLocaleString('en-IN')}` : '—'}
                      {p.markup_rate != null && p.vendor_price != null && (
                        <p className="text-xs font-normal text-neutral-500">
                          Vendor ₹{Number(p.vendor_price).toFixed(2)} · +{Number(p.markup_rate)}%{p.markup_capped_at_mrp ? ' (MRP cap)' : ''}
                        </p>
                      )}
                    </TCell>
                    <TCell compact className="text-sm">
                      {p.inventory && p.inventory.track_inventory ? (
                        <span
                          className={
                            p.inventory.quantity <= p.inventory.low_stock_threshold ? 'font-semibold text-amber-600' : 'text-neutral-700'
                          }
                          title={`Reserved ${p.inventory.reserved_quantity} · low-stock at ${p.inventory.low_stock_threshold}`}
                        >
                          {p.inventory.quantity}
                          {p.inventory.quantity <= p.inventory.low_stock_threshold ? ' (low)' : ''}
                        </span>
                      ) : (
                        <span className="text-neutral-400">Not tracked</span>
                      )}
                    </TCell>
                    <TCell compact>
                      <StatusBadge status={p.is_available ? 'available' : 'unavailable'} />
                    </TCell>
                    <TCell compact>
                      <StatusBadge status={p.is_active ? 'active' : 'inactive'} />
                    </TCell>
                    <TCell compact className="text-right">
                      {canEditStock && p.type === 'food' && (
                        <Button size="sm" variant="ghost" className="mr-1" onClick={() => setMealsFor(p)}>
                          Meal times
                        </Button>
                      )}
                      {canEditStock && p.type === 'grocery' && (
                        <Button size="sm" variant="ghost" className="mr-1" onClick={() => setStockFor(p)}>
                          Stock
                        </Button>
                      )}
                      <Button
                        size="sm"
                        variant={p.is_active ? 'outline' : 'success'}
                        disabled={toggleMutation.isPending}
                        onClick={() => toggleMutation.mutate(p.id)}
                      >
                        {p.is_active ? 'Deactivate' : 'Activate'}
                      </Button>
                    </TCell>
                  </TRow>
                ))}
              </TBody>
            </Table>
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </>
        )}
      </Card>
      <MealTimesModal
        product={mealsFor}
        onOpenChange={(open) => {
          if (!open) setMealsFor(null);
        }}
        onSaved={() => void qc.invalidateQueries({ queryKey: ['admin-products'] })}
      />
      <StockModal
        product={stockFor}
        onOpenChange={(open) => {
          if (!open) setStockFor(null);
        }}
        onSaved={() => void qc.invalidateQueries({ queryKey: ['admin-products'] })}
      />
    </>
  );
}