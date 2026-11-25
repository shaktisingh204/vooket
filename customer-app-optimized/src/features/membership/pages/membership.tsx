import { useRef } from 'react';
import { ActivityIndicator, Pressable, Text, View } from 'react-native';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useRouter } from 'expo-router';
import * as Crypto from 'expo-crypto';
import * as Haptics from 'expo-haptics';
import { Check, Crown, Lock, MapPin, Wallet as WalletIcon } from 'lucide-react-native';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { useAppStore } from '@/shared/stores/appStore';
import { useAuthStore } from '@/features/auth/store/authStore';
import { toast } from '@/shared/stores/toastStore';
import { colors, shadows } from '@/shared/theme';
import { describeRankPerks } from '@/shared/utils/rankDiscount';
import {
  GOLD_BRAND,
  membershipApi,
  planBenefitLines,
  rupees,
  type GoldPlan,
  type MembershipOverview,
  type RankChartRow,
} from '../services/membershipApi';
import { bg, fg, themedStyles } from '@/shared/theme/adapt';

const DARK = '#1c1f24';
const GOLD_TEXT = '#f2c66d';

/**
 * Membership screen (opened from the profile "Join Vooket Gold" card and the
 * home Gold strip): the customer's rank and progress, the rank chart with
 * every rank's requirements and benefits, and the Gold plan(s) to join.
 */
export default function MembershipScreen() {
  const router = useRouter();
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const location = useAppStore((s) => s.location);
  const point = { latitude: location?.latitude ?? null, longitude: location?.longitude ?? null };

  const overview = useQuery({
    queryKey: ['membership', point.latitude, point.longitude],
    queryFn: () => membershipApi.overview(point),
    enabled: isAuthenticated,
  });

  return (
    <Screen header={<AppHeader variant="dark" title={GOLD_BRAND} />} contentStyle={styles.content}>
      {!isAuthenticated ? (
        <View style={styles.card}>
          <Text style={styles.title}>Log in to see your rank and join {GOLD_BRAND}</Text>
          <Pressable style={styles.primary} onPress={() => router.push('/auth/login' as never)}>
            <Text style={styles.primaryText}>Log in</Text>
          </Pressable>
        </View>
      ) : overview.isLoading ? (
        <ActivityIndicator style={{ marginTop: 40 }} color={fg(colors.zGold)} />
      ) : overview.isError || !overview.data ? (
        <View style={styles.card}>
          <Text style={styles.title}>Could not load your membership</Text>
          <Pressable style={styles.primary} onPress={() => void overview.refetch()}>
            <Text style={styles.primaryText}>Try again</Text>
          </Pressable>
        </View>
      ) : (
        <MembershipBody data={overview.data} />
      )}
    </Screen>
  );
}

