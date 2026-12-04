import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus, Trash2 } from 'lucide-react';
import { round4Api } from '@/repositories/round4';
import type {
  CanonicalDish,
  MaskedCallSession,
  MerchOrder,
  MerchProduct,
  Paginated,
  Translation,
  VendorAdCampaign,
  VendorSubscriptionPlan,
  VoicePromptAudio,
} from '@/repositories/round4';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input, Select } from '@/components/ui/input';
import { Switch } from '@/components/ui/controls';
import { Badge } from '@/components/ui/badge';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Modal } from '@/components/ui/modal';
import { toast } from '@/components/ui/toast';

const toastOk = (msg: string) => toast(msg, 'success');
const toastErr = (msg: string) => toast(msg, 'error');
import { ApiError } from '@/lib/api';

type Tab =
  | 'merch'
  | 'subscriptions'
  | 'ads'
  | 'incentives'
  | 'shifts'
  | 'dishes'
  | 'translations'
  | 'calls'
  | 'push'
  | 'voice';

const TABS: { id: Tab; label: string; hint: string }[] = [
  { id: 'push', label: 'Push test (R4-6)', hint: 'Send a test push to any user' },
  { id: 'voice', label: 'Voice prompts (R4-6)', hint: 'Upload multiple notification clips per event' },
  { id: 'merch', label: 'Merch (R4-3)', hint: 'Vooket Tape + branded SKUs' },
  { id: 'subscriptions', label: 'Subscriptions (R4-4)', hint: 'Vendor plans' },
  { id: 'ads', label: 'Ad campaigns (R4-4)', hint: 'Approve / reject vendor ads' },
  { id: 'incentives', label: 'Incentives (R4-9c)', hint: 'Partner bonus rules' },
  { id: 'shifts', label: 'Shift slots (R4-9a)', hint: 'Paid shift calendar' },
  { id: 'dishes', label: 'Canonical dishes (R4-7)', hint: 'Reroute dictionary' },
  { id: 'translations', label: 'Translations (R4-10)', hint: 'Four-app i18n catalog' },
  { id: 'calls', label: 'Masked calls (R4-11)', hint: 'IVR session log' },
];

function errorText(err: unknown, fallback: string): string {
  if (err instanceof ApiError) {
    const first = err.errors ? Object.values(err.errors).flat()[0] : null;
    return first ?? err.message;
  }
  return err instanceof Error ? err.message : fallback;
}

export function Round4ConsolePage() {
  // Each tab is its own URL (/round4/<tab>), so the sidebar links are real
  // routes and the browser back/forward navigate between features. The in-page
  // tab bar still works and keeps the URL in sync.
  const { tab: tabParam } = useParams<{ tab?: string }>();
  const navigate = useNavigate();
  const tab: Tab = TABS.some((t) => t.id === tabParam) ? (tabParam as Tab) : ('merch' as Tab);
  const setTab = (next: Tab) => {
    navigate(`/round4/${next}`, { replace: true });
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title={TABS.find((t) => t.id === tab)?.label.replace(/\s*\([^)]*\)$/, '') ?? 'Round 4 console'}
        description={TABS.find((t) => t.id === tab)?.hint ?? 'Zone shrink + slot booking + dark store assignment are live elsewhere; this console covers the rest of the R4 scope.'}
      />

      <Card className="p-2">
        <div className="flex flex-wrap gap-1">
          {TABS.map((t) => (
            <button
              key={t.id}
              type="button"
              onClick={() => setTab(t.id)}
              className={`rounded-md px-3 py-1.5 text-sm font-medium transition ${
                tab === t.id
                  ? 'bg-slate-900 text-white'
                  : 'text-slate-600 hover:bg-slate-100'
              }`}
            >
              {t.label}
            </button>
          ))}
        </div>
        <p className="mt-2 px-3 text-xs text-slate-500">{TABS.find((t) => t.id === tab)?.hint}</p>
      </Card>

      {tab === 'merch' && <MerchTab />}
      {tab === 'subscriptions' && <SubscriptionsTab />}
      {tab === 'ads' && <AdCampaignsTab />}
      {tab === 'incentives' && <IncentivesTab />}
      {tab === 'shifts' && <ShiftsTab />}
      {tab === 'dishes' && <DishesTab />}
      {tab === 'translations' && <TranslationsTab />}
      {tab === 'calls' && <MaskedCallsTab />}
      {tab === 'push' && <PushTestTab />}
      {tab === 'voice' && <VoicePromptsTab />}
    </div>
  );
}

