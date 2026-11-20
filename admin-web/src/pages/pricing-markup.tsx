import { useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  formatPaise,
  markupQuote,
  pricingMarkupApi,
  rateToBasisPoints,
  type MarkupOverview,
  type RepriceSummary,
  type VendorMarkupRow,
} from '@/repositories/pricing';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input, Select } from '@/components/ui/input';
import { Switch } from '@/components/ui/controls';
import { Badge } from '@/components/ui/badge';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';

const QUERY_KEY = ['admin-pricing-markup'];

const errorMessage = (err: unknown) =>
  err instanceof ApiError && err.errors ? (Object.values(err.errors).flat()[0] ?? err.message) : err instanceof Error ? err.message : 'Request failed';

/** A blank override is allowed (= use the platform markup); anything else must be a 0-100 rate with 2 decimals. Exported for tests. */
export function validateRate(value: string, { allowBlank }: { allowBlank: boolean }): string | null {
  if (value.trim() === '') return allowBlank ? null : 'Enter a markup percentage.';
  return rateToBasisPoints(value) === null ? 'Use a percentage from 0 to 100 with at most 2 decimals.' : null;
}

const SOURCE_LABEL: Record<string, string> = {
  vendor: 'vendor override',
  food: 'food setting',
  grocery: 'grocery setting',
  platform: 'platform markup',
  default: 'default',
  preview: 'preview',
};

export function PricingMarkupPage() {
  const profile = useAuthStore((s) => s.profile);
  const canEdit = hasPermission(profile, 'pricing.update');
  const { data, isLoading, isError, refetch, dataUpdatedAt } = useQuery({ queryKey: QUERY_KEY, queryFn: () => pricingMarkupApi.overview() });

  return (
    <>
      <PageHeader
        title="Vendor pricing & markup"
        description="Vendors enter only their own price. Customers see the vendor price plus the platform markup, rounded to a whole rupee (above ₹0.50 rounds up, ₹0.50 or below rounds down) and never above a grocery item's MRP."
      />
      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <div className="space-y-4">
          <SettingsForm key={dataUpdatedAt} overview={data} canEdit={canEdit} />
          <PreviewCalculator overview={data} />
          <VendorOverrides overview={data} canEdit={canEdit} />
          <Reprice overview={data} canEdit={canEdit} />
        </div>
      )}
    </>
  );
}