function MembershipBody({ data }: { data: MembershipOverview }) {
  const { rank, membership, benefit } = data;
  const progress = rank.progress_percent ?? 100;

  return (
    <View style={styles.stack}>
      {/* Status hero */}
      <View style={styles.hero}>
        <View style={styles.heroIcon}><Crown size={22} color={fg(colors.zGold)} /></View>
        {membership ? (
          <>
            <Text style={styles.heroTitle}>You are a {GOLD_BRAND} member</Text>
            <Text style={styles.heroSub}>
              {membership.plan_name} · {membership.days_left} {membership.days_left === 1 ? 'day' : 'days'} left
              {membership.orders_left != null ? ` · ${membership.orders_left} of ${membership.order_limit} orders left` : ''}
            </Text>
          </>
        ) : benefit?.source === 'rank' ? (
          <>
            <Text style={styles.heroTitle}>{GOLD_BRAND} is included with your rank</Text>
            <Text style={styles.heroSub}>Your {rank.name} rank gives you {benefit.plan_name} benefits for free.</Text>
          </>
        ) : (
          <>
            <Text style={styles.heroTitle}>Join {GOLD_BRAND}</Text>
            <Text style={styles.heroSub}>Free delivery and extra savings on every order.</Text>
          </>
        )}
        {data.upcoming.length > 0 && (
          <Text style={styles.heroNote}>Next plan starts when this one ends ({data.upcoming.length} queued).</Text>
        )}
      </View>

      {/* Your rank + progress */}
      <View style={styles.card}>
        <Text style={styles.label}>Your rank</Text>
        <Text style={styles.rankName}>{rank.name ?? 'Unranked'}</Text>
        <Text style={styles.muted}>
          {rank.stats.completed_count} completed orders and rides · {rupees(rank.stats.spend)} spent
        </Text>
        {rank.next ? (
          <>
            <View style={styles.progressTrack} accessibilityRole="progressbar" accessibilityValue={{ min: 0, max: 100, now: progress }}>
              <View style={[styles.progressFill, { width: `${Math.max(4, progress)}%` }]} />
            </View>
            <Text style={styles.muted}>
              {progress}% to {rank.next.name}: {rank.next.remaining_completed} more {rank.next.remaining_completed === 1 ? 'order' : 'orders'}
              {rank.next.remaining_spend > 0 ? ` and ${rupees(rank.next.remaining_spend)} more spend` : ''}
            </Text>
          </>
        ) : (
          <Text style={[styles.muted, { marginTop: 6 }]}>You are at the top rank.</Text>
        )}
      </View>

      {/* Rank chart */}
      <View style={styles.card}>
        <Text style={styles.sectionTitle}>Rank chart</Text>
        {data.rank_chart.map((row) => (
          <RankRow key={row.slug} row={row} plans={data.plans} />
        ))}
      </View>

      {/* Plans */}
      {data.plans.length === 0 ? (
        <View style={styles.card}>
          <Text style={styles.muted}>{GOLD_BRAND} plans are not available right now.</Text>
        </View>
      ) : (
        data.plans.map((plan) => <PlanCard key={plan.id} plan={plan} walletBalance={data.wallet_balance} isMember={membership !== null} />)
      )}
    </View>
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
    .filter(Boolean);

  return (
    <View style={[styles.rankRow, row.is_current && styles.rankRowCurrent]} accessibilityLabel={`${row.name}${row.is_current ? ', your rank' : ''}`}>
      <View style={[styles.rankDot, { backgroundColor: bg(row.color ?? (row.is_reached ? colors.zGold : '#d4d4d4')) }]}>
        {row.is_reached ? <Check size={12} color={fg('#fff')} /> : <Lock size={11} color={fg('#fff')} />}
      </View>
      <View style={{ flex: 1, minWidth: 0 }}>
        <View style={styles.rankHead}>
          <Text style={styles.rankRowName}>{row.name}</Text>
          {row.is_current && <Text style={styles.youBadge}>YOU</Text>}
        </View>
        <Text style={styles.muted}>
          {row.min_completed === 0 && row.min_spend === 0
            ? 'Everyone starts here'
            : `${row.min_completed} completed orders · ${rupees(row.min_spend)} spent`}
        </Text>
        {describeRankPerks(row.perks).map((perk) => (
          <Text key={perk} style={styles.perk}>✓ {perk}</Text>
        ))}
        {row.benefits.map((b) => (
          <Text key={b} style={styles.benefit}>• {b}</Text>
        ))}
        {goldNotes.map((n) => (
          <Text key={n as string} style={styles.goldNote}>★ {n}</Text>
        ))}
      </View>
    </View>
  );
}

function PlanCard({ plan, walletBalance, isMember }: { plan: GoldPlan; walletBalance: number; isMember: boolean }) {
  const router = useRouter();
  const queryClient = useQueryClient();
  const attemptKey = useRef(`gold:${Crypto.randomUUID()}`);
  const shortBy = Math.max(0, plan.price - walletBalance);

  const purchase = useMutation({
    mutationFn: () => membershipApi.purchase(plan.id, attemptKey.current),
    onSuccess: () => {
      attemptKey.current = `gold:${Crypto.randomUUID()}`;
      void Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => undefined);
      toast(`${GOLD_BRAND} is active`);
      void queryClient.invalidateQueries({ queryKey: ['membership'] });
      void queryClient.invalidateQueries({ queryKey: ['wallet'] });
      void queryClient.invalidateQueries({ queryKey: ['cart'] });
    },
    onError: (err: unknown) => {
      attemptKey.current = `gold:${Crypto.randomUUID()}`;
      toast(err instanceof Error && err.message ? err.message : 'Could not join Gold', 'error');
    },
  });

  return (
    <View style={[styles.card, styles.planCard]} accessibilityLabel={`${plan.name} plan`}>
      <View style={styles.planHead}>
        <Crown size={18} color={fg(colors.zGold)} />
        <Text style={styles.planName}>{plan.name}</Text>
        <Text style={styles.planPrice}>{plan.price > 0 ? rupees(plan.price) : 'Free'}</Text>
      </View>
      {plan.description ? <Text style={styles.muted}>{plan.description}</Text> : null}

      {[...planBenefitLines(plan), ...plan.features].map((line) => (
        <View key={line} style={styles.featureRow}>
          <Check size={14} color={fg(colors.success)} />
          <Text style={styles.featureText}>{line}</Text>
        </View>
      ))}

      {plan.rank_benefits.some((r) => r.extra_discount_percent > 0 || r.included) && (
        <View style={styles.rankTable}>
          <Text style={styles.label}>Discount by rank</Text>
          {plan.rank_benefits.map((r) => (
            <View key={r.rank} style={[styles.rankTableRow, r.is_yours && styles.rankTableYours]}>
              <Text style={styles.rankTableName}>{r.rank_name}{r.is_yours ? ' (you)' : ''}</Text>
              <Text style={styles.rankTableValue}>{r.included ? 'Free with rank' : `${r.total_discount_percent}% off`}</Text>
            </View>
          ))}
        </View>
      )}

      {!plan.available_in_your_area && (
        <View style={styles.featureRow}>
          <MapPin size={14} color={fg(colors.neutral[500])} />
          <Text style={styles.muted}>Not available at your current location yet.</Text>
        </View>
      )}

      {plan.included_with_your_rank ? (
        <Text style={styles.included}>Included with your rank — nothing to pay.</Text>
      ) : !plan.can_buy ? (
        <View style={[styles.primary, styles.disabled]}>
          <Text style={styles.primaryText}>{plan.ineligible_reason ?? 'Not available'}</Text>
        </View>
      ) : shortBy > 0 ? (
        <>
          <Text style={styles.muted}>
            Paid from your wallet. Balance {rupees(walletBalance)} — add {rupees(shortBy)} more to join.
          </Text>
          <Pressable style={styles.primary} onPress={() => router.push('/wallet' as never)} accessibilityRole="button">
            <WalletIcon size={16} color={fg(DARK)} />
            <Text style={styles.primaryText}>Add money to wallet</Text>
          </Pressable>
        </>
      ) : (
        <>
          <Text style={styles.muted}>Paid from your wallet (balance {rupees(walletBalance)}).</Text>
          <Pressable
            style={[styles.primary, purchase.isPending && styles.disabled]}
            disabled={purchase.isPending}
            onPress={() => purchase.mutate()}
            accessibilityRole="button"
          >
            {purchase.isPending ? <ActivityIndicator color={fg(DARK)} /> : null}
            <Text style={styles.primaryText}>
              {isMember ? `Extend for ${rupees(plan.price)}` : plan.price > 0 ? `Join for ${rupees(plan.price)}` : 'Join for free'}
            </Text>
          </Pressable>
        </>
      )}
    </View>
  );
}

