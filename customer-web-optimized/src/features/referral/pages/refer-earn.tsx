import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Copy, Gift, Loader2, MessageCircle, Share2, ShoppingBag, UserPlus, Wallet as WalletIcon } from 'lucide-react';
import { Card } from '@/shared/components/ui/card';
import { Button } from '@/shared/components/ui/button';
import { Input } from '@/shared/components/ui/input';
import { Skeleton } from '@/shared/components/ui/skeleton';
import { ErrorState } from '@/shared/components/ui/state';
import { toast } from '@/shared/components/ui/toast';
import { ApiError } from '@/shared/services/apiClient';
import { cn, formatDate } from '@/shared/utils/utils';
import { referralApi, rupees, type ReferralFriendStatus, type ReferralOverview } from '../services/referral-api';

const STATUS_LABELS: Record<ReferralFriendStatus, string> = {
  pending: 'Pending',
  credited: 'Credited',
  expired: 'Expired',
  not_eligible: 'Not eligible',
};

const STATUS_CLASSES: Record<ReferralFriendStatus, string> = {
  pending: 'bg-amber-50 text-amber-700',
  credited: 'bg-emerald-50 text-emerald-700',
  expired: 'bg-neutral-100 text-neutral-500',
  not_eligible: 'bg-neutral-100 text-neutral-500',
};

const errorMessage = (error: unknown, fallback: string) => {
  if (error instanceof ApiError && error.errors) {
    const first = Object.values(error.errors).flat()[0];
    if (first) return first;
  }
  return error instanceof Error && error.message ? error.message : fallback;
};

/**
 * Refer & Earn (opened from the profile and the home banner): the customer's
 * code, WhatsApp / link sharing, how it works, and every friend they referred
 * with the reward's status. A new customer can also apply a friend's code.
 * Mirrors customer-app-optimized/src/features/referral/pages/refer-earn.tsx.
 */
export function ReferEarnPage() {
  const overview = useQuery({ queryKey: ['referral'], queryFn: () => referralApi.overview() });

  return (
    <div className="mx-auto max-w-2xl space-y-4">
      <h1 className="text-xl font-extrabold text-neutral-900">Refer &amp; earn</h1>
      {overview.isLoading ? (
        <Skeleton className="h-64 w-full rounded-3xl" />
      ) : overview.isError || !overview.data ? (
        <ErrorState title="Couldn't load Refer & earn" action={{ label: 'Retry', onClick: () => void overview.refetch() }} />
      ) : (
        <ReferBody data={overview.data} />
      )}
    </div>
  );
}

