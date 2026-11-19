import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { Link, useParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, ImagePlus, Loader2, Plus, Search, Trash2, X } from 'lucide-react';
import { darkStoresApi } from '@/repositories/management';
import { darkStoreProductsApi } from '@/repositories/adminTools';
import type { DarkStoreProductPayload, GroceryCategoryOption } from '@/repositories/adminTools';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input, Select, Textarea } from '@/components/ui/input';
import { Modal } from '@/components/ui/modal';
import { Switch } from '@/components/ui/controls';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { StatusBadge } from '@/components/ui/status';
import { toast } from '@/components/ui/toast';
import { StockModal } from '@/components/products/StockModal';
import { ApiError } from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';
import type { AdminProduct } from '@/typings/models';

function errorText(err: unknown, fallback: string): string {
  if (err instanceof ApiError) {
    const first = err.errors ? Object.values(err.errors).flat()[0] : null;
    return first ?? err.message;
  }
  return err instanceof Error ? err.message : fallback;
}

type ProductForm = {
  name: string;
  category_id: string;
  price: string;
  compare_at_price: string;
  cost_price: string;
  description: string;
  image: string;
  sku: string;
  barcode: string;
  unit_value: string;
  unit_label: string;
  min_order_qty: string;
  max_order_qty: string;
  is_active: boolean;
  is_available: boolean;
  is_featured: boolean;
  track_inventory: boolean;
  quantity: string;
  low_stock_threshold: string;
};

const EMPTY: ProductForm = {
  name: '',
  category_id: '',
  price: '',
  compare_at_price: '',
  cost_price: '',
  description: '',
  image: '',
  sku: '',
  barcode: '',
  unit_value: '',
  unit_label: 'g',
  min_order_qty: '1',
  max_order_qty: '',
  is_active: true,
  is_available: true,
  is_featured: false,
  track_inventory: true,
  quantity: '0',
  low_stock_threshold: '10',
};

const UNIT_LABELS = ['g', 'kg', 'ml', 'l', 'pc', 'pack', 'dozen'];

const numOrNull = (v: string): number | null => (v.trim() === '' ? null : Number(v));

