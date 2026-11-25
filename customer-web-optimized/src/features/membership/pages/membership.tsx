import { useRef } from 'react';
import { Link } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, Crown, Loader2, Lock, MapPin, Wallet as WalletIcon } from 'lucide-react';
import { Card } from '@/shared/components/ui/card';
import { Skeleton } from '@/shared/components/ui/skeleton';
import { ErrorState } from '@/shared/components/ui/state';
import { toast } from '@/shared/components/ui/toast';
import { useAppStore } from '@/shared/stores/appStore';
import { cn } from '@/shared/utils/utils';
import { describeRankPerks } from '@/shared/utils/rankDiscount';
import {
  GOLD_BRAND,
  membershipApi,
  newAttemptKey,
  planBenefitLines,
  rupees,
  type GoldPlan,
  type MembershipOverview,
  type RankChartRow,
} from '../services/membership-api';

/**
 * Vooket Gold screen (opened from the profile "Join Vooket Gold" card and the
 * home Gold strip): the customer's rank and progress, the rank chart with
 * every rank's requirements and benefits, and the Gold plan(s) to join.
 */
export function MembershipPage() {
  const location = useAppStore((s) => s.location);
  const point = { latitude: location?.latitude ?? null, longitude: location?.longitude ?? null };
  const overview = useQuery({
    queryKey: ['membership', point.latitude, point.longitude],
    queryFn: () => membershipApi.overview(point),
  });

  return (
    <div className="mx-auto max-w-2xl space-y-4">
      <h1 className="text-xl font-extrabold text-neutral-900">{GOLD_BRAND}</h1>
      {overview.isLoading ? (
        <Skeleton className="h-64 w-full rounded-3xl" />
      ) : overview.isError || !overview.data ? (
        <ErrorState title="Couldn't load your membership" action={{ label: 'Retry', onClick: () => void overview.refetch() }} />
      ) : (
        <MembershipBody data={overview.data} />
      )}
    </div>
  );
}

function MembershipBody({ data }: { data: MembershipOverview }) {
  const { rank, membership, benefit } = data;
  const progress = rank.progress_percent ?? 100;

  return (
    <>
      <section className="rounded-3xl bg-ink-900 p-6 text-white">
        <span className="mb-3 flex h-10 w-10 items-center justify-center rounded-full bg-gradient-to-b from-amber-300 to-amber-600 text-ink-950">
          <Crown className="h-5 w-5" />
        </span>
        {membership ? (
          <>
            <h2 className="text-lg font-extrabold text-amber-300">You are a {GOLD_BRAND} member</h2>
            <p className="text-sm text-neutral-200">
              {membership.plan_name} · {membership.days_left} {membership.days_left === 1 ? 'day' : 'days'} left
              {membership.orders_left != null ? ` · ${membership.orders_left} of ${membership.order_limit} orders left` : ''}
            </p>
          </>
        ) : benefit?.source === 'rank' ? (
          <>
            <h2 className="text-lg font-extrabold text-amber-300">{GOLD_BRAND} is included with your rank</h2>
            <p className="text-sm text-neutral-200">Your {rank.name} rank gives you {benefit.plan_name} benefits for free.</p>
          </>
        ) : (
          <>
            <h2 className="text-lg font-extrabold text-amber-300">Join {GOLD_BRAND}</h2>
            <p className="text-sm text-neutral-200">Free delivery and extra savings on every order.</p>
          </>
        )}
        {data.upcoming.length > 0 && <p className="mt-1 text-xs text-neutral-400">Next plan starts when this one ends ({data.upcoming.length} queued).</p>}
      </section>

      <Card className="p-5">
        <p className="text-xs font-bold uppercase tracking-wide text-neutral-500">Your rank</p>
        <p className="text-2xl font-extrabold text-neutral-900">{rank.name ?? 'Unranked'}</p>
        <p className="text-sm text-neutral-500">
          {rank.stats.completed_count} completed orders and rides · {rupees(rank.stats.spend)} spent
        </p>
        {rank.next ? (
          <>
            <div className="mt-3 h-2 overflow-hidden rounded-full bg-neutral-100" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={progress}>
              <div className="h-2 rounded-full bg-amber-500" style={{ width: `${Math.max(4, progress)}%` }} />
            </div>
            <p className="mt-1.5 text-sm text-neutral-500">
              {progress}% to {rank.next.name}: {rank.next.remaining_completed} more {rank.next.remaining_completed === 1 ? 'order' : 'orders'}
              {rank.next.remaining_spend > 0 ? ` and ${rupees(rank.next.remaining_spend)} more spend` : ''}
            </p>
          </>
        ) : (
          <p className="mt-2 text-sm text-neutral-500">You are at the top rank.</p>
        )}
      </Card>

      <Card className="p-5">
        <h2 className="mb-2 text-base font-extrabold text-neutral-900">Rank chart</h2>
        <ol className="space-y-1">
          {data.rank_chart.map((row) => (
            <RankRow key={row.slug} row={row} plans={data.plans} />
          ))}
        </ol>
      </Card>

      {data.plans.length === 0 ? (
        <Card className="p-5 text-sm text-neutral-500">{GOLD_BRAND} plans are not available right now.</Card>
      ) : (
        data.plans.map((plan) => <PlanCard key={plan.id} plan={plan} walletBalance={data.wallet_balance} isMember={membership !== null} />)
      )}
    </>
  );
}