// ============================= Voice prompts =============================
function VoicePromptsTab() {
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const [filterAudience, setFilterAudience] = useState<string>('');

  const audios = useQuery({
    queryKey: ['r4', 'voice-prompts', filterAudience],
    queryFn: () => round4Api.listVoicePrompts({
      audience: filterAudience || undefined,
      include_inactive: true,
    }),
  });

  const toggle = useMutation({
    mutationFn: (audio: VoicePromptAudio) =>
      round4Api.updateVoicePrompt(audio.id, { is_active: !audio.is_active }),
    onSuccess: () => {
      toastOk('Updated');
      qc.invalidateQueries({ queryKey: ['r4', 'voice-prompts'] });
    },
    onError: (err) => toastErr(errorText(err, 'Could not update')),
  });

  const remove = useMutation({
    mutationFn: (id: number) => round4Api.deleteVoicePrompt(id),
    onSuccess: () => {
      toastOk('Deleted');
      qc.invalidateQueries({ queryKey: ['r4', 'voice-prompts'] });
    },
    onError: (err) => toastErr(errorText(err, 'Could not delete')),
  });

  // Group by (event, audience) so the admin sees how many clips each
  // vendor/partner event has — the point of this feature is to see "order
  // placed, vendor" with 3 options to pick from.
  const grouped = (audios.data?.audios ?? []).reduce<Record<string, VoicePromptAudio[]>>((acc, a) => {
    const key = `${a.event}|${a.audience}|${a.locale ?? ''}`;
    (acc[key] = acc[key] || []).push(a);
    return acc;
  }, {});

  return (
    <>
      <Card className="p-4">
        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
          <h3 className="text-sm font-semibold">Voice prompt library</h3>
          <div className="flex items-center gap-2">
            <Select
              value={filterAudience}
              onChange={(e) => setFilterAudience(e.target.value)}
              className="text-sm"
            >
              <option value="">All audiences</option>
              {(audios.data?.audiences ?? []).map((a) => (
                <option key={a} value={a}>{a}</option>
              ))}
            </Select>
            <Button onClick={() => setOpen(true)}>
              <Plus className="h-4 w-4" /> Upload clips
            </Button>
          </div>
        </div>

        {audios.isLoading && <Skeleton className="h-32" />}
        {audios.isError && <ErrorState message="Could not load voice prompts" />}

        {audios.data && Object.keys(grouped).length === 0 && (
          <p className="rounded-md bg-slate-50 p-4 text-sm text-slate-600">
            No clips uploaded yet. Click <strong>Upload clips</strong> and pick several files at once — the vendor
            and delivery partner apps will offer them as a choice on this event.
          </p>
        )}

        <div className="space-y-4">
          {Object.entries(grouped).map(([key, group]) => {
            const [event, audience, locale] = key.split('|');
            return (
              <div key={key} className="rounded-lg border border-slate-200 p-3">
                <div className="mb-2 flex flex-wrap items-center gap-2">
                  <Badge tone="info">{event}</Badge>
                  <Badge tone="violet">{audience}</Badge>
                  {locale && <Badge tone="slate">{locale}</Badge>}
                  <span className="text-xs text-slate-500">{group.length} clip{group.length === 1 ? '' : 's'}</span>
                </div>
                <Table>
                  <THead>
                    <THeadRow>
                      <THeadCell>Label</THeadCell>
                      <THeadCell>Preview</THeadCell>
                      <THeadCell>Active</THeadCell>
                      <THeadCell className="w-10" />
                    </THeadRow>
                  </THead>
                  <TBody>
                    {group.map((a) => (
                      <TRow key={a.id}>
                        <TCell className="text-sm">{a.label}</TCell>
                        <TCell>
                          <audio controls src={a.audio_url} className="h-8" preload="none" />
                        </TCell>
                        <TCell>
                          <Switch checked={a.is_active} onChange={() => toggle.mutate(a)} />
                        </TCell>
                        <TCell>
                          <button
                            type="button"
                            onClick={() => {
                              if (confirm(`Delete "${a.label}"?`)) remove.mutate(a.id);
                            }}
                            className="text-slate-400 hover:text-rose-600"
                          >
                            <Trash2 className="h-4 w-4" />
                          </button>
                        </TCell>
                      </TRow>
                    ))}
                  </TBody>
                </Table>
              </div>
            );
          })}
        </div>
      </Card>

      {open && (
        <VoicePromptUploadModal
          audiences={audios.data?.audiences ?? ['all', 'vendor', 'delivery_partner', 'customer', 'driver']}
          onClose={() => setOpen(false)}
          onUploaded={() => {
            setOpen(false);
            qc.invalidateQueries({ queryKey: ['r4', 'voice-prompts'] });
          }}
        />
      )}
    </>
  );
}