function ProductFormModal({
  storeId,
  open,
  onOpenChange,
  product,
  categories,
  onSaved,
}: {
  storeId: number;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  product: AdminProduct | null;
  categories: GroceryCategoryOption[];
  onSaved: () => void;
}) {
  const [form, setForm] = useState<ProductForm>(EMPTY);
  const [uploading, setUploading] = useState(false);
  const set = <K extends keyof ProductForm>(key: K, value: ProductForm[K]) => setForm((f) => ({ ...f, [key]: value }));

  useEffect(() => {
    if (!open) return;
    if (!product) {
      setForm(EMPTY);
      return;
    }
    const p = product as AdminProduct & { cost_price?: string | null; barcode?: string | null; manual_available?: boolean };
    setForm({
      name: p.name ?? '',
      category_id: p.category?.id ? String(p.category.id) : '',
      price: p.price != null ? String(Number(p.price)) : '',
      compare_at_price: p.compare_at_price != null ? String(Number(p.compare_at_price)) : '',
      cost_price: p.cost_price != null ? String(Number(p.cost_price)) : '',
      description: p.description ?? '',
      image: p.image ?? '',
      sku: p.sku ?? '',
      barcode: p.barcode ?? '',
      unit_value: p.unit_value != null ? String(Number(p.unit_value)) : '',
      unit_label: p.unit_label ?? 'g',
      min_order_qty: String(p.min_order_qty ?? 1),
      max_order_qty: p.max_order_qty != null ? String(p.max_order_qty) : '',
      is_active: p.is_active,
      is_available: p.manual_available ?? p.is_available,
      is_featured: Boolean(p.is_featured),
      track_inventory: Boolean(p.inventory?.track_inventory),
      quantity: String(p.inventory?.quantity ?? 0),
      low_stock_threshold: String(p.inventory?.low_stock_threshold ?? 10),
    });
  }, [open, product]);

  const save = useMutation({
    mutationFn: () => {
      const body: DarkStoreProductPayload = {
        name: form.name.trim(),
        category_id: Number(form.category_id),
        price: Number(form.price),
        compare_at_price: numOrNull(form.compare_at_price),
        cost_price: numOrNull(form.cost_price),
        description: form.description.trim() || null,
        image: form.image || null,
        sku: form.sku.trim() || null,
        barcode: form.barcode.trim() || null,
        unit_value: numOrNull(form.unit_value),
        unit_label: form.unit_label || null,
        min_order_qty: Number(form.min_order_qty) || 1,
        max_order_qty: numOrNull(form.max_order_qty),
        is_active: form.is_active,
        is_available: form.is_available,
        is_featured: form.is_featured,
        track_inventory: form.track_inventory,
        low_stock_threshold: Number(form.low_stock_threshold) || 0,
      };
      if (form.track_inventory) {
        body.quantity = Number(form.quantity) || 0;
        // Guard against overwriting a sale that happened while the form was open.
        if (product?.inventory) body.expected_quantity = product.inventory.quantity;
      }
      return product ? darkStoreProductsApi.update(storeId, product.id, body) : darkStoreProductsApi.create(storeId, body);
    },
    onSuccess: () => {
      toast(product ? 'Product updated' : 'Product added');
      onSaved();
      onOpenChange(false);
    },
    onError: (err) => {
      if (err instanceof ApiError && err.status === 409) {
        toast('Stock changed while you were editing. Reopen the product and try again.', 'error');
        onSaved();
        return;
      }
      toast(errorText(err, 'Save failed'), 'error');
    },
  });

  const onImage = async (file: File | undefined) => {
    if (!file) return;
    setUploading(true);
    try {
      const res = await darkStoreProductsApi.uploadImage(storeId, file);
      set('image', res.image);
    } catch (err) {
      toast(errorText(err, 'Image upload failed'), 'error');
    } finally {
      setUploading(false);
    }
  };

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (form.compare_at_price.trim() !== '' && Number(form.compare_at_price) < Number(form.price)) {
      toast('MRP must be at least the selling price.', 'error');
      return;
    }
    save.mutate();
  };

  return (
    <Modal open={open} onOpenChange={onOpenChange} wide title={product ? 'Edit product' : 'Add product'}>
      <form className="space-y-4" onSubmit={submit}>
        <div className="flex items-start gap-4">
          <div className="relative h-24 w-24 shrink-0 overflow-hidden rounded-xl border border-ink-200 bg-ink-50">
            {form.image ? (
              <>
                <img src={form.image} alt="" className="h-full w-full object-cover" />
                <button
                  type="button"
                  aria-label="Remove image"
                  className="absolute right-1 top-1 rounded-full bg-white/90 p-1 shadow"
                  onClick={() => set('image', '')}
                >
                  <X className="h-3 w-3" />
                </button>
              </>
            ) : (
              <label className="flex h-full w-full cursor-pointer flex-col items-center justify-center text-xs text-neutral-400">
                {uploading ? <Loader2 className="h-5 w-5 animate-spin" /> : <ImagePlus className="h-5 w-5" />}
                <span className="mt-1">Image</span>
                <input type="file" accept="image/jpeg,image/png,image/webp" className="hidden" onChange={(e) => void onImage(e.target.files?.[0])} />
              </label>
            )}
          </div>
          <div className="grid flex-1 grid-cols-1 gap-3 sm:grid-cols-2">
            <Field label="Name" required className="sm:col-span-2">
              <Input value={form.name} onChange={(e) => set('name', e.target.value)} required maxLength={255} />
            </Field>
            <Field label="Category" required className="sm:col-span-2">
              <Select value={form.category_id} onChange={(e) => set('category_id', e.target.value)} required>
                <option value="">Select a grocery category…</option>
                {categories.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.name}
                  </option>
                ))}
              </Select>
            </Field>
          </div>
        </div>

        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <Field label="Selling price" required>
            <Input type="number" min={0} step="0.01" value={form.price} onChange={(e) => set('price', e.target.value)} required />
          </Field>
          <Field label="MRP">
            <Input type="number" min={0} step="0.01" value={form.compare_at_price} onChange={(e) => set('compare_at_price', e.target.value)} />
          </Field>
          <Field label="Cost price" hint="Internal only">
            <Input type="number" min={0} step="0.01" value={form.cost_price} onChange={(e) => set('cost_price', e.target.value)} />
          </Field>
          <Field label="Pack size">
            <div className="flex gap-1">
              <Input type="number" min={0} step="any" value={form.unit_value} onChange={(e) => set('unit_value', e.target.value)} />
              <Select className="w-20" value={form.unit_label} onChange={(e) => set('unit_label', e.target.value)} aria-label="Unit">
                {UNIT_LABELS.map((u) => (
                  <option key={u} value={u}>
                    {u}
                  </option>
                ))}
              </Select>
            </div>
          </Field>
          <Field label="SKU">
            <Input value={form.sku} onChange={(e) => set('sku', e.target.value)} maxLength={100} />
          </Field>
          <Field label="Barcode">
            <Input value={form.barcode} onChange={(e) => set('barcode', e.target.value)} maxLength={100} />
          </Field>
          <Field label="Min qty / order">
            <Input type="number" min={1} value={form.min_order_qty} onChange={(e) => set('min_order_qty', e.target.value)} />
          </Field>
          <Field label="Max qty / order">
            <Input type="number" min={1} value={form.max_order_qty} onChange={(e) => set('max_order_qty', e.target.value)} />
          </Field>
        </div>

        <Field label="Description">
          <Textarea rows={2} value={form.description} onChange={(e) => set('description', e.target.value)} />
        </Field>

        <div className="space-y-3 rounded-xl border border-ink-100 p-3">
          <Switch checked={form.track_inventory} onChange={(v) => set('track_inventory', v)} label="Track stock (sells out automatically at zero)" />
          {form.track_inventory && (
            <div className="grid grid-cols-2 gap-3">
              <Field label="On hand" hint={product?.inventory?.reserved_quantity ? `${product.inventory.reserved_quantity} reserved by open orders` : undefined}>
                <Input type="number" min={0} value={form.quantity} onChange={(e) => set('quantity', e.target.value)} />
              </Field>
              <Field label="Low-stock alert at">
                <Input type="number" min={0} value={form.low_stock_threshold} onChange={(e) => set('low_stock_threshold', e.target.value)} />
              </Field>
            </div>
          )}
        </div>

        <div className="flex flex-wrap items-center gap-6">
          <Switch checked={form.is_active} onChange={(v) => set('is_active', v)} label="Listed" />
          <Switch checked={form.is_available} onChange={(v) => set('is_available', v)} label="Available to order" />
          <Switch checked={form.is_featured} onChange={(v) => set('is_featured', v)} label="Featured" />
        </div>

        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
            Cancel
          </Button>
          <Button type="submit" disabled={save.isPending || uploading}>
            {save.isPending ? 'Saving…' : product ? 'Save changes' : 'Add product'}
          </Button>
        </div>
      </form>
    </Modal>
  );
}