function RankRow({ row, plans }: { row: RankChartRow; plans: GoldPlan[] }) {
  const goldNotes = row.gold
    .map((g) => {
      const plan = plans.find((p) => p.id === g.plan_id);
      if (!plan) return null;
      if (g.included) return `${plan.name} free`;
      if (g.extra_discount_percent > 0) return `+${g.extra_discount_percent}% extra with ${plan.name}`;
      return null;
    })
    .filter((n): n is string => Boolean(n));

  return (
    <li className={cn('flex gap-3 rounded-xl px-2 py-2.5', row.is_current && 'bg-amber-50')} aria-current={row.is_current ? 'true' : undefined}>
      <span
        className={cn('mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-white', row.is_reached ? 'bg-amber-500' : 'bg-neutral-300')}
        style={row.color ? { backgroundColor: row.color } : undefined}
      >
        {row.is_reached ? <Check className="h-3 w-3" /> : <Lock className="h-2.5 w-2.5" />}
      </span>
      <div className="min-w-0 flex-1">
        <p className="flex items-center gap-2 text-[15px] font-bold text-neutral-900">
          {row.name}
          {row.is_current && <span className="rounded bg-ink-900 px-1.5 py-0.5 text-[10px] font-extrabold text-white">YOU</span>}
        </p>
        <p className="text-[13px] text-neutral-500">
          {row.min_completed === 0 && row.min_spend === 0 ? 'Everyone starts here' : `${row.min_completed} completed orders · ${rupees(row.min_spend)} spent`}
        </p>
        {describeRankPerks(row.perks).map((perk) => (
          <p key={perk} className="text-[13px] font-semibold text-success">✓ {perk}</p>
        ))}
        {row.benefits.map((b) => (
          <p key={b} className="text-[13px] text-neutral-700">• {b}</p>
        ))}
        {goldNotes.map((n) => (
          <p key={n} className="text-[13px] font-semibold text-amber-700">★ {n}</p>
        ))}
      </div>
    </li>
  );
}