function VoicePromptUploadModal({
  audiences,
  onClose,
  onUploaded,
}: {
  audiences: string[];
  onClose: () => void;
  onUploaded: () => void;
}) {
  const [event, setEvent] = useState('order.placed');
  const [audience, setAudience] = useState('vendor');
  const [locale, setLocale] = useState('');
  const [label, setLabel] = useState('');
  const [files, setFiles] = useState<File[]>([]);

  const upload = useMutation({
    mutationFn: () => round4Api.uploadVoicePrompts({
      event,
      audience,
      locale: locale || undefined,
      label,
      files,
    }),
    onSuccess: (r) => {
      toastOk(`${r.audios.length} clip${r.audios.length === 1 ? '' : 's'} uploaded`);
      onUploaded();
    },
    onError: (err) => toastErr(errorText(err, 'Upload failed')),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (files.length === 0) {
      toastErr('Pick at least one audio file');
      return;
    }
    upload.mutate();
  };

  return (
    <Modal open onOpenChange={(v) => { if (!v) onClose(); }} title="Upload voice prompt clips">
      <form onSubmit={submit} className="space-y-3">
        <Field label="Event (lifecycle hook, e.g. order.placed, order.ready, ride.arriving)">
          <Input value={event} onChange={(e) => setEvent(e.target.value)} required />
        </Field>
        <div className="grid grid-cols-2 gap-3">
          <Field label="Audience">
            <Select value={audience} onChange={(e) => setAudience(e.target.value)}>
              {audiences.map((a) => (
                <option key={a} value={a}>{a}</option>
              ))}
            </Select>
          </Field>
          <Field label="Locale (optional, e.g. hi, en, or)">
            <Input value={locale} onChange={(e) => setLocale(e.target.value)} />
          </Field>
        </div>
        <Field label="Label shown in the vendor/partner picker">
          <Input value={label} onChange={(e) => setLabel(e.target.value)} placeholder="New order chime" required />
        </Field>
        <Field label="Audio files (hold Ctrl / Shift to pick several at once — up to 10)">
          <input
            type="file"
            accept="audio/*"
            multiple
            onChange={(e) => setFiles(Array.from(e.target.files ?? []))}
            className="block w-full text-sm"
          />
        </Field>
        {files.length > 0 && (
          <ul className="rounded-md bg-slate-50 p-2 text-xs text-slate-600">
            {files.map((f) => (
              <li key={f.name}>{f.name} — {Math.round(f.size / 1024)} KB</li>
            ))}
          </ul>
        )}
        <div className="flex justify-end gap-2 pt-2">
          <Button type="button" variant="ghost" onClick={onClose}>Cancel</Button>
          <Button type="submit" loading={upload.isPending}>Upload {files.length || ''}</Button>
        </div>
      </form>
    </Modal>
  );
}

// ============================= Push test =============================
function PushTestTab() {
  const [userId, setUserId] = useState('');
  const [title, setTitle] = useState('Vooket test notification');
  const [body, setBody] = useState('If you see this on your phone, push notifications are working.');
  const [result, setResult] = useState<Awaited<ReturnType<typeof round4Api.sendPushTest>> | null>(null);

  const send = useMutation({
    mutationFn: () => round4Api.sendPushTest({ user_id: Number(userId), title, body }),
    onSuccess: (r) => {
      setResult(r);
      toastOk(`Sent to ${r.sent_to} device${r.sent_to === 1 ? '' : 's'}`);
    },
    onError: (err) => toastErr(errorText(err, 'Send failed')),
  });

  return (
    <div className="space-y-4">
      <Card className="p-4">
        <h3 className="mb-3 text-sm font-semibold">Send a test push</h3>
        <form onSubmit={(e) => { e.preventDefault(); send.mutate(); }} className="grid grid-cols-1 gap-3 md:grid-cols-3">
          <Field label="User ID"><Input type="number" value={userId} onChange={(e) => setUserId(e.target.value)} required /></Field>
          <Field label="Title"><Input value={title} onChange={(e) => setTitle(e.target.value)} /></Field>
          <Field label="Body"><Input value={body} onChange={(e) => setBody(e.target.value)} /></Field>
          <div className="md:col-span-3">
            <Button type="submit" loading={send.isPending}>Send push</Button>
          </div>
        </form>
      </Card>

      {result && (
        <Card className="p-4">
          <h3 className="mb-3 text-sm font-semibold">Last send</h3>
          <div className="space-y-2 text-sm">
            <div>
              <Badge tone={result.provider_configured ? 'success' : 'warning'}>
                Provider {result.provider_configured ? 'configured' : 'NOT configured'}
              </Badge>
              <span className="ml-3 text-slate-600">
                Delivered to <strong>{result.sent_to}</strong> device(s) for user #{result.user.id} ({result.user.name}).
              </span>
            </div>
            {!result.provider_configured && (
              <p className="rounded-md bg-amber-50 p-3 text-xs text-amber-800">
                No active push integration found. Go to <strong>Integrations → Push</strong> and add Firebase credentials
                (service account JSON) so FCM sends succeed.
              </p>
            )}
            {result.tokens.length === 0 && (
              <p className="rounded-md bg-slate-50 p-3 text-xs text-slate-700">
                This user has no registered devices. Ask them to open the app once with push permission granted.
              </p>
            )}
            {result.tokens.length > 0 && (
              <Table>
                <THead>
                  <THeadRow>
                    <THeadCell>App</THeadCell>
                    <THeadCell>Provider</THeadCell>
                    <THeadCell>Last used</THeadCell>
                  </THeadRow>
                </THead>
                <TBody>
                  {result.tokens.map((t, i) => (
                    <TRow key={i}>
                      <TCell className="text-xs">{t.app_id}</TCell>
                      <TCell><Badge>{t.provider}</Badge></TCell>
                      <TCell className="text-xs text-slate-500">{t.last_used_at ? new Date(t.last_used_at).toLocaleString() : '—'}</TCell>
                    </TRow>
                  ))}
                </TBody>
              </Table>
            )}
          </div>
        </Card>
      )}
    </div>
  );
}

// ================================= Merch =================================
function MerchTab() {
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const [editing, setEditing] = useState<MerchProduct | null>(null);

  const products = useQuery({
    queryKey: ['r4', 'merch', 'products'],
    queryFn: round4Api.listMerchProducts,
  });

  const orders = useQuery({
    queryKey: ['r4', 'merch', 'orders'],
    queryFn: round4Api.listMerchOrders,
  });

  const deactivate = useMutation({
    mutationFn: (id: number) => round4Api.deactivateMerchProduct(id),
    onSuccess: () => {
      toastOk('Deactivated');
      qc.invalidateQueries({ queryKey: ['r4', 'merch'] });
    },
    onError: (err) => toastErr(errorText(err, 'Could not deactivate')),
  });

  return (
    <>
      <Card className="p-4">
        <div className="mb-3 flex items-center justify-between">
          <h3 className="text-sm font-semibold">Catalogue</h3>
          <Button onClick={() => { setEditing(null); setOpen(true); }}>
            <Plus className="h-4 w-4" /> Add product
          </Button>
        </div>
        {products.isLoading && <Skeleton className="h-40" />}
        {products.isError && <ErrorState message="Could not load products" />}
        {products.data && (
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>SKU</THeadCell>
                <THeadCell>Name</THeadCell>
                <THeadCell className="text-right">Price</THeadCell>
                <THeadCell className="text-right">Stock</THeadCell>
                <THeadCell>First-free</THeadCell>
                <THeadCell>Status</THeadCell>
                <THeadCell className="w-10" />
              </THeadRow>
            </THead>
            <TBody>
              {products.data.products.map((p) => (
                <TRow key={p.id}>
                  <TCell className="font-mono text-xs">{p.sku}</TCell>
                  <TCell>{p.name}</TCell>
                  <TCell className="text-right">₹{p.price}</TCell>
                  <TCell className="text-right">{p.stock}</TCell>
                  <TCell>{p.is_first_time_free ? <Badge>Yes</Badge> : '—'}</TCell>
                  <TCell>{p.is_active ? <Badge tone="success">Active</Badge> : <Badge>Inactive</Badge>}</TCell>
                  <TCell className="text-right">
                    <Button variant="ghost" onClick={() => { setEditing(p); setOpen(true); }}>Edit</Button>
                    {p.is_active && <Button variant="ghost" onClick={() => deactivate.mutate(p.id)}><Trash2 className="h-4 w-4" /></Button>}
                  </TCell>
                </TRow>
              ))}
            </TBody>
          </Table>
        )}
      </Card>

      <Card className="p-4">
        <h3 className="mb-3 text-sm font-semibold">Recent orders</h3>
        {orders.isLoading && <Skeleton className="h-40" />}
        {orders.data && (
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>Order #</THeadCell>
                <THeadCell>Buyer</THeadCell>
                <THeadCell>Total</THeadCell>
                <THeadCell>Status</THeadCell>
                <THeadCell>Placed</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {(orders.data.orders as Paginated<MerchOrder>).data.map((o) => (
                <TRow key={o.id}>
                  <TCell className="font-mono text-xs">{o.order_number}</TCell>
                  <TCell>{o.buyer_type} #{o.buyer_id}</TCell>
                  <TCell>{o.is_complimentary ? <Badge>Free</Badge> : `₹${o.total}`}</TCell>
                  <TCell><Badge>{o.status}</Badge></TCell>
                  <TCell className="text-xs text-slate-500">{new Date(o.created_at).toLocaleString()}</TCell>
                </TRow>
              ))}
            </TBody>
          </Table>
        )}
      </Card>

      <MerchProductModal open={open} onOpenChange={setOpen} product={editing} onSaved={() => qc.invalidateQueries({ queryKey: ['r4', 'merch'] })} />
    </>
  );
}

function MerchProductModal({ open, onOpenChange, product, onSaved }: { open: boolean; onOpenChange: (v: boolean) => void; product: MerchProduct | null; onSaved: () => void }) {
  const [form, setForm] = useState({
    sku: product?.sku ?? '',
    name: product?.name ?? '',
    price: product?.price ?? '',
    stock: String(product?.stock ?? '0'),
    for_party: product?.for_party ?? 'all',
    is_first_time_free: product?.is_first_time_free ?? false,
    is_active: product?.is_active ?? true,
  });

  const save = useMutation({
    mutationFn: async () => {
      const body = { ...form, price: Number(form.price), stock: Number(form.stock) };
      if (product) return round4Api.updateMerchProduct(product.id, body as never);
      return round4Api.createMerchProduct(body as never);
    },
    onSuccess: () => { toastOk('Saved'); onSaved(); onOpenChange(false); },
    onError: (err) => toastErr(errorText(err, 'Save failed')),
  });

  const onSubmit = (e: FormEvent) => { e.preventDefault(); save.mutate(); };

  return (
    <Modal open={open} onOpenChange={onOpenChange} title={product ? 'Edit product' : 'New product'}>
      <form onSubmit={onSubmit} className="space-y-3">
        <Field label="SKU"><Input value={form.sku} onChange={(e) => setForm({ ...form, sku: e.target.value })} required /></Field>
        <Field label="Name"><Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required /></Field>
        <div className="grid grid-cols-2 gap-3">
          <Field label="Price (₹)"><Input type="number" step="0.01" value={form.price} onChange={(e) => setForm({ ...form, price: e.target.value })} required /></Field>
          <Field label="Stock"><Input type="number" value={form.stock} onChange={(e) => setForm({ ...form, stock: e.target.value })} required /></Field>
        </div>
        <Field label="For party">
          <Select value={form.for_party} onChange={(e) => setForm({ ...form, for_party: e.target.value as never })}>
            <option value="all">Everyone</option>
            <option value="vendor">Vendor</option>
            <option value="delivery_partner">Delivery partner</option>
            <option value="driver">Driver</option>
          </Select>
        </Field>
        <Switch checked={form.is_first_time_free} onChange={(v) => setForm({ ...form, is_first_time_free: v })} label="First purchase free per buyer" />
        <Switch checked={form.is_active} onChange={(v) => setForm({ ...form, is_active: v })} label="Active" />
        <div className="flex justify-end gap-2 pt-2">
          <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button type="submit" loading={save.isPending}>Save</Button>
        </div>
      </form>
    </Modal>
  );
}

// ============================== Subscriptions ==============================
function SubscriptionsTab() {
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const [editing, setEditing] = useState<VendorSubscriptionPlan | null>(null);
  const plans = useQuery({ queryKey: ['r4', 'plans'], queryFn: round4Api.listPlans });
  const del = useMutation({
    mutationFn: (id: number) => round4Api.deactivatePlan(id),
    onSuccess: () => { toastOk('Plan deactivated'); qc.invalidateQueries({ queryKey: ['r4', 'plans'] }); },
    onError: (err) => toastErr(errorText(err, 'Delete failed')),
  });

  return (
    <Card className="p-4">
      <div className="mb-3 flex items-center justify-between">
        <h3 className="text-sm font-semibold">Vendor subscription plans</h3>
        <Button onClick={() => { setEditing(null); setOpen(true); }}><Plus className="h-4 w-4" /> New plan</Button>
      </div>
      {plans.isLoading && <Skeleton className="h-40" />}
      {plans.data && (
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Name</THeadCell>
              <THeadCell>Slug</THeadCell>
              <THeadCell className="text-right">Monthly</THeadCell>
              <THeadCell className="text-right">Annual</THeadCell>
              <THeadCell>Status</THeadCell>
              <THeadCell className="text-right">Actions</THeadCell>
            </THeadRow>
          </THead>
          <TBody>
            {plans.data.plans.map((p) => (
              <TRow key={p.id}>
                <TCell>{p.name}</TCell>
                <TCell className="font-mono text-xs">{p.slug}</TCell>
                <TCell className="text-right">₹{p.monthly_price}</TCell>
                <TCell className="text-right">{p.annual_price ? `₹${p.annual_price}` : '—'}</TCell>
                <TCell>{p.is_active ? <Badge tone="success">Active</Badge> : <Badge>Inactive</Badge>}</TCell>
                <TCell className="text-right">
                  <div className="flex justify-end gap-1">
                    <Button variant="ghost" size="sm" onClick={() => { setEditing(p); setOpen(true); }} aria-label={`Edit ${p.name}`}>Edit</Button>
                    {p.is_active && (
                      <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => { if (confirm(`Deactivate plan "${p.name}"? Vendors already on it keep access until expiry.`)) del.mutate(p.id); }}
                        loading={del.isPending && del.variables === p.id}
                        aria-label={`Delete ${p.name}`}
                      >
                        <Trash2 className="h-4 w-4" />
                      </Button>
                    )}
                  </div>
                </TCell>
              </TRow>
            ))}
          </TBody>
        </Table>
      )}
      <PlanModal
        open={open}
        onOpenChange={setOpen}
        plan={editing}
        onSaved={() => { qc.invalidateQueries({ queryKey: ['r4', 'plans'] }); setEditing(null); }}
      />
    </Card>
  );
}