export function DarkStoreProductsPage() {
  const { id } = useParams();
  const storeId = Number(id);
  const qc = useQueryClient();
  const profile = useAuthStore((s) => s.profile);
  // POST (add product / upload image) accepts create or update; PUT edits and stock need update.
  const canCreate = hasPermission(profile, 'stores.create') || hasPermission(profile, 'stores.update');
  const canEdit = hasPermission(profile, 'stores.update');
  const canDelete = hasPermission(profile, 'stores.delete');
  const [page, setPage] = useState(1);
  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [categoryId, setCategoryId] = useState('');
  const [lowStock, setLowStock] = useState(false);
  const [editing, setEditing] = useState<AdminProduct | null>(null);
  const [formOpen, setFormOpen] = useState(false);
  const [stockFor, setStockFor] = useState<AdminProduct | null>(null);

  const { data: store } = useQuery({
    queryKey: ['admin-dark-store', storeId],
    queryFn: () => darkStoresApi.get(storeId),
    enabled: storeId > 0,
  });

  const { data: categories = [] } = useQuery({
    queryKey: ['admin-dark-store-categories', storeId],
    queryFn: () => darkStoreProductsApi.categories(storeId),
    enabled: storeId > 0,
    staleTime: 5 * 60 * 1000,
  });

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-dark-store-products', storeId, page, search, categoryId, lowStock],
    queryFn: () =>
      darkStoreProductsApi.list(storeId, { page, search: search || null, category_id: categoryId ? Number(categoryId) : null, low_stock: lowStock }),
    enabled: storeId > 0,
  });

  const refresh = () => void qc.invalidateQueries({ queryKey: ['admin-dark-store-products', storeId] });

  const quickToggle = useMutation({
    mutationFn: ({ product, field }: { product: AdminProduct; field: 'is_active' | 'is_available' }) =>
      darkStoreProductsApi.update(storeId, product.id, { [field]: !product[field] }),
    onSuccess: () => {
      toast('Product updated');
      refresh();
    },
    onError: (err) => toast(errorText(err, 'Update failed'), 'error'),
  });

  const remove = useMutation({
    mutationFn: (productId: number) => darkStoreProductsApi.remove(storeId, productId),
    onSuccess: () => {
      toast('Product deleted');
      refresh();
    },
    onError: (err) => toast(errorText(err, 'Delete failed'), 'error'),
  });

  return (
    <>
      <div className="mb-2">
        <Link to="/dark-stores" className="inline-flex items-center gap-1 text-sm text-neutral-500 hover:text-neutral-800">
          <ArrowLeft className="h-4 w-4" /> Dark stores
        </Link>
      </div>
      <PageHeader
        title={store ? `${store.name} · Products` : 'Dark store products'}
        description="Catalogue, prices and stock for this platform-run store"
        actions={
          canCreate ? (
            <Button
              size="sm"
              onClick={() => {
                setEditing(null);
                setFormOpen(true);
              }}
            >
              <Plus className="h-4 w-4" /> Add product
            </Button>
          ) : undefined
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="relative">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <Input
            placeholder="Name, SKU or barcode…"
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
        <Select
          className="w-56"
          aria-label="Filter by category"
          value={categoryId}
          onChange={(e) => {
            setCategoryId(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All categories</option>
          {categories.map((c) => (
            <option key={c.id} value={c.id}>
              {c.name}
            </option>
          ))}
        </Select>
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
      </div>

      <Card className="px-0 py-0">
        {isLoading ? (
          <Skeleton className="p-6" />
        ) : isError || !data ? (
          <ErrorState onRetry={() => void refetch()} />
        ) : data.data.length === 0 ? (
          <p className="p-6 text-sm text-neutral-500">{search || categoryId || lowStock ? 'No products match these filters.' : 'No products yet. Add the first one.'}</p>
        ) : (
          <>
            <Table>
              <THead>
                <THeadRow>
                  <THeadCell>Product</THeadCell>
                  <THeadCell>Category</THeadCell>
                  <THeadCell>Price</THeadCell>
                  <THeadCell>Stock</THeadCell>
                  <THeadCell>Status</THeadCell>
                  <THeadCell className="text-right">Actions</THeadCell>
                </THeadRow>
              </THead>
              <TBody>
                {data.data.map((p) => {
                  const inv = p.inventory;
                  const low = inv?.track_inventory && inv.quantity <= inv.low_stock_threshold;
                  return (
                    <TRow key={p.id}>
                      <TCell>
                        <div className="flex items-center gap-3">
                          {p.image ? (
                            <img src={p.image} alt="" className="h-10 w-10 rounded-lg object-cover" />
                          ) : (
                            <span className="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-ink-50 text-xs font-bold text-neutral-400">
                              {p.name?.charAt(0)}
                            </span>
                          )}
                          <div>
                            <p className="font-semibold text-neutral-900">{p.name}</p>
                            <p className="text-xs text-neutral-400">
                              {[p.unit_value ? `${Number(p.unit_value)} ${p.unit_label ?? ''}`.trim() : null, p.sku].filter(Boolean).join(' · ') || `#${p.id}`}
                            </p>
                          </div>
                        </div>
                      </TCell>
                      <TCell className="text-sm">{p.category?.name ?? '—'}</TCell>
                      <TCell>
                        <p className="font-medium">{formatCurrency(p.price ?? 0)}</p>
                        {p.compare_at_price && Number(p.compare_at_price) > Number(p.price) && (
                          <p className="text-xs text-neutral-400 line-through">{formatCurrency(p.compare_at_price)}</p>
                        )}
                      </TCell>
                      <TCell className="text-sm">
                        {inv?.track_inventory ? (
                          <span className={low ? 'font-semibold text-amber-600' : 'text-neutral-700'}>
                            {inv.quantity}
                            {low ? ' · low' : ''}
                            {inv.reserved_quantity > 0 && <span className="block text-xs font-normal text-neutral-400">{inv.reserved_quantity} reserved</span>}
                          </span>
                        ) : (
                          <span className="text-neutral-400">Not tracked</span>
                        )}
                      </TCell>
                      <TCell>
                        <div className="flex flex-col items-start gap-1">
                          <StatusBadge status={p.is_active ? 'active' : 'inactive'} />
                          {!p.is_available && <StatusBadge status="unavailable" />}
                        </div>
                      </TCell>
                      <TCell className="text-right">
                        {canEdit && (
                          <div className="flex items-center justify-end gap-1">
                            <Button size="sm" variant="outline" onClick={() => setStockFor(p)}>
                              Stock
                            </Button>
                            <Button
                              size="sm"
                              variant="ghost"
                              disabled={quickToggle.isPending}
                              onClick={() => quickToggle.mutate({ product: p, field: 'is_active' })}
                            >
                              {p.is_active ? 'Unlist' : 'List'}
                            </Button>
                            <Button
                              size="sm"
                              variant="ghost"
                              onClick={() => {
                                setEditing(p);
                                setFormOpen(true);
                              }}
                            >
                              Edit
                            </Button>
                            {canDelete && (
                              <Button
                                size="sm"
                                variant="ghost"
                                aria-label={`Delete ${p.name}`}
                                disabled={remove.isPending}
                                onClick={() => {
                                  if (window.confirm(`Delete "${p.name}" from this store?`)) remove.mutate(p.id);
                                }}
                              >
                                <Trash2 className="h-4 w-4 text-red-500" />
                              </Button>
                            )}
                          </div>
                        )}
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

      <ProductFormModal
        storeId={storeId}
        open={formOpen}
        onOpenChange={setFormOpen}
        product={editing}
        categories={categories}
        onSaved={refresh}
      />
      <StockModal
        product={stockFor}
        onOpenChange={(open) => {
          if (!open) setStockFor(null);
        }}
        onSaved={refresh}
        save={(product, body) => darkStoreProductsApi.setStock(storeId, product.id, body)}
      />
    </>
  );
}