function ReferBody({ data }: { data: ReferralOverview }) {
  const { rule } = data;
  const whatsappUrl = `https://wa.me/?text=${encodeURIComponent(data.share_message)}`;

  const copy = async (text: string, done: string) => {
    try {
      await navigator.clipboard.writeText(text);
      toast(done);
    } catch {
      toast('Could not copy. Long-press the code to copy it.', 'error');
    }
  };

  const shareMore = async () => {
    if (typeof navigator.share === 'function') {
      try {
        await navigator.share({ title: 'Join me on Vooket', text: data.share_message, url: data.share_url });
      } catch {
        // dismissed
      }
      return;
    }
    void copy(data.share_message, 'Invite message copied');
  };

  return (
    <>
      <section className="rounded-3xl bg-gradient-to-br from-brand-600 to-brand-800 p-6 text-white">
        <span className="mb-3 flex h-10 w-10 items-center justify-center rounded-full bg-white/20">
          <Gift className="h-5 w-5" />
        </span>
        <h2 className="text-xl font-extrabold">
          {rule.referrer_reward > 0 ? `Invite friends, earn ${rupees(rule.referrer_reward)} each` : 'Invite friends to Vooket'}
        </h2>
        <p className="mt-1 text-sm text-white/85">
          {rule.referee_reward > 0 ? `Your friend gets ${rupees(rule.referee_reward)} too, after their first order.` : 'Share Vooket with friends and family.'}
        </p>
        <p className="mt-4 text-[11px] font-bold uppercase tracking-wider text-white/80">Your referral code</p>
        <div className="mt-1 flex items-center justify-between rounded-2xl border-2 border-dashed border-brand-300 bg-white px-4 py-3">
          <span className="select-all text-2xl font-black tracking-[0.2em] text-brand-800" aria-label={`Referral code ${data.referral_code}`}>
            {data.referral_code}
          </span>
          <button
            type="button"
            className="rounded-lg p-1.5 text-brand-700 hover:bg-brand-50"
            aria-label="Copy code"
            onClick={() => void copy(data.referral_code, 'Code copied')}
          >
            <Copy className="h-5 w-5" />
          </button>
        </div>
        {!data.is_active && <p className="mt-2 text-xs text-white/80">Refer &amp; earn is paused right now. Rewards for friends who already joined still count.</p>}
      </section>

      <div className="grid grid-cols-3 gap-2">
        <a
          href={whatsappUrl}
          target="_blank"
          rel="noreferrer"
          className="flex h-11 items-center justify-center gap-1.5 rounded-xl bg-[#1f9d55] text-sm font-bold text-white hover:bg-[#1a8a4a]"
        >
          <MessageCircle className="h-4 w-4" /> WhatsApp
        </a>
        <Button variant="outline" onClick={() => void copy(data.share_url, 'Link copied')}>
          <Copy className="h-4 w-4" /> Copy link
        </Button>
        <Button variant="outline" onClick={() => void shareMore()}>
          <Share2 className="h-4 w-4" /> More
        </Button>
      </div>

      <div className="grid grid-cols-3 gap-2">
        <Stat label="Earned" value={rupees(data.total_earned)} />
        <Stat label="Pending" value={rupees(data.pending_amount)} />
        <Stat label="Friends joined" value={String(data.total_referrals)} />
      </div>

      {data.referred_by && (
        <Card>
          <p className="font-bold text-neutral-900">You joined with {data.referred_by.name}&apos;s code</p>
          <p className="mt-1 text-sm text-neutral-500">
            {data.referred_by.status === 'credited'
              ? `${rupees(data.referred_by.reward)} was added to your wallet.`
              : data.referred_by.status === 'pending'
                ? `Complete your first order of ${rupees(rule.min_order_amount)} or more${data.referred_by.expires_at ? ` by ${formatDate(data.referred_by.expires_at)}` : ''} to get ${rupees(data.referred_by.reward)}.`
                : 'This welcome reward is no longer available.'}
          </p>
        </Card>
      )}

      {data.can_apply_code && <ApplyCodeCard />}

      <Card>
        <h2 className="mb-2 text-base font-extrabold text-neutral-900">How it works</h2>
        <ol className="space-y-3">
          <Step icon={Share2} n={1} title="Share your code" body="Send your link or code to friends on WhatsApp or anywhere." />
          <Step icon={UserPlus} n={2} title="Friend signs up" body="They create a Vooket account using your code or link." />
          <Step
            icon={ShoppingBag}
            n={3}
            title={rule.min_orders > 1 ? `They complete ${rule.min_orders} orders` : 'They complete their first order'}
            body={`Each order of ${rupees(rule.min_order_amount)} or more, within ${rule.window_days} days of joining.`}
          />
          <Step
            icon={WalletIcon}
            n={4}
            title="You both earn wallet cash"
            body={`You get ${rupees(rule.referrer_reward)} and your friend gets ${rupees(rule.referee_reward)} in the Vooket wallet.`}
          />
        </ol>
        <p className="mt-3 text-xs text-neutral-500">
          One reward per friend. Rewards are not given for your own accounts or the same phone.
          {rule.max_rewards_per_referrer != null ? ` You can earn for up to ${rule.max_rewards_per_referrer} friends.` : ''}
          {rule.max_earnings_per_referrer != null ? ` Earnings are capped at ${rupees(rule.max_earnings_per_referrer)}.` : ''}
        </p>
        {data.cap_reached && <p className="mt-2 text-xs font-semibold text-amber-700">You have reached the referral reward limit. Friends still get their reward.</p>}
      </Card>

      <Card>
        <h2 className="mb-2 text-base font-extrabold text-neutral-900">Your rewards</h2>
        {data.referrals.length === 0 ? (
          <p className="text-sm text-neutral-500">No friends yet. Share your code to start earning.</p>
        ) : (
          <ul className="divide-y divide-neutral-100">
            {data.referrals.map((r) => (
              <li key={r.id} className="flex items-center gap-3 py-3">
                <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-brand-50 text-sm font-extrabold text-brand-700">
                  {r.friend_name.slice(0, 1).toUpperCase()}
                </span>
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-sm font-bold text-neutral-900">{r.friend_name}</span>
                  <span className="block text-xs text-neutral-500">
                    {r.status === 'credited' && r.rewarded_at
                      ? `Credited ${formatDate(r.rewarded_at)}`
                      : r.status === 'pending' && r.expires_at
                        ? `Joined${r.joined_at ? ` ${formatDate(r.joined_at)}` : ''} · first order by ${formatDate(r.expires_at)}`
                        : r.joined_at
                          ? `Joined ${formatDate(r.joined_at)}`
                          : ''}
                  </span>
                </span>
                <span className="flex flex-col items-end gap-1">
                  <span className="text-sm font-extrabold text-neutral-900">{r.capped && r.reward === 0 ? '—' : rupees(r.reward)}</span>
                  <span className={cn('rounded-full px-2 py-0.5 text-[11px] font-extrabold', STATUS_CLASSES[r.status])}>{STATUS_LABELS[r.status]}</span>
                </span>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </>
  );
}

function ApplyCodeCard() {
  const queryClient = useQueryClient();
  const [code, setCode] = useState('');
  const apply = useMutation({
    mutationFn: () => referralApi.apply(code),
    onSuccess: (result) => {
      toast(result.reward > 0 ? `Code applied. You get ${rupees(result.reward)} after your first order.` : 'Code applied');
      setCode('');
      void queryClient.invalidateQueries({ queryKey: ['referral'] });
    },
    onError: (error) => toast(errorMessage(error, 'Could not apply the code.'), 'error'),
  });

  return (
    <Card>
      <p className="font-bold text-neutral-900">Have a friend&apos;s code?</p>
      <p className="mt-1 text-sm text-neutral-500">Apply it before your first order to get your welcome reward.</p>
      <form
        className="mt-3 flex gap-2"
        onSubmit={(e) => {
          e.preventDefault();
          if (code.trim()) apply.mutate();
        }}
      >
        <Input
          aria-label="Friend's referral code"
          placeholder="Enter referral code"
          value={code}
          maxLength={20}
          onChange={(e) => setCode(e.target.value.toUpperCase())}
          className="font-bold tracking-wider"
        />
        <Button type="submit" disabled={!code.trim() || apply.isPending}>
          {apply.isPending && <Loader2 className="h-4 w-4 animate-spin" />}
          Apply
        </Button>
      </form>
    </Card>
  );
}

function Stat({ label, value }: { label: string; value: string }) {
  return (
    <Card className="py-3 text-center">
      <p className="text-lg font-extrabold text-neutral-900">{value}</p>
      <p className="text-xs text-neutral-500">{label}</p>
    </Card>
  );
}

function Step({ icon: Icon, n, title, body }: { icon: typeof Gift; n: number; title: string; body: string }) {
  return (
    <li className="flex gap-3">
      <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-brand-50 text-brand-700">
        <Icon className="h-4 w-4" />
      </span>
      <span>
        <span className="block text-sm font-bold text-neutral-900">
          {n}. {title}
        </span>
        <span className="block text-xs text-neutral-500">{body}</span>
      </span>
    </li>
  );
}