function SettingsForm({ overview, canEdit }: { overview: MarkupOverview; canEdit: boolean }) {
  const qc = useQueryClient();
  const s = overview.settings;
  const [enabled, setEnabled] = useState(s.markup_enabled);
  const [stack, setStack] = useState(s.markup_stack_commission);
  const [mrpCap, setMrpCap] = useState(s.markup_cap_at_mrp ?? true);
  const [percent, setPercent] = useState(s.markup_percent);
  const [food, setFood] = useState(s.food_markup_percent ?? '');
  const [grocery, setGrocery] = useState(s.grocery_markup_percent ?? '');
  const [error, setError] = useState<string | null>(null);

  const save = useMutation({
    mutationFn: () =>
      pricingMarkupApi.update({
        markup_enabled: enabled,
        markup_stack_commission: stack,
        markup_cap_at_mrp: mrpCap,
        markup_percent: Number(percent),
        food_markup_percent: food.trim() === '' ? null : Number(food),
        grocery_markup_percent: grocery.trim() === '' ? null : Number(grocery),
      }),
    onSuccess: (saved) => {
      toast(saved.repriced ? `Pricing settings saved. ${saved.repriced.changed} product price(s) updated.` : 'Pricing settings saved');
      qc.setQueryData(QUERY_KEY, saved);
    },
    onError: (err) => setError(errorMessage(err)),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const problem =
      validateRate(percent, { allowBlank: false }) ??
      (validateRate(food, { allowBlank: true }) ? `Food: ${validateRate(food, { allowBlank: true })}` : null) ??
      (validateRate(grocery, { allowBlank: true }) ? `Grocery: ${validateRate(grocery, { allowBlank: true })}` : null);
    setError(problem);
    if (!problem) save.mutate();
  };

  return (
    <Card role="group" aria-label="Markup settings">
      <form onSubmit={submit} noValidate>
        <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0">
            <h2 className="flex items-center gap-2 text-base font-bold text-neutral-900">
              Platform markup
              {enabled ? <Badge tone="success">On</Badge> : <Badge>Off</Badge>}
            </h2>
            <p className="mt-0.5 text-sm text-neutral-500">
              Automatic: saving a new rate re-prices every existing product at once, and new or edited products always use it.
            </p>
            <p className="mt-1 text-xs text-neutral-400">
              Now in effect: food {overview.effective.food.rate}% ({SOURCE_LABEL[overview.effective.food.source]}), grocery {overview.effective.grocery.rate}% (
              {SOURCE_LABEL[overview.effective.grocery.source]})
            </p>
          </div>
          <Switch checked={enabled} disabled={!canEdit} onChange={setEnabled} label={enabled ? 'Markup on' : 'Markup off'} />
        </div>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <Field label="Platform markup (%)" htmlFor="markup-percent" hint={`Default ${overview.default_rate}%`}>
            <Input id="markup-percent" type="number" min={0} max={100} step="0.01" disabled={!canEdit} value={percent} onChange={(e) => setPercent(e.target.value)} />
          </Field>
          <Field label="Food markup (%)" htmlFor="markup-food" hint="Blank = platform markup">
            <Input id="markup-food" type="number" min={0} max={100} step="0.01" disabled={!canEdit} value={food} onChange={(e) => setFood(e.target.value)} />
          </Field>
          <Field label="Grocery markup (%)" htmlFor="markup-grocery" hint="Blank = platform markup">
            <Input id="markup-grocery" type="number" min={0} max={100} step="0.01" disabled={!canEdit} value={grocery} onChange={(e) => setGrocery(e.target.value)} />
          </Field>
        </div>
        <div className="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-ink-50/60 px-3 py-2">
          <div className="min-w-0 text-sm">
            <p className="font-semibold text-neutral-800">Also charge commission on marked-up items</p>
            <p className="text-neutral-500">
              Off (recommended): the vendor receives their full price and the markup is the platform's commission. On: the commission rules are deducted from the vendor price as well.
            </p>
          </div>
          <Switch checked={stack} disabled={!canEdit} onChange={setStack} label={stack ? 'Stacked' : 'Not stacked'} />
        </div>
        <div className="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-ink-50/60 px-3 py-2">
          <div className="min-w-0 text-sm">
            <p className="font-semibold text-neutral-800">Cap grocery prices at MRP</p>
            <p className="text-neutral-500">
              On (recommended, Legal Metrology): a grocery item never sells above its printed MRP, so its markup can be below the full rate. Off: the full markup always applies.
            </p>
          </div>
          <Switch checked={mrpCap} disabled={!canEdit} onChange={setMrpCap} label={mrpCap ? 'Capped at MRP' : 'Not capped'} />
        </div>
        <p className="mt-3 text-xs text-neutral-500">
          Coupons apply to the customer price. On marked-up items the discount comes out of the platform markup first; only a discount larger than the markup reduces the vendor's payout.
        </p>
        {error && (
          <p role="alert" className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
            {error}
          </p>
        )}
        {canEdit ? (
          <div className="mt-4 flex justify-end">
            <Button type="submit" loading={save.isPending}>
              Save markup
            </Button>
          </div>
        ) : (
          <p className="mt-4 text-sm text-neutral-500">You can view these settings but not change them.</p>
        )}
      </form>
    </Card>
  );
}

function PreviewCalculator({ overview }: { overview: MarkupOverview }) {
  const [vendorPrice, setVendorPrice] = useState('100');
  const [rate, setRate] = useState(overview.effective.food.rate);
  const [mrp, setMrp] = useState('');
  const quote = markupQuote(vendorPrice, rate, mrp.trim() === '' ? null : mrp);

  return (
    <Card role="group" aria-label="Price preview">
      <h2 className="text-base font-bold text-neutral-900">Preview calculator</h2>
      <p className="mt-0.5 text-sm text-neutral-500">Check what a customer pays for a vendor price.</p>
      <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Field label="Vendor price (₹)" htmlFor="preview-vendor">
          <Input id="preview-vendor" type="number" min={0} step="0.01" value={vendorPrice} onChange={(e) => setVendorPrice(e.target.value)} />
        </Field>
        <Field label="Markup (%)" htmlFor="preview-rate">
          <Input id="preview-rate" type="number" min={0} max={100} step="0.01" value={rate} onChange={(e) => setRate(e.target.value)} />
        </Field>
        <Field label="MRP (₹, grocery)" htmlFor="preview-mrp" hint="Optional: customer price never exceeds it">
          <Input id="preview-mrp" type="number" min={0} step="0.01" value={mrp} onChange={(e) => setMrp(e.target.value)} />
        </Field>
      </div>
      <div className="mt-3 rounded-lg bg-ink-50/60 px-3 py-2 text-sm" aria-live="polite" data-testid="preview-result">
        {quote ? (
          <>
            Customer pays <strong>{formatPaise(quote.customerPaise)}</strong> · vendor receives {formatPaise(quote.vendorPaise)} · platform markup{' '}
            {formatPaise(quote.markupPaise)}
            {quote.capped && <Badge tone="warning" className="ml-2">Capped at MRP</Badge>}
          </>
        ) : (
          <span className="text-neutral-500">Enter a valid price and rate.</span>
        )}
      </div>
      <div className="mt-4">
        <h3 className="text-sm font-semibold text-neutral-800">Rounding rule</h3>
        <div className="mt-2 overflow-x-auto">
          <table className="w-full max-w-sm text-sm">
            <thead>
              <tr className="text-left text-xs uppercase tracking-wide text-neutral-500">
                <th className="py-1 pr-4 font-semibold">Calculated</th>
                <th className="py-1 font-semibold">Customer sees</th>
              </tr>
            </thead>
            <tbody>
              {overview.rounding_examples.map((row) => (
                <tr key={row.calculated} className="border-t border-ink-100">
                  <td className="py-1 pr-4 tabular-nums">₹{row.calculated}</td>
                  <td className="py-1 tabular-nums">₹{Math.round(Number(row.customer_price))}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </Card>
  );
}

function VendorOverrides({ overview, canEdit }: { overview: MarkupOverview; canEdit: boolean }) {
  const qc = useQueryClient();
  const [search, setSearch] = useState('');
  const [drafts, setDrafts] = useState<Record<number, string>>({});
  const [error, setError] = useState<string | null>(null);
  const results = useQuery({
    queryKey: ['admin-pricing-markup-vendors', search],
    queryFn: () => pricingMarkupApi.vendors(search),
    enabled: search.trim().length >= 2,
  });

  const save = useMutation({
    mutationFn: ({ vendorId, rate }: { vendorId: number; rate: number | null }) => pricingMarkupApi.setVendorRate(vendorId, rate),
    onSuccess: (row) => {
      const repriced = row.repriced ? ` ${row.repriced.changed} product price(s) updated.` : '';
      toast((row.price_markup_rate === null ? 'Vendor override removed.' : 'Vendor markup saved.') + repriced);
      setDrafts((d) => {
        const next = { ...d };
        delete next[row.vendor_id];
        return next;
      });
      void qc.invalidateQueries({ queryKey: QUERY_KEY });
      void qc.invalidateQueries({ queryKey: ['admin-pricing-markup-vendors'] });
    },
    onError: (err) => setError(errorMessage(err)),
  });

  const submit = (row: VendorMarkupRow, value: string) => {
    const problem = validateRate(value, { allowBlank: true });
    setError(problem);
    if (!problem) save.mutate({ vendorId: row.vendor_id, rate: value.trim() === '' ? null : Number(value) });
  };

  const rows: VendorMarkupRow[] = search.trim().length >= 2 ? (results.data ?? []) : overview.vendor_overrides;

  return (
    <Card role="group" aria-label="Vendor overrides">
      <h2 className="text-base font-bold text-neutral-900">Per-vendor markup</h2>
      <p className="mt-0.5 text-sm text-neutral-500">A vendor override wins over the food/grocery and platform markup. Blank removes the override.</p>
      <div className="mt-3 max-w-sm">
        <Field label="Find a vendor" htmlFor="markup-vendor-search">
          <Input id="markup-vendor-search" placeholder="Type at least 2 letters" value={search} onChange={(e) => setSearch(e.target.value)} />
        </Field>
      </div>
      {error && (
        <p role="alert" className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
          {error}
        </p>
      )}
      <div className="mt-3 overflow-x-auto">
        {rows.length === 0 ? (
          <p className="text-sm text-neutral-500">{search.trim().length >= 2 ? (results.isLoading ? 'Searching…' : 'No vendors found.') : 'No vendor overrides yet.'}</p>
        ) : (
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-xs uppercase tracking-wide text-neutral-500">
                <th className="py-1 pr-3 font-semibold">Vendor</th>
                <th className="py-1 pr-3 font-semibold">Service</th>
                <th className="py-1 pr-3 font-semibold">In effect</th>
                <th className="py-1 font-semibold">Override (%)</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((row) => {
                const value = drafts[row.vendor_id] ?? row.price_markup_rate ?? '';
                return (
                  <tr key={row.vendor_id} className="border-t border-ink-100">
                    <td className="py-2 pr-3 font-medium text-neutral-900">{row.business_name}</td>
                    <td className="py-2 pr-3 capitalize">{row.service}</td>
                    <td className="py-2 pr-3 tabular-nums">
                      {row.effective.rate}% <span className="text-xs text-neutral-400">({SOURCE_LABEL[row.effective.source]})</span>
                    </td>
                    <td className="py-2">
                      <div className="flex items-center gap-2">
                        <Input
                          aria-label={`Markup override for ${row.business_name}`}
                          className="w-24"
                          type="number"
                          min={0}
                          max={100}
                          step="0.01"
                          disabled={!canEdit}
                          value={value}
                          onChange={(e) => setDrafts((d) => ({ ...d, [row.vendor_id]: e.target.value }))}
                        />
                        {canEdit && (
                          <Button size="sm" variant="outline" loading={save.isPending && save.variables?.vendorId === row.vendor_id} onClick={() => submit(row, value)}>
                            Save
                          </Button>
                        )}
                      </div>
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        )}
      </div>
    </Card>
  );
}

function Reprice({ overview, canEdit }: { overview: MarkupOverview; canEdit: boolean }) {
  const qc = useQueryClient();
  const [service, setService] = useState<'' | 'food' | 'grocery'>('');
  const [result, setResult] = useState<RepriceSummary | null>(null);
  const [error, setError] = useState<string | null>(null);

  const run = useMutation({
    mutationFn: (dryRun: boolean) => pricingMarkupApi.apply({ dry_run: dryRun, service: service || null }),
    onSuccess: (summary) => {
      setResult(summary);
      setError(null);
      if (summary.persisted) {
        toast(`${summary.changed} product price(s) updated`);
        void qc.invalidateQueries({ queryKey: QUERY_KEY });
      }
    },
    onError: (err) => setError(errorMessage(err)),
  });

  const { catalogue } = overview;

  return (
    <Card role="group" aria-label="Re-price catalogue">
      <h2 className="text-base font-bold text-neutral-900">Re-price existing products</h2>
      <p className="mt-0.5 text-sm text-neutral-500">
        {catalogue.markup_priced} product(s) use markup pricing, {catalogue.legacy_priced} still use their old price, {catalogue.capped_at_mrp} are capped at MRP. The
        catalogue is re-priced automatically when the markup changes; use this to check the current prices or to re-run it by hand. Preview first.
      </p>
      <div className="mt-3 flex flex-wrap items-end gap-3">
        <Field label="Service" htmlFor="reprice-service">
          <Select id="reprice-service" value={service} onChange={(e) => setService(e.target.value as '' | 'food' | 'grocery')}>
            <option value="">Food and grocery</option>
            <option value="food">Food only</option>
            <option value="grocery">Grocery only</option>
          </Select>
        </Field>
        <Button variant="outline" loading={run.isPending && run.variables === true} onClick={() => run.mutate(true)}>
          Preview changes
        </Button>
        {canEdit && (
          <Button
            variant="danger"
            disabled={!result || result.persisted || result.changed === 0}
            loading={run.isPending && run.variables === false}
            onClick={() => {
              if (window.confirm(`Update ${result?.changed ?? 0} customer price(s)? Customers will see the new prices immediately.`)) run.mutate(false);
            }}
          >
            Apply new prices
          </Button>
        )}
      </div>
      {error && (
        <p role="alert" className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
          {error}
        </p>
      )}
      {result && (
        <div className="mt-3">
          <p className="text-sm text-neutral-700" data-testid="reprice-summary">
            {result.persisted ? 'Updated' : 'Would update'} {result.changed} of {result.scanned} product(s).
          </p>
          {result.sample.length > 0 && (
            <div className="mt-2 overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-xs uppercase tracking-wide text-neutral-500">
                    <th className="py-1 pr-3 font-semibold">Product</th>
                    <th className="py-1 pr-3 font-semibold">Vendor price</th>
                    <th className="py-1 pr-3 font-semibold">Customer price now</th>
                    <th className="py-1 pr-3 font-semibold">New customer price</th>
                    <th className="py-1 font-semibold">Markup</th>
                  </tr>
                </thead>
                <tbody>
                  {result.sample.map((row) => (
                    <tr key={row.product_id} className="border-t border-ink-100">
                      <td className="py-1 pr-3">{row.name}</td>
                      <td className="py-1 pr-3 tabular-nums">₹{row.vendor_price}</td>
                      <td className="py-1 pr-3 tabular-nums">₹{row.old_price}</td>
                      <td className="py-1 pr-3 tabular-nums">
                        ₹{row.new_price} {row.capped_at_mrp && <Badge tone="warning">MRP cap</Badge>}
                      </td>
                      <td className="py-1 tabular-nums">{row.markup_rate ? `${row.markup_rate}%` : 'off'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}
    </Card>
  );
}