function PlanModal({
  open,
  onOpenChange,
  plan,
  onSaved,
}: {
  open: boolean;
  onOpenChange: (v: boolean) => void;
  plan: VendorSubscriptionPlan | null;
  onSaved: () => void;
}) {
  const initial = () => ({
    name: plan?.name ?? '',
    monthly_price: plan ? String(plan.monthly_price) : '',
    annual_price: plan?.annual_price != null ? String(plan.annual_price) : '',
    features: plan?.features ? JSON.stringify(plan.features) : '',
    is_active: plan?.is_active ?? true,
  });
  const [form, setForm] = useState(initial);
  useEffect(() => { setForm(initial()); /* reset when switching between plans */ // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [plan?.id, open]);

  const save = useMutation({
    mutationFn: () => {
      const body = {
        name: form.name,
        monthly_price: form.monthly_price,
        annual_price: form.annual_price || null,
        features: form.features ? JSON.parse(form.features) : null,
        is_active: form.is_active,
      } as never;
      return plan ? round4Api.updatePlan(plan.id, body) : round4Api.createPlan(body);
    },
    onSuccess: () => { toastOk(plan ? 'Plan updated' : 'Plan created'); onSaved(); onOpenChange(false); },
    onError: (err) => toastErr(errorText(err, 'Save failed')),
  });
  return (
    <Modal open={open} onOpenChange={onOpenChange} title={plan ? `Edit plan · ${plan.name}` : 'New plan'}>
      <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }} className="space-y-3">
        <Field label="Name"><Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required /></Field>
        <div className="grid grid-cols-2 gap-3">
          <Field label="Monthly (₹)"><Input type="number" step="0.01" value={form.monthly_price} onChange={(e) => setForm({ ...form, monthly_price: e.target.value })} required /></Field>
          <Field label="Annual (₹)"><Input type="number" step="0.01" value={form.annual_price} onChange={(e) => setForm({ ...form, annual_price: e.target.value })} /></Field>
        </div>
        <Field label="Features (JSON)" hint='e.g. {"priority_rank": 2, "ad_impressions": 5000}'>
          <Input value={form.features} onChange={(e) => setForm({ ...form, features: e.target.value })} />
        </Field>
        {plan && (
          <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} />
            Active (uncheck to hide from new signups)
          </label>
        )}
        <div className="flex justify-end gap-2 pt-2">
          <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button type="submit" loading={save.isPending}>{plan ? 'Save changes' : 'Create plan'}</Button>
        </div>
      </form>
    </Modal>
  );
}

