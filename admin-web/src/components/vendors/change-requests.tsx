import { useState } from 'react';
import type { FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, X } from 'lucide-react';
import {
  CHANGE_STATUS_LABELS,
  CHANGE_TYPE_LABELS,
  vendorChangesApi,
  type BankValues,
  type ChangeDayHours,
  type VendorChangeFilters,
  type VendorChangeRequest,
  type VendorChangeStatus,
} from '@/repositories/vendor-changes';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Modal } from '@/components/ui/modal';
import { Field, Textarea } from '@/components/ui/input';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Pagination } from '@/components/ui/pagination';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { hasPermission } from '@/lib/permissions';
import { cn, formatDateTime } from '@/lib/utils';
import { useAuthStore } from '@/store/authStore';

const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
/** Monday first, Sunday last. */
const WEEK_ORDER = [1, 2, 3, 4, 5, 6, 0];

/** "18:30" → "6:30 PM" */
export function formatTime12(time: string | null | undefined): string {
  if (!time || !/^\d{2}:\d{2}/.test(time)) return '';
  const [h, m] = time.slice(0, 5).split(':').map(Number);
  const hour = h % 12 === 0 ? 12 : h % 12;
  return `${hour}:${String(m).padStart(2, '0')} ${h >= 12 ? 'PM' : 'AM'}`;
}

/** "Holiday" or "11:00 AM – 3:00 PM, 6:00 PM – 11:00 PM" (older rows without slots read as one slot). */
export function describeDay(row: ChangeDayHours | undefined): string {
  if (!row || row.closed) return 'Holiday';
  const slots = row.slots && row.slots.length > 0 ? row.slots : row.open && row.close ? [{ open: row.open, close: row.close }] : [];
  if (slots.length === 0) return 'Holiday';
  return [...slots]
    .sort((a, b) => a.open.localeCompare(b.open))
    .map((s) => `${formatTime12(s.open)} – ${formatTime12(s.close)}`)
    .join(', ');
}

export function canApproveVendorChanges(profile: Parameters<typeof hasPermission>[0]): boolean {
  return hasPermission(profile, 'vendors.approve');
}

const statusTone: Record<VendorChangeStatus, 'warning' | 'success' | 'danger' | 'neutral'> = {
  pending: 'warning',
  approved: 'success',
  rejected: 'danger',
  superseded: 'neutral',
  cancelled: 'neutral',
};

function HoursComparison({ request }: { request: VendorChangeRequest }) {
  const current = request.previous.hours ?? [];
  const requested = request.requested.hours ?? [];
  return (
    <table className="w-full text-sm">
      <thead>
        <tr className="border-b border-ink-100 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500">
          <th className="py-1.5 pr-3">Day</th>
          <th className="py-1.5 pr-3">Current</th>
          <th className="py-1.5">Requested</th>
        </tr>
      </thead>
      <tbody>
        {WEEK_ORDER.map((day) => {
          const before = describeDay(current.find((r) => r.day === day));
          const after = describeDay(requested.find((r) => r.day === day));
          const changed = before !== after;
          return (
            <tr key={day} className={cn('border-b border-ink-50 last:border-0', changed && 'bg-amber-50/60')} data-changed={changed || undefined}>
              <td className="py-1.5 pr-3 font-medium text-neutral-800">{DAY_NAMES[day]}</td>
              <td className="py-1.5 pr-3 text-neutral-500">{before}</td>
              <td className={cn('py-1.5', changed ? 'font-semibold text-neutral-900' : 'text-neutral-500')}>{after}</td>
            </tr>
          );
        })}
      </tbody>
    </table>
  );
}

const BANK_ROWS: Array<[keyof BankValues, string]> = [
  ['bank_account_name', 'Account holder'],
  ['bank_account_number', 'Account number'],
  ['bank_ifsc', 'IFSC'],
  ['bank_name', 'Bank'],
];

function BankComparison({ request }: { request: VendorChangeRequest }) {
  return (
    <table className="w-full text-sm">
      <thead>
        <tr className="border-b border-ink-100 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500">
          <th className="py-1.5 pr-3">Field</th>
          <th className="py-1.5 pr-3">Current (used for payouts)</th>
          <th className="py-1.5">Requested</th>
        </tr>
      </thead>
      <tbody>
        {BANK_ROWS.map(([key, label]) => {
          const before = request.previous[key] ?? '—';
          const after = request.requested[key] ?? '—';
          const changed = before !== after;
          return (
            <tr key={key} className={cn('border-b border-ink-50 last:border-0', changed && 'bg-amber-50/60')}>
              <td className="py-1.5 pr-3 font-medium text-neutral-800">{label}</td>
              <td className="py-1.5 pr-3 font-mono text-neutral-500">{before}</td>
              <td className={cn('py-1.5 font-mono', changed ? 'font-semibold text-neutral-900' : 'text-neutral-500')}>{after}</td>
            </tr>
          );
        })}
      </tbody>
    </table>
  );
}