const styles = themedStyles({
  content: { paddingHorizontal: 16, paddingBottom: 32 },
  stack: { gap: 14, paddingTop: 12 },
  hero: { backgroundColor: DARK, borderRadius: 18, padding: 18, gap: 6 },
  heroIcon: { width: 40, height: 40, borderRadius: 20, backgroundColor: 'rgba(205,154,80,0.15)', alignItems: 'center', justifyContent: 'center', marginBottom: 4 },
  heroTitle: { color: GOLD_TEXT, fontSize: 18, fontWeight: '800' },
  heroSub: { color: '#e5e5e5', fontSize: 13 },
  heroNote: { color: '#a3a3a3', fontSize: 12 },
  card: { backgroundColor: '#fff', borderRadius: 16, padding: 16, gap: 6, ...shadows.card },
  planCard: { borderWidth: 1, borderColor: colors.zGoldSoft },
  title: { fontSize: 16, fontWeight: '700', color: colors.zDark },
  label: { fontSize: 12, fontWeight: '700', color: colors.neutral[500], textTransform: 'uppercase', letterSpacing: 0.5 },
  rankName: { fontSize: 22, fontWeight: '800', color: colors.zDark },
  muted: { fontSize: 12.5, color: colors.neutral[500] },
  progressTrack: { height: 8, borderRadius: 4, backgroundColor: '#f1f1f1', overflow: 'hidden', marginTop: 8 },
  progressFill: { height: 8, borderRadius: 4, backgroundColor: colors.zGold },
  sectionTitle: { fontSize: 16, fontWeight: '800', color: colors.zDark, marginBottom: 4 },
  rankRow: { flexDirection: 'row', gap: 12, paddingVertical: 10, paddingHorizontal: 8, borderRadius: 12 },
  rankRowCurrent: { backgroundColor: colors.zGoldSoft },
  rankDot: { width: 22, height: 22, borderRadius: 11, alignItems: 'center', justifyContent: 'center', marginTop: 2 },
  rankHead: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  rankRowName: { fontSize: 15, fontWeight: '700', color: colors.zDark },
  youBadge: { fontSize: 10, fontWeight: '800', color: '#fff', backgroundColor: DARK, paddingHorizontal: 6, paddingVertical: 2, borderRadius: 6, overflow: 'hidden' },
  benefit: { fontSize: 12.5, color: colors.neutral[700] },
  perk: { fontSize: 12.5, color: colors.success, fontWeight: '600' },
  goldNote: { fontSize: 12.5, color: '#9a6b1f', fontWeight: '600' },
  planHead: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  planName: { flex: 1, fontSize: 17, fontWeight: '800', color: colors.zDark },
  planPrice: { fontSize: 17, fontWeight: '800', color: colors.zDark },
  featureRow: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  featureText: { flex: 1, fontSize: 13.5, color: colors.zDark },
  rankTable: { marginTop: 6, gap: 4 },
  rankTableRow: { flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 6, paddingHorizontal: 8, borderRadius: 8 },
  rankTableYours: { backgroundColor: colors.zGoldSoft },
  rankTableName: { fontSize: 13, color: colors.zDark },
  rankTableValue: { fontSize: 13, fontWeight: '700', color: colors.zDark },
  included: { fontSize: 13.5, fontWeight: '700', color: colors.success, marginTop: 6 },
  primary: { marginTop: 8, height: 46, borderRadius: 12, backgroundColor: GOLD_TEXT, flexDirection: 'row', gap: 8, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 12 },
  primaryText: { fontSize: 15, fontWeight: '800', color: DARK, textAlign: 'center' },
  disabled: { opacity: 0.55 },
});