function PlanCard({ plan, walletBalance, isMember }: { plan: GoldPlan; walletBalance: number; isMember: boolean }) {
  const queryClient = useQueryClient();
  const attemptKey = useRef(newAttemptKey());
  const shortBy = Math.max(0, plan.price - walletBalance);

  const purchase = useMutation({
    mutationFn: () => membershipApi.purchase(plan.id, attemptKey.current),
    onSuccess: () => {
      attemptKey.current = newAttemptKey();
      toast(`${GOLD_BRAND} is active`);
      void queryClient.invalidateQueries({ queryKey: ['membership'] });
      void queryClient.invalidateQueries({ queryKey: ['wallet'] });
      void queryClient.invalidateQueries({ queryKey: ['cart'] });
    },
    onError: (err: unknown) => {
      attemptKey.current = newAttemptKey();
      toast(err instanceof Error && err.message ? err.message : 'Could not join Gold', 'error');
    },
  });

  return (
    <Card className="space-y-3 p-5 ring-1 ring-amber-200" aria-label={`${plan.name} plan`}>
      <div className="flex items-center gap-2">
        <Crown className="h-5 w-5 text-amber-500" />
        <h2 className="flex-1 text-lg font-extrabold text-neutral-900">{plan.name}</h2>
        <span className="text-lg font-extrabold text-neutral-900">{plan.price > 0 ? rupees(plan.price) : 'Free'}</span>
      </div>
      {plan.description && <p className="text-sm text-neutral-500">{plan.description}</p>}

      <ul className="space-y-1.5">
        {[...planBenefitLines(plan), ...plan.features].map((line) => (
          <li key={line} className="flex items-center gap-2 text-sm text-neutral-800">
            <Check className="h-4 w-4 shrink-0 text-success" /> {line}
          </li>
        ))}
      </ul>

      {plan.rank_benefits.some((r) => r.extra_discount_percent > 0 || r.included) && (
        <div>
          <p className="mb-1 text-xs font-bold uppercase tracking-wide text-neutral-500">Discount by rank</p>
          <ul>
            {plan.rank_benefits.map((r) => (
              <li key={r.rank} className={cn('flex justify-between rounded-lg px-2 py-1.5 text-sm', r.is_yours && 'bg-amber-50')}>
                <span className="text-neutral-800">{r.rank_name}{r.is_yours ? ' (you)' : ''}</span>
                <span className="font-bold text-neutral-900">{r.included ? 'Free with rank' : `${r.total_discount_percent}% off`}</span>
              </li>
            ))}
          </ul>
        </div>
      )}

      {!plan.available_in_your_area && (
        <p className="flex items-center gap-2 text-sm text-neutral-500">
          <MapPin className="h-4 w-4" /> Not available at your current location yet.
        </p>
      )}

      {plan.included_with_your_rank ? (
        <p className="text-sm font-bold text-success">Included with your rank — nothing to pay.</p>
      ) : !plan.can_buy ? (
        <button type="button" disabled className="h-11 w-full rounded-xl bg-amber-300/60 text-sm font-extrabold text-ink-900">
          {plan.ineligible_reason ?? 'Not available'}
        </button>
      ) : shortBy > 0 ? (
        <>
          <p className="text-sm text-neutral-500">Paid from your wallet. Balance {rupees(walletBalance)} — add {rupees(shortBy)} more to join.</p>
          <Link to="/wallet" className="flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-amber-300 text-sm font-extrabold text-ink-900 hover:bg-amber-400">
            <WalletIcon className="h-4 w-4" /> Add money to wallet
          </Link>
        </>
      ) : (
        <>
          <p className="text-sm text-neutral-500">Paid from your wallet (balance {rupees(walletBalance)}).</p>
          <button
            type="button"
            disabled={purchase.isPending}
            onClick={() => purchase.mutate()}
            className="flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-amber-300 text-sm font-extrabold text-ink-900 hover:bg-amber-400 disabled:opacity-60"
          >
            {purchase.isPending && <Loader2 className="h-4 w-4 animate-spin" />}
            {isMember ? `Extend for ${rupees(plan.price)}` : plan.price > 0 ? `Join for ${rupees(plan.price)}` : 'Join for free'}
          </button>
        </>
      )}
    </Card>
  );
}
