import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { MessageSquarePlus, Send } from 'lucide-react';
import { useAuthStore } from '@/store/authStore';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input, Select, Textarea } from '@/components/ui/input';
import { Pagination } from '@/components/ui/pagination';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { StatusBadge } from '@/components/ui/status';
import { toast } from '@/components/ui/toast';
import { formatDateTime } from '@/lib/utils';
import { cn } from '@/lib/utils';
import { fleetSupportApi, SUPPORT_CATEGORIES } from '@/repositories/operations';
import type { PartnerRole } from '@/typings/models';

export function SupportPage() {
  const role = (useAuthStore((s) => s.role) ?? 'delivery_partner') as PartnerRole;
  const qc = useQueryClient();
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<number | null>(null);
  const [creating, setCreating] = useState(false);
  const [form, setForm] = useState({ subject: '', description: '', category: 'payout' });
  const [reply, setReply] = useState('');

  const listQ = useQuery({ queryKey: ['fleet-support', role, page], queryFn: () => fleetSupportApi.list(role, page) });
  const ticketQ = useQuery({
    queryKey: ['fleet-support-ticket', role, selected],
    queryFn: () => fleetSupportApi.show(role, selected as number),
    enabled: selected !== null,
  });

  const createM = useMutation({
    mutationFn: () => fleetSupportApi.create(role, form),
    onSuccess: (ticket) => {
      toast(`Ticket ${ticket.ticket_number} created`);
      setForm({ subject: '', description: '', category: 'payout' });
      setCreating(false);
      setSelected(ticket.id);
      void qc.invalidateQueries({ queryKey: ['fleet-support', role] });
    },
    onError: (e) => toast(e instanceof Error ? e.message : 'Could not create ticket', 'error'),
  });

  const replyM = useMutation({
    mutationFn: () => fleetSupportApi.reply(role, selected as number, reply),
    onSuccess: () => {
      setReply('');
      void qc.invalidateQueries({ queryKey: ['fleet-support-ticket', role, selected] });
    },
    onError: (e) => toast(e instanceof Error ? e.message : 'Could not send message', 'error'),
  });

  const ticket = ticketQ.data;
  const closed = ticket ? ['closed', 'resolved', 'rejected'].includes(ticket.status) : true;

  return (
    <PageHeader
      title="Support"
      description="Raise an issue with payouts, jobs, documents or the app"
      actions={
        <Button size="sm" onClick={() => setCreating(true)}>
          <MessageSquarePlus className="h-4 w-4" /> New ticket
        </Button>
      }
    >
      <div className="grid gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
        <Card className="px-0 py-0">
          {listQ.isLoading ? (
            <Skeleton className="p-4" rows={4} />
          ) : listQ.isError || !listQ.data ? (
            <ErrorState onRetry={() => void listQ.refetch()} />
          ) : listQ.data.data.length === 0 ? (
            <p className="p-6 text-center text-sm text-neutral-500">No tickets yet.</p>
          ) : (
            <ul className="divide-y divide-ink-100">
              {listQ.data.data.map((t) => (
                <li key={t.id}>
                  <button
                    type="button"
                    onClick={() => {
                      setCreating(false);
                      setSelected(t.id);
                    }}
                    className={cn('w-full px-4 py-3 text-left hover:bg-ink-50', selected === t.id && 'bg-brand-50/60')}
                  >
                    <div className="flex items-center justify-between gap-2">
                      <span className="truncate text-sm font-semibold text-neutral-900">{t.subject}</span>
                      <StatusBadge status={t.status} />
                    </div>
                    <p className="mt-0.5 text-xs text-neutral-400">
                      {t.ticket_number} · {formatDateTime(t.created_at)}
                    </p>
                  </button>
                </li>
              ))}
            </ul>
          )}
          {listQ.data && (
            <Pagination page={listQ.data.current_page} lastPage={listQ.data.last_page} total={listQ.data.total} onChange={setPage} />
          )}
        </Card>

        <Card>
          {creating ? (
            <form
              className="space-y-3"
              onSubmit={(e) => {
                e.preventDefault();
                createM.mutate();
              }}
            >
              <h2 className="font-bold text-neutral-900">New support ticket</h2>
              <Field label="Category">
                <Select value={form.category} onChange={(e) => setForm({ ...form, category: e.target.value })}>
                  {SUPPORT_CATEGORIES.map(([value, label]) => (
                    <option key={value} value={value}>
                      {label}
                    </option>
                  ))}
                </Select>
              </Field>
              <Field label="Subject">
                <Input required maxLength={255} value={form.subject} onChange={(e) => setForm({ ...form, subject: e.target.value })} />
              </Field>
              <Field label="Describe the issue">
                <Textarea required rows={5} maxLength={5000} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} />
              </Field>
              <div className="flex gap-2">
                <Button type="submit" loading={createM.isPending}>
                  Submit
                </Button>
                <Button type="button" variant="ghost" onClick={() => setCreating(false)}>
                  Cancel
                </Button>
              </div>
            </form>
          ) : selected === null ? (
            <p className="py-10 text-center text-sm text-neutral-500">Select a ticket or create a new one.</p>
          ) : ticketQ.isLoading || !ticket ? (
            <Skeleton rows={4} />
          ) : (
            <div className="space-y-4">
              <div>
                <div className="flex items-center justify-between gap-2">
                  <h2 className="font-bold text-neutral-900">{ticket.subject}</h2>
                  <StatusBadge status={ticket.status} />
                </div>
                <p className="text-xs text-neutral-400">{ticket.ticket_number}</p>
              </div>
              <div className="max-h-96 space-y-2 overflow-y-auto">
                {(ticket.messages ?? []).map((m) => (
                  <div
                    key={m.id}
                    className={cn(
                      'rounded-xl px-3 py-2 text-sm',
                      m.is_from_customer ? 'ml-8 bg-brand-50 text-neutral-800' : 'mr-8 bg-ink-50 text-neutral-800'
                    )}
                  >
                    <p className="whitespace-pre-wrap break-words">{m.message}</p>
                    <p className="mt-1 text-[11px] text-neutral-400">
                      {m.is_from_customer ? 'You' : 'Support'} · {formatDateTime(m.created_at)}
                    </p>
                  </div>
                ))}
              </div>
              {!closed && (
                <form
                  className="flex gap-2"
                  onSubmit={(e) => {
                    e.preventDefault();
                    if (reply.trim()) replyM.mutate();
                  }}
                >
                  <Input value={reply} maxLength={2000} onChange={(e) => setReply(e.target.value)} placeholder="Write a reply…" />
                  <Button type="submit" loading={replyM.isPending} disabled={!reply.trim()}>
                    <Send className="h-4 w-4" />
                  </Button>
                </form>
              )}
            </div>
          )}
        </Card>
      </div>
    </PageHeader>
  );
}
