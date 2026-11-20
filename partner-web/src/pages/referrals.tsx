import { useQuery } from '@tanstack/react-query';
import { Copy, Gift, Share2, Store, Wallet } from 'lucide-react';
import { referralsApi } from '@/repositories/referrals';
import type { ReferralStatus } from '@/repositories/referrals';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { StatCard } from '@/components/ui/stat';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { toast } from '@/components/ui/toast';
import { formatCurrency, formatDate } from '@/lib/utils';

const STATUS_LABELS: Record<ReferralStatus, string> = {
  pending: 'Pending',
  approved: 'Approved',
  completed: 'Completed',
  rejected: 'Rejected',
  expired: 'Expired',
};

const STATUS_TONES: Record<ReferralStatus, 'warning' | 'info' | 'success' | 'danger' | 'slate'> = {
  pending: 'warning',
  approved: 'info',
  completed: 'success',
  rejected: 'danger',
  expired: 'slate',
};

/**
 * The delivery partner's / rider's referral code for restaurants and stores,
 * the programme terms, the referred businesses and the earnings.
 */
export function ReferralsPage() {
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['vendor-restaurant-referrals'], queryFn: () => referralsApi.mine() });

  // Restaurants register on the vendor portal; link to it when its URL is configured.
  const vendorPortal = (import.meta.env.VITE_VENDOR_WEB_URL as string | undefined)?.replace(/\/+$/, '') ?? '';
  const link = data?.referral_code && vendorPortal ? `${vendorPortal}/register?ref=${encodeURIComponent(data.referral_code)}` : '';
  const shareText = data?.referral_code
    ? `List your restaurant or store on Vooket${link ? ` at ${link}` : ''} and enter my referral code ${data.referral_code} when you register.`
    : '';

  const copy = async (text: string, what: string) => {
    try {
      await navigator.clipboard.writeText(text);
      toast(`${what} copied`);
    } catch {
      toast('Could not copy. Select and copy it manually.', 'error');
    }
  };

  const share = async () => {
    if (navigator.share) {
      try {
        await navigator.share({ title: 'Join Vooket', text: shareText, ...(link ? { url: link } : {}) });
        return;
      } catch {
        // Cancelled or unsupported: fall back to copying.
      }
    }
    await copy(shareText, 'Invite message');
  };

  return (
    <>
      <PageHeader title="Refer a restaurant" description="Know a restaurant or store that should be on Vooket? Invite them and earn when they start delivering orders." />
      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <div className="space-y-4">
          <Card>
            {data.can_refer && data.referral_code ? (
              <div className="flex flex-wrap items-center justify-between gap-4">
                <div>
                  <p className="text-xs font-medium uppercase tracking-wide text-neutral-500">Your referral code</p>
                  <p className="mt-1 font-mono text-3xl font-black tracking-widest text-neutral-900">{data.referral_code}</p>
                  {data.program && (
                    <p className="mt-2 max-w-xl text-sm text-neutral-600">
                      Earn <strong>{formatCurrency(data.program.incentive_amount)}</strong> in your wallet for every restaurant or store that joins with
                      your code and delivers {data.program.min_delivered_orders} orders within {data.program.window_days} days of approval.
                    </p>
                  )}
                </div>
                <div className="flex flex-wrap gap-2">
                  <Button variant="outline" onClick={() => void copy(data.referral_code!, 'Code')}>
                    <Copy className="h-4 w-4" /> Copy code
                  </Button>
                  {link && (
                    <Button variant="outline" onClick={() => void copy(link, 'Link')}>
                      <Copy className="h-4 w-4" /> Copy link
                    </Button>
                  )}
                  <Button onClick={() => void share()}>
                    <Share2 className="h-4 w-4" /> Share invite
                  </Button>
                </div>
              </div>
            ) : (
              <p className="text-sm text-neutral-500">
                {data.program && !data.program.is_enabled
                  ? 'Restaurant referrals are paused right now. Your earlier referrals are listed below.'
                  : 'Referrals open once your account is approved.'}
              </p>
            )}
          </Card>

          <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
            <StatCard label="Restaurants referred" value={data.summary.total} icon={Store} />
            <StatCard label="In progress" value={data.summary.pending + data.summary.approved} icon={Gift} tone="accent" />
            <StatCard label="Completed" value={data.summary.completed} icon={Gift} tone="success" />
            <StatCard label="Total earned" value={formatCurrency(data.summary.total_earned)} sub={`${formatCurrency(data.summary.pending_incentive)} still to earn`} icon={Wallet} tone="success" />
          </div>

          <Card className="px-0 py-0">
            {data.referrals.length === 0 ? (
              <p className="px-5 py-8 text-center text-sm text-neutral-500">No referrals yet. Share your code to get started.</p>
            ) : (
              <Table>
                <THead>
                  <THeadRow>
                    <THeadCell>Restaurant / store</THeadCell>
                    <THeadCell>Status</THeadCell>
                    <THeadCell>Progress</THeadCell>
                    <THeadCell className="text-right">Reward</THeadCell>
                    <THeadCell>Referred on</THeadCell>
                  </THeadRow>
                </THead>
                <TBody>
                  {data.referrals.map((r) => (
                    <TRow key={r.id}>
                      <TCell className="font-semibold text-neutral-900">{r.restaurant_name ?? 'Restaurant'}</TCell>
                      <TCell>
                        <Badge tone={STATUS_TONES[r.status] ?? 'neutral'}>{STATUS_LABELS[r.status] ?? r.status}</Badge>
                        {r.rejection_reason && <p className="mt-0.5 text-xs text-red-700">{r.rejection_reason}</p>}
                      </TCell>
                      <TCell className="text-sm">
                        {r.status === 'pending'
                          ? 'Waiting for approval'
                          : r.status === 'approved'
                            ? `${r.qualifying_orders} of ${r.required_orders} orders${r.expires_at ? ` · ends ${formatDate(r.expires_at)}` : ''}`
                            : r.status === 'completed'
                              ? `Credited ${formatDate(r.completed_at)}`
                              : '—'}
                      </TCell>
                      <TCell className={`text-right font-semibold ${r.status === 'completed' ? 'text-emerald-700' : 'text-neutral-700'}`}>{formatCurrency(r.incentive_amount)}</TCell>
                      <TCell className="text-sm text-neutral-500">{formatDate(r.created_at)}</TCell>
                    </TRow>
                  ))}
                </TBody>
              </Table>
            )}
          </Card>
        </div>
      )}
    </>
  );
}