// ================================ Ads ================================
function AdCampaignsTab() {
  const qc = useQueryClient();
  const campaigns = useQuery({ queryKey: ['r4', 'ads'], queryFn: round4Api.listCampaigns });
  const review = useMutation({
    mutationFn: (p: { id: number; action: 'approve' | 'reject' | 'pause' | 'resume' | 'complete' }) =>
      round4Api.reviewCampaign(p.id, p.action),
    onSuccess: () => { toastOk('Updated'); qc.invalidateQueries({ queryKey: ['r4', 'ads'] }); },
    onError: (err) => toastErr(errorText(err, 'Update failed')),
  });

  return (
    <Card className="p-4">
      <h3 className="mb-3 text-sm font-semibold">Vendor ad campaigns</h3>
      {campaigns.isLoading && <Skeleton className="h-40" />}
      {campaigns.data && (
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Vendor</THeadCell>
              <THeadCell>Type</THeadCell>
              <THeadCell className="text-right">Budget</THeadCell>
              <THeadCell>Window</THeadCell>
              <THeadCell>Status</THeadCell>
              <THeadCell />
            </THeadRow>
          </THead>
          <TBody>
            {(campaigns.data.campaigns as Paginated<VendorAdCampaign>).data.map((c) => (
              <TRow key={c.id}>
                <TCell>{c.vendor?.business_name ?? `Vendor #${c.vendor_id}`}</TCell>
                <TCell>{c.type}</TCell>
                <TCell className="text-right">₹{c.budget}</TCell>
                <TCell className="text-xs">{new Date(c.starts_at).toLocaleDateString()} → {new Date(c.ends_at).toLocaleDateString()}</TCell>
                <TCell><Badge>{c.status}</Badge></TCell>
                <TCell className="text-right">
                  {c.status === 'pending_approval' && (
                    <>
                      <Button variant="ghost" onClick={() => review.mutate({ id: c.id, action: 'approve' })}>Approve</Button>
                      <Button variant="ghost" onClick={() => review.mutate({ id: c.id, action: 'reject' })}>Reject</Button>
                    </>
                  )}
                  {c.status === 'active' && (
                    <Button variant="ghost" onClick={() => review.mutate({ id: c.id, action: 'pause' })}>Pause</Button>
                  )}
                  {c.status === 'paused' && (
                    <Button variant="ghost" onClick={() => review.mutate({ id: c.id, action: 'resume' })}>Resume</Button>
                  )}
                </TCell>
              </TRow>
            ))}
          </TBody>
        </Table>
      )}
    </Card>
  );
}