/** One change request: what changes, who asked, and Approve / Reject for pending ones. */
export function ChangeRequestCard({
  request,
  canApprove,
  showVendor = true,
  onReject,
}: {
  request: VendorChangeRequest;
  canApprove: boolean;
  showVendor?: boolean;
  onReject: (request: VendorChangeRequest) => void;
}) {
  const qc = useQueryClient();
  const approve = useMutation({
    mutationFn: () => vendorChangesApi.approve(request.id),
    onSuccess: () => {
      toast(request.type === 'bank_details' ? 'Bank account approved. Payouts now use it.' : 'Opening hours approved and now live.');
      void qc.invalidateQueries({ queryKey: ['admin-vendor-changes'] });
      void qc.invalidateQueries({ queryKey: ['admin-vendor-review', request.vendor_id] });
    },
    onError: (e) => toast(e instanceof Error ? e.message : 'Could not approve the change', 'error'),
  });

  const isPending = request.status === 'pending';

  return (
    <Card className="space-y-3" data-testid={`change-request-${request.id}`}>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <div className="flex flex-wrap items-center gap-2">
            <Badge tone="info">{CHANGE_TYPE_LABELS[request.type] ?? request.type}</Badge>
            <Badge tone={statusTone[request.status]}>{CHANGE_STATUS_LABELS[request.status] ?? request.status}</Badge>
            {showVendor && request.vendor && (
              <Link to={`/vendors/${request.vendor.id}`} className="text-sm font-semibold text-brand-700 hover:underline">
                {request.vendor.business_name}
              </Link>
            )}
          </div>
          <p className="mt-1 text-xs text-neutral-500">
            Requested {formatDateTime(request.created_at)}
            {request.requested_by ? ` by ${request.requested_by.name}` : ''}
          </p>
        </div>
        {isPending && canApprove && (
          <div className="flex gap-2">
            <Button size="sm" variant="outline" onClick={() => onReject(request)} disabled={approve.isPending}>
              <X className="h-3.5 w-3.5" /> Reject
            </Button>
            <Button size="sm" variant="success" loading={approve.isPending} onClick={() => approve.mutate()}>
              <Check className="h-3.5 w-3.5" /> Approve
            </Button>
          </div>
        )}
      </div>

      <div className="overflow-x-auto">{request.type === 'bank_details' ? <BankComparison request={request} /> : <HoursComparison request={request} />}</div>

      {!isPending && request.reviewed_by && (
        <p className="text-xs text-neutral-500">
          {CHANGE_STATUS_LABELS[request.status]} by {request.reviewed_by.name} on {formatDateTime(request.reviewed_at)}
          {request.review_note ? ` · Reason: ${request.review_note}` : ''}
        </p>
      )}
    </Card>
  );
}

/** Reject a pending change with a reason the vendor sees. */
export function RejectChangeModal({ request, onClose }: { request: VendorChangeRequest | null; onClose: () => void }) {
  return (
    <Modal
      open={request !== null}
      onOpenChange={(open) => !open && onClose()}
      title="Reject change"
      description={request ? `${CHANGE_TYPE_LABELS[request.type]} · ${request.vendor?.business_name ?? `Vendor #${request.vendor_id}`}` : undefined}
    >
      {request && <RejectForm request={request} onClose={onClose} />}
    </Modal>
  );
}

function RejectForm({ request, onClose }: { request: VendorChangeRequest; onClose: () => void }) {
  const qc = useQueryClient();
  const [reason, setReason] = useState('');
  const [error, setError] = useState<string | null>(null);

  const reject = useMutation({
    mutationFn: () => vendorChangesApi.reject(request.id, reason.trim()),
    onSuccess: () => {
      toast('Change rejected. The vendor keeps the current details.');
      void qc.invalidateQueries({ queryKey: ['admin-vendor-changes'] });
      void qc.invalidateQueries({ queryKey: ['admin-vendor-review', request.vendor_id] });
      onClose();
    },
    onError: (err) =>
      setError(err instanceof ApiError && err.errors ? (Object.values(err.errors).flat()[0] ?? err.message) : err instanceof Error ? err.message : 'Could not reject the change'),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (reason.trim().length < 3) {
      setError('Enter a reason for the vendor (at least 3 characters).');
      return;
    }
    setError(null);
    reject.mutate();
  };

  return (
    <form className="space-y-4" onSubmit={submit} noValidate>
      <Field label="Reason" required htmlFor="reject-reason" hint="Shown to the vendor and recorded in the audit log.">
        <Textarea
          id="reject-reason"
          rows={3}
          maxLength={500}
          value={reason}
          onChange={(e) => setReason(e.target.value)}
          placeholder="e.g. The account holder name does not match the business"
          autoFocus
        />
      </Field>
      {error && (
        <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
          {error}
        </p>
      )}
      <div className="flex justify-end gap-2">
        <Button type="button" variant="outline" onClick={onClose}>
          Cancel
        </Button>
        <Button type="submit" variant="danger" loading={reject.isPending}>
          Reject change
        </Button>
      </div>
    </form>
  );
}

/** A paginated list of change requests (the Approvals page and the vendor detail tab). */
export function ChangeRequestList({ filters, showVendor = true, empty }: { filters: Omit<VendorChangeFilters, 'page'>; showVendor?: boolean; empty: string }) {
  const profile = useAuthStore((s) => s.profile);
  const canApprove = canApproveVendorChanges(profile);
  const [page, setPage] = useState(1);
  const [rejecting, setRejecting] = useState<VendorChangeRequest | null>(null);

  const { data, isLoading, isError, refetch, isFetching } = useQuery({
    queryKey: ['admin-vendor-changes', { ...filters, page }],
    queryFn: () => vendorChangesApi.list({ ...filters, page }),
    placeholderData: keepPreviousData,
  });

  if (isLoading) return <Skeleton className="p-6" />;
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />;

  return (
    <div className={isFetching ? 'opacity-70 transition-opacity' : 'transition-opacity'}>
      {data.data.length === 0 ? (
        <Card>
          <p className="text-sm text-neutral-500">{empty}</p>
        </Card>
      ) : (
        <div className="space-y-4">
          {data.data.map((request) => (
            <ChangeRequestCard key={request.id} request={request} canApprove={canApprove} showVendor={showVendor} onReject={setRejecting} />
          ))}
        </div>
      )}
      {data.last_page > 1 && (
        <Card className="mt-4 px-0 py-0">
          <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        </Card>
      )}
      <RejectChangeModal request={rejecting} onClose={() => setRejecting(null)} />
    </div>
  );
}