// ============================= Incentives =============================
function IncentivesTab() {
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const rules = useQuery({ queryKey: ['r4', 'incentives'], queryFn: round4Api.listIncentives });

  return (
    <Card className="p-4">
      <div className="mb-3 flex items-center justify-between">
        <h3 className="text-sm font-semibold">Partner incentive rules</h3>
        <Button onClick={() => setOpen(true)}><Plus className="h-4 w-4" /> New rule</Button>
      </div>
      {rules.isLoading && <Skeleton className="h-40" />}
      {rules.data && (
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Name</THeadCell>
              <THeadCell>Service</THeadCell>
              <THeadCell>Trigger</THeadCell>
              <THeadCell className="text-right">Threshold</THeadCell>
              <THeadCell className="text-right">Bonus</THeadCell>
              <THeadCell>Effective</THeadCell>
              <THeadCell>Status</THeadCell>
            </THeadRow>
          </THead>
          <TBody>
            {rules.data.rules.map((r) => (
              <TRow key={r.id}>
                <TCell>{r.name}</TCell>
                <TCell>{r.service ?? 'any'}</TCell>
                <TCell className="text-xs">{r.trigger}</TCell>
                <TCell className="text-right">{r.threshold}</TCell>
                <TCell className="text-right">₹{r.bonus_amount}</TCell>
                <TCell className="text-xs">{r.effective_from}{r.effective_until ? ` → ${r.effective_until}` : ''}</TCell>
                <TCell>{r.is_active ? <Badge tone="success">Active</Badge> : <Badge>Inactive</Badge>}</TCell>
              </TRow>
            ))}
          </TBody>
        </Table>
      )}
      <IncentiveModal open={open} onOpenChange={setOpen} onSaved={() => qc.invalidateQueries({ queryKey: ['r4', 'incentives'] })} />
    </Card>
  );
}

function IncentiveModal({ open, onOpenChange, onSaved }: { open: boolean; onOpenChange: (v: boolean) => void; onSaved: () => void }) {
  const [form, setForm] = useState({
    name: '', service: 'food', trigger: 'orders_completed',
    threshold: '', bonus_amount: '', effective_from: new Date().toISOString().slice(0, 10),
  });
  const save = useMutation({
    mutationFn: () => round4Api.createIncentive({ ...form, is_active: true } as never),
    onSuccess: () => { toastOk('Created'); onSaved(); onOpenChange(false); },
    onError: (err) => toastErr(errorText(err, 'Save failed')),
  });
  return (
    <Modal open={open} onOpenChange={onOpenChange} title="New incentive rule">
      <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }} className="space-y-3">
        <Field label="Name"><Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required /></Field>
        <div className="grid grid-cols-2 gap-3">
          <Field label="Service">
            <Select value={form.service} onChange={(e) => setForm({ ...form, service: e.target.value })}>
              <option value="food">Food</option>
              <option value="grocery">Grocery</option>
              <option value="ride">Ride</option>
              <option value="all">All</option>
            </Select>
          </Field>
          <Field label="Trigger">
            <Select value={form.trigger} onChange={(e) => setForm({ ...form, trigger: e.target.value })}>
              <option value="orders_completed">Orders completed</option>
              <option value="earnings_crossed">Earnings crossed</option>
              <option value="on_time_streak">On-time streak</option>
            </Select>
          </Field>
        </div>
        <div className="grid grid-cols-2 gap-3">
          <Field label="Threshold"><Input type="number" step="0.01" value={form.threshold} onChange={(e) => setForm({ ...form, threshold: e.target.value })} required /></Field>
          <Field label="Bonus (₹)"><Input type="number" step="0.01" value={form.bonus_amount} onChange={(e) => setForm({ ...form, bonus_amount: e.target.value })} required /></Field>
        </div>
        <Field label="Effective from"><Input type="date" value={form.effective_from} onChange={(e) => setForm({ ...form, effective_from: e.target.value })} required /></Field>
        <div className="flex justify-end gap-2 pt-2">
          <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button type="submit" loading={save.isPending}>Save</Button>
        </div>
      </form>
    </Modal>
  );
}

// ================================ Shifts ================================
function ShiftsTab() {
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const slots = useQuery({ queryKey: ['r4', 'shifts'], queryFn: round4Api.listShiftSlots });
  const del = useMutation({
    mutationFn: (id: number) => round4Api.deleteShiftSlot(id),
    onSuccess: () => { toastOk('Deleted'); qc.invalidateQueries({ queryKey: ['r4', 'shifts'] }); },
    onError: (err) => toastErr(errorText(err, 'Delete failed')),
  });

  return (
    <Card className="p-4">
      <div className="mb-3 flex items-center justify-between">
        <h3 className="text-sm font-semibold">Partner shift slots</h3>
        <Button onClick={() => setOpen(true)}><Plus className="h-4 w-4" /> New slot</Button>
      </div>
      {slots.isLoading && <Skeleton className="h-40" />}
      {slots.data && (
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Date</THeadCell>
              <THeadCell>Service</THeadCell>
              <THeadCell>Window</THeadCell>
              <THeadCell className="text-right">Capacity</THeadCell>
              <THeadCell className="text-right">Fee</THeadCell>
              <THeadCell className="text-right">Booked</THeadCell>
              <THeadCell />
            </THeadRow>
          </THead>
          <TBody>
            {slots.data.slots.map((s) => (
              <TRow key={s.id}>
                <TCell>{s.shift_date}</TCell>
                <TCell><Badge>{s.service}</Badge></TCell>
                <TCell className="text-xs">{s.starts_at} → {s.ends_at}</TCell>
                <TCell className="text-right">{s.capacity}</TCell>
                <TCell className="text-right">₹{s.slot_fee}</TCell>
                <TCell className="text-right">{s.bookings_count ?? 0}</TCell>
                <TCell className="text-right">
                  <Button variant="ghost" onClick={() => del.mutate(s.id)}><Trash2 className="h-4 w-4" /></Button>
                </TCell>
              </TRow>
            ))}
          </TBody>
        </Table>
      )}
      <ShiftSlotModal open={open} onOpenChange={setOpen} onSaved={() => qc.invalidateQueries({ queryKey: ['r4', 'shifts'] })} />
    </Card>
  );
}

function ShiftSlotModal({ open, onOpenChange, onSaved }: { open: boolean; onOpenChange: (v: boolean) => void; onSaved: () => void }) {
  const [form, setForm] = useState({ shift_date: new Date().toISOString().slice(0, 10), service: 'food', starts_at: '10:00:00', ends_at: '14:00:00', capacity: '5', slot_fee: '0' });
  const save = useMutation({
    mutationFn: () => round4Api.createShiftSlot(form as never),
    onSuccess: () => { toastOk('Created'); onSaved(); onOpenChange(false); },
    onError: (err) => toastErr(errorText(err, 'Save failed')),
  });
  return (
    <Modal open={open} onOpenChange={onOpenChange} title="New shift slot">
      <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }} className="space-y-3">
        <Field label="Date"><Input type="date" value={form.shift_date} onChange={(e) => setForm({ ...form, shift_date: e.target.value })} required /></Field>
        <Field label="Service">
          <Select value={form.service} onChange={(e) => setForm({ ...form, service: e.target.value })}>
            <option value="food">Food</option>
            <option value="grocery">Grocery</option>
            <option value="ride">Ride</option>
          </Select>
        </Field>
        <div className="grid grid-cols-2 gap-3">
          <Field label="Starts"><Input value={form.starts_at} onChange={(e) => setForm({ ...form, starts_at: e.target.value })} placeholder="10:00:00" required /></Field>
          <Field label="Ends"><Input value={form.ends_at} onChange={(e) => setForm({ ...form, ends_at: e.target.value })} placeholder="14:00:00" required /></Field>
        </div>
        <div className="grid grid-cols-2 gap-3">
          <Field label="Capacity"><Input type="number" value={form.capacity} onChange={(e) => setForm({ ...form, capacity: e.target.value })} required /></Field>
          <Field label="Slot fee (₹)"><Input type="number" step="0.01" value={form.slot_fee} onChange={(e) => setForm({ ...form, slot_fee: e.target.value })} required /></Field>
        </div>
        <div className="flex justify-end gap-2 pt-2">
          <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button type="submit" loading={save.isPending}>Save</Button>
        </div>
      </form>
    </Modal>
  );
}

// ============================ Canonical dishes ============================
function DishesTab() {
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const dishes = useQuery({ queryKey: ['r4', 'dishes'], queryFn: round4Api.listDishes });
  const del = useMutation({
    mutationFn: (id: number) => round4Api.deleteDish(id),
    onSuccess: () => { toastOk('Deleted'); qc.invalidateQueries({ queryKey: ['r4', 'dishes'] }); },
    onError: (err) => toastErr(errorText(err, 'Delete failed')),
  });

  return (
    <Card className="p-4">
      <div className="mb-3 flex items-center justify-between">
        <h3 className="text-sm font-semibold">Canonical dishes</h3>
        <Button onClick={() => setOpen(true)}><Plus className="h-4 w-4" /> New dish</Button>
      </div>
      {dishes.isLoading && <Skeleton className="h-40" />}
      {dishes.data && (
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Name</THeadCell>
              <THeadCell>Veg type</THeadCell>
              <THeadCell />
            </THeadRow>
          </THead>
          <TBody>
            {dishes.data.dishes.map((d: CanonicalDish) => (
              <TRow key={d.id}>
                <TCell>{d.name}</TCell>
                <TCell><Badge>{d.veg_type}</Badge></TCell>
                <TCell className="text-right">
                  <Button variant="ghost" onClick={() => del.mutate(d.id)}><Trash2 className="h-4 w-4" /></Button>
                </TCell>
              </TRow>
            ))}
          </TBody>
        </Table>
      )}
      <DishModal open={open} onOpenChange={setOpen} onSaved={() => qc.invalidateQueries({ queryKey: ['r4', 'dishes'] })} />
    </Card>
  );
}

function DishModal({ open, onOpenChange, onSaved }: { open: boolean; onOpenChange: (v: boolean) => void; onSaved: () => void }) {
  const [form, setForm] = useState({ name: '', veg_type: 'veg' as 'veg' | 'non_veg' | 'egg', description: '' });
  const save = useMutation({
    mutationFn: () => round4Api.createDish(form as never),
    onSuccess: () => { toastOk('Created'); onSaved(); onOpenChange(false); },
    onError: (err) => toastErr(errorText(err, 'Save failed')),
  });
  return (
    <Modal open={open} onOpenChange={onOpenChange} title="New canonical dish">
      <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }} className="space-y-3">
        <Field label="Name"><Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required /></Field>
        <Field label="Veg type">
          <Select value={form.veg_type} onChange={(e) => setForm({ ...form, veg_type: e.target.value as never })}>
            <option value="veg">Veg</option>
            <option value="non_veg">Non-veg</option>
            <option value="egg">Egg</option>
          </Select>
        </Field>
        <Field label="Description"><Input value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} /></Field>
        <div className="flex justify-end gap-2 pt-2">
          <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button type="submit" loading={save.isPending}>Save</Button>
        </div>
      </form>
    </Modal>
  );
}

// ============================ Translations ============================
function TranslationsTab() {
  const qc = useQueryClient();
  const [filter, setFilter] = useState({ namespace: '', key: '', locale: '' });
  const [open, setOpen] = useState(false);
  const translations = useQuery({
    queryKey: ['r4', 'translations', filter],
    queryFn: () => round4Api.listTranslations(filter),
  });
  const del = useMutation({
    mutationFn: (id: number) => round4Api.deleteTranslation(id),
    onSuccess: () => { toastOk('Deleted'); qc.invalidateQueries({ queryKey: ['r4', 'translations'] }); },
    onError: (err) => toastErr(errorText(err, 'Delete failed')),
  });

  return (
    <Card className="p-4">
      <div className="mb-3 flex items-center justify-between">
        <h3 className="text-sm font-semibold">Translations ({translations.data?.locales.join(', ') ?? '…'})</h3>
        <Button onClick={() => setOpen(true)}><Plus className="h-4 w-4" /> Add / update</Button>
      </div>
      <div className="mb-3 grid grid-cols-3 gap-2">
        <Input placeholder="Namespace" value={filter.namespace} onChange={(e) => setFilter({ ...filter, namespace: e.target.value })} />
        <Input placeholder="Key" value={filter.key} onChange={(e) => setFilter({ ...filter, key: e.target.value })} />
        <Input placeholder="Locale" value={filter.locale} onChange={(e) => setFilter({ ...filter, locale: e.target.value })} />
      </div>
      {translations.isLoading && <Skeleton className="h-40" />}
      {translations.data && (
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Namespace</THeadCell>
              <THeadCell>Key</THeadCell>
              <THeadCell>Locale</THeadCell>
              <THeadCell>Title</THeadCell>
              <THeadCell>Body</THeadCell>
              <THeadCell />
            </THeadRow>
          </THead>
          <TBody>
            {(translations.data.translations as Paginated<Translation>).data.map((t) => (
              <TRow key={t.id}>
                <TCell className="font-mono text-xs">{t.namespace}</TCell>
                <TCell className="font-mono text-xs">{t.key}</TCell>
                <TCell><Badge>{t.locale}</Badge></TCell>
                <TCell className="max-w-[220px] truncate text-xs">{t.title ?? '—'}</TCell>
                <TCell className="max-w-[300px] truncate text-xs">{t.body ?? '—'}</TCell>
                <TCell className="text-right">
                  <Button variant="ghost" onClick={() => del.mutate(t.id)}><Trash2 className="h-4 w-4" /></Button>
                </TCell>
              </TRow>
            ))}
          </TBody>
        </Table>
      )}
      <TranslationModal
        open={open}
        onOpenChange={setOpen}
        locales={translations.data?.locales ?? ['en', 'hi']}
        onSaved={() => qc.invalidateQueries({ queryKey: ['r4', 'translations'] })}
      />
    </Card>
  );
}

function TranslationModal({ open, onOpenChange, locales, onSaved }: { open: boolean; onOpenChange: (v: boolean) => void; locales: string[]; onSaved: () => void }) {
  const [form, setForm] = useState({ namespace: 'notification', key: '', locale: locales[0] ?? 'en', title: '', body: '' });
  const save = useMutation({
    mutationFn: () => round4Api.upsertTranslation(form as never),
    onSuccess: () => { toastOk('Saved'); onSaved(); onOpenChange(false); },
    onError: (err) => toastErr(errorText(err, 'Save failed')),
  });
  return (
    <Modal open={open} onOpenChange={onOpenChange} title="Translation">
      <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }} className="space-y-3">
        <div className="grid grid-cols-2 gap-3">
          <Field label="Namespace"><Input value={form.namespace} onChange={(e) => setForm({ ...form, namespace: e.target.value })} required /></Field>
          <Field label="Locale">
            <Select value={form.locale} onChange={(e) => setForm({ ...form, locale: e.target.value })}>
              {locales.map((l) => <option key={l} value={l}>{l}</option>)}
            </Select>
          </Field>
        </div>
        <Field label="Key"><Input value={form.key} onChange={(e) => setForm({ ...form, key: e.target.value })} required /></Field>
        <Field label="Title"><Input value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></Field>
        <Field label="Body"><Input value={form.body} onChange={(e) => setForm({ ...form, body: e.target.value })} /></Field>
        <div className="flex justify-end gap-2 pt-2">
          <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button type="submit" loading={save.isPending}>Save</Button>
        </div>
      </form>
    </Modal>
  );
}

// ============================ Masked calls ============================
function MaskedCallsTab() {
  const calls = useQuery({ queryKey: ['r4', 'calls'], queryFn: round4Api.listMaskedCalls });
  return (
    <Card className="p-4">
      <h3 className="mb-3 text-sm font-semibold">Masked IVR sessions</h3>
      {calls.isLoading && <Skeleton className="h-40" />}
      {calls.data && (
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Session</THeadCell>
              <THeadCell>Provider</THeadCell>
              <THeadCell>Order / Ride</THeadCell>
              <THeadCell>Proxy #</THeadCell>
              <THeadCell>Status</THeadCell>
              <THeadCell>Duration</THeadCell>
              <THeadCell>Started</THeadCell>
            </THeadRow>
          </THead>
          <TBody>
            {(calls.data.sessions as Paginated<MaskedCallSession>).data.map((c) => (
              <TRow key={c.id}>
                <TCell className="font-mono text-xs">{c.provider_session_id}</TCell>
                <TCell><Badge>{c.provider}</Badge></TCell>
                <TCell className="text-xs">{c.order_id ? `order #${c.order_id}` : c.ride_id ? `ride #${c.ride_id}` : '—'}</TCell>
                <TCell className="font-mono text-xs">{c.proxy_number ?? '—'}</TCell>
                <TCell><Badge>{c.status}</Badge></TCell>
                <TCell className="text-xs">{c.duration_seconds ?? '—'}s</TCell>
                <TCell className="text-xs text-slate-500">{c.started_at ? new Date(c.started_at).toLocaleString() : '—'}</TCell>
              </TRow>
            ))}
          </TBody>
        </Table>
      )}
    </Card>
  );
}
