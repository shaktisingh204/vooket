import { useState } from 'react';
import { ActivityIndicator, Linking, Platform, Pressable, Share, StyleSheet, Text, TextInput, View } from 'react-native';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useRouter } from 'expo-router';
import { LinearGradient } from 'expo-linear-gradient';
import { Copy, Gift, MessageCircle, Share2, ShoppingBag, UserPlus, Wallet as WalletIcon } from 'lucide-react-native';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { useAuthStore } from '@/features/auth/store/authStore';
import { toast } from '@/shared/stores/toastStore';
import { ApiError } from '@/shared/services/client';
import { colors, shadows } from '@/shared/theme';
import { formatDate } from '@/shared/utils/utils';
import { referralApi, rupees, type ReferralFriendStatus, type ReferralOverview } from '../services/referralApi';
import { bg, bgStops, fg, themedStyles } from '@/shared/theme/adapt';

const HERO_GRADIENT = [colors.brand[600], colors.brand[800]] as const;

const FRIEND_STATUS_LABELS: Record<ReferralFriendStatus, string> = {
  pending: 'Pending',
  credited: 'Credited',
  expired: 'Expired',
  not_eligible: 'Not eligible',
};

const STATUS_TONES: Record<ReferralFriendStatus, { bg: string; fg: string }> = {
  pending: { bg: '#fff7e6', fg: colors.amber[700] },
  credited: { bg: colors.emerald[50], fg: colors.emerald[700] },
  expired: { bg: colors.ink[50], fg: colors.neutral[500] },
  not_eligible: { bg: colors.ink[50], fg: colors.neutral[500] },
};

const errorMessage = (error: unknown, fallback: string) => {
  if (error instanceof ApiError) {
    const first = error.errors ? Object.values(error.errors).flat()[0] : undefined;
    if (first) return first;
  }
  return error instanceof Error && error.message ? error.message : fallback;
};

/**
 * Refer & Earn (opened from the profile and the home banner): the customer's
 * code, WhatsApp / link sharing, how it works, and every friend they referred
 * with the reward's status. A new customer can also apply a friend's code here.
 */
export default function ReferEarnScreen() {
  const router = useRouter();
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const overview = useQuery({ queryKey: ['referral'], queryFn: () => referralApi.overview(), enabled: isAuthenticated });

  return (
    <Screen header={<AppHeader variant="dark" title="Refer & earn" />} contentStyle={styles.content}>
      {!isAuthenticated ? (
        <View style={styles.card}>
          <Text style={styles.title}>Log in to get your referral code</Text>
          <Text style={styles.muted}>Invite friends to Vooket and earn wallet cash when they order.</Text>
          <Pressable style={styles.primary} onPress={() => router.push({ pathname: '/auth/login', params: { redirect: '/refer' } } as never)}>
            <Text style={styles.primaryText}>Log in</Text>
          </Pressable>
        </View>
      ) : overview.isLoading ? (
        <ActivityIndicator style={{ marginTop: 40 }} color={fg(colors.brand[600])} />
      ) : overview.isError || !overview.data ? (
        <View style={styles.card}>
          <Text style={styles.title}>Could not load Refer & earn</Text>
          <Pressable style={styles.primary} onPress={() => void overview.refetch()}>
            <Text style={styles.primaryText}>Try again</Text>
          </Pressable>
        </View>
      ) : (
        <ReferBody data={overview.data} />
      )}
    </Screen>
  );
}

function ReferBody({ data }: { data: ReferralOverview }) {
  const { rule } = data;

  const shareWhatsApp = async () => {
    const text = encodeURIComponent(data.share_message);
    const app = `whatsapp://send?text=${text}`;
    try {
      if (Platform.OS !== 'web' && (await Linking.canOpenURL(app))) {
        await Linking.openURL(app);
        return;
      }
      await Linking.openURL(`https://wa.me/?text=${text}`);
    } catch {
      toast('Could not open WhatsApp.', 'error');
    }
  };

  const copyLink = async () => {
    // Web has a clipboard API; on the phone the share sheet offers "Copy".
    const clipboard = typeof navigator !== 'undefined' ? (navigator as Navigator & { clipboard?: Clipboard }).clipboard : undefined;
    if (Platform.OS === 'web' && clipboard?.writeText) {
      try {
        await clipboard.writeText(data.share_url);
        toast('Link copied');
        return;
      } catch {
        // fall through to the share sheet
      }
    }
    Share.share({ message: data.share_url, url: data.share_url }).catch(() => undefined);
  };

  const shareMore = () => {
    Share.share({ message: data.share_message, url: data.share_url }).catch(() => undefined);
  };

  return (
    <View style={styles.stack}>
      <LinearGradient colors={bgStops(HERO_GRADIENT)} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={styles.hero}>
        <View style={styles.heroIcon}><Gift size={22} color={fg('#fff')} /></View>
        <Text style={styles.heroTitle}>
          {rule.referrer_reward > 0 ? `Invite friends, earn ${rupees(rule.referrer_reward)} each` : 'Invite friends to Vooket'}
        </Text>
        <Text style={styles.heroSub}>
          {rule.referee_reward > 0
            ? `Your friend gets ${rupees(rule.referee_reward)} too, after their first order.`
            : 'Share Vooket with friends and family.'}
        </Text>

        <Text style={styles.codeLabel}>Your referral code</Text>
        <View style={styles.codeBox}>
          <Text style={styles.code} selectable accessibilityLabel={`Referral code ${data.referral_code}`}>{data.referral_code}</Text>
          <Pressable onPress={copyLink} hitSlop={8} accessibilityRole="button" accessibilityLabel="Copy link">
            <Copy size={18} color={fg(colors.brand[700])} />
          </Pressable>
        </View>
        {!data.is_active && <Text style={styles.heroNote}>Refer & earn is paused right now. Rewards for friends who already joined still count.</Text>}
      </LinearGradient>

      <View style={styles.shareRow}>
        <Pressable style={[styles.shareBtn, styles.whatsapp]} onPress={shareWhatsApp} accessibilityRole="button" accessibilityLabel="Share on WhatsApp">
          <MessageCircle size={18} color={fg('#fff')} />
          <Text style={styles.whatsappText}>WhatsApp</Text>
        </Pressable>
        <Pressable style={styles.shareBtn} onPress={copyLink} accessibilityRole="button">
          <Copy size={18} color={fg(colors.ink[900])} />
          <Text style={styles.shareText}>Copy link</Text>
        </Pressable>
        <Pressable style={styles.shareBtn} onPress={shareMore} accessibilityRole="button" accessibilityLabel="More ways to share">
          <Share2 size={18} color={fg(colors.ink[900])} />
          <Text style={styles.shareText}>More</Text>
        </Pressable>
      </View>

      <View style={styles.statsRow}>
        <Stat label="Earned" value={rupees(data.total_earned)} />
        <Stat label="Pending" value={rupees(data.pending_amount)} />
        <Stat label="Friends joined" value={String(data.total_referrals)} />
      </View>

      {data.referred_by && (
        <View style={styles.card}>
          <Text style={styles.title}>You joined with {data.referred_by.name}&apos;s code</Text>
          <Text style={styles.muted}>
            {data.referred_by.status === 'credited'
              ? `${rupees(data.referred_by.reward)} was added to your wallet.`
              : data.referred_by.status === 'pending'
                ? `Complete your first order of ${rupees(rule.min_order_amount)} or more${data.referred_by.expires_at ? ` by ${formatDate(data.referred_by.expires_at)}` : ''} to get ${rupees(data.referred_by.reward)}.`
                : 'This welcome reward is no longer available.'}
          </Text>
        </View>
      )}

      {data.can_apply_code && <ApplyCodeCard />}

      <View style={styles.card}>
        <Text style={styles.sectionTitle}>How it works</Text>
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
        <Text style={[styles.muted, { marginTop: 6 }]}>
          One reward per friend. Rewards are not given for your own accounts or the same phone.
          {rule.max_rewards_per_referrer != null ? ` You can earn for up to ${rule.max_rewards_per_referrer} friends.` : ''}
          {rule.max_earnings_per_referrer != null ? ` Earnings are capped at ${rupees(rule.max_earnings_per_referrer)}.` : ''}
        </Text>
        {data.cap_reached && <Text style={styles.capNote}>You have reached the referral reward limit. Friends still get their reward.</Text>}
      </View>

      <View style={styles.card}>
        <Text style={styles.sectionTitle}>Your rewards</Text>
        {data.referrals.length === 0 ? (
          <Text style={styles.muted}>No friends yet. Share your code to start earning.</Text>
        ) : (
          data.referrals.map((r) => (
            <View key={r.id} style={styles.friendRow} testID={`referral-${r.id}`}>
              <View style={styles.avatar}><Text style={styles.avatarText}>{r.friend_name.slice(0, 1).toUpperCase()}</Text></View>
              <View style={{ flex: 1, minWidth: 0 }}>
                <Text style={styles.friendName} numberOfLines={1}>{r.friend_name}</Text>
                <Text style={styles.muted}>
                  {r.status === 'credited' && r.rewarded_at
                    ? `Credited ${formatDate(r.rewarded_at)}`
                    : r.status === 'pending' && r.expires_at
                      ? `Joined${r.joined_at ? ` ${formatDate(r.joined_at)}` : ''} · first order by ${formatDate(r.expires_at)}`
                      : r.joined_at
                        ? `Joined ${formatDate(r.joined_at)}`
                        : ''}
                </Text>
              </View>
              <View style={{ alignItems: 'flex-end', gap: 4 }}>
                <Text style={styles.friendAmount}>{r.capped && r.reward === 0 ? '—' : rupees(r.reward)}</Text>
                <Text style={[styles.pill, { backgroundColor: bg(STATUS_TONES[r.status].bg), color: fg(STATUS_TONES[r.status].fg) }]}>
                  {FRIEND_STATUS_LABELS[r.status]}
                </Text>
              </View>
            </View>
          ))
        )}
      </View>
    </View>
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
    <View style={styles.card}>
      <Text style={styles.title}>Have a friend&apos;s code?</Text>
      <Text style={styles.muted}>Apply it before your first order to get your welcome reward.</Text>
      <View style={styles.applyRow}>
        <TextInput
          value={code}
          onChangeText={(v) => setCode(v.toUpperCase())}
          placeholder="Enter referral code"
          placeholderTextColor={fg(colors.neutral[400])}
          autoCapitalize="characters"
          autoCorrect={false}
          maxLength={20}
          style={styles.input}
          accessibilityLabel="Friend's referral code"
        />
        <Pressable
          style={[styles.applyBtn, (!code.trim() || apply.isPending) && styles.disabled]}
          disabled={!code.trim() || apply.isPending}
          onPress={() => apply.mutate()}
          accessibilityRole="button"
        >
          {apply.isPending ? <ActivityIndicator color={fg('#fff')} size="small" /> : <Text style={styles.applyText}>Apply</Text>}
        </Pressable>
      </View>
    </View>
  );
}

function Stat({ label, value }: { label: string; value: string }) {
  return (
    <View style={styles.stat}>
      <Text style={styles.statValue}>{value}</Text>
      <Text style={styles.statLabel}>{label}</Text>
    </View>
  );
}

function Step({ icon: Icon, n, title, body }: { icon: typeof Gift; n: number; title: string; body: string }) {
  return (
    <View style={styles.step}>
      <View style={styles.stepIcon}>
        <Icon size={16} color={fg(colors.brand[700])} />
      </View>
      <View style={{ flex: 1 }}>
        <Text style={styles.stepTitle}>{n}. {title}</Text>
        <Text style={styles.muted}>{body}</Text>
      </View>
    </View>
  );
}

const styles = themedStyles({
  content: { paddingHorizontal: 16, paddingBottom: 32 },
  stack: { gap: 14, paddingTop: 12 },
  hero: { borderRadius: 20, padding: 18, gap: 6 },
  heroIcon: { width: 40, height: 40, borderRadius: 20, backgroundColor: 'rgba(255,255,255,0.18)', alignItems: 'center', justifyContent: 'center', marginBottom: 4 },
  heroTitle: { color: '#fff', fontSize: 20, fontWeight: '800' },
  heroSub: { color: 'rgba(255,255,255,0.88)', fontSize: 13.5 },
  heroNote: { color: 'rgba(255,255,255,0.8)', fontSize: 12, marginTop: 6 },
  codeLabel: { color: 'rgba(255,255,255,0.8)', fontSize: 11, fontWeight: '700', textTransform: 'uppercase', letterSpacing: 0.6, marginTop: 10 },
  codeBox: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    backgroundColor: '#fff',
    borderRadius: 14,
    borderWidth: 1.5,
    borderStyle: 'dashed',
    borderColor: colors.brand[300],
    paddingHorizontal: 16,
    paddingVertical: 12,
  },
  code: { fontSize: 22, fontWeight: '900', letterSpacing: 3, color: colors.brand[800] },
  shareRow: { flexDirection: 'row', gap: 8 },
  shareBtn: {
    flex: 1,
    height: 46,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    backgroundColor: '#fff',
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 6,
  },
  shareText: { fontSize: 13.5, fontWeight: '700', color: colors.ink[900] },
  whatsapp: { backgroundColor: '#1f9d55', borderColor: '#1f9d55' },
  whatsappText: { fontSize: 13.5, fontWeight: '800', color: '#fff' },
  statsRow: { flexDirection: 'row', gap: 8 },
  stat: { flex: 1, backgroundColor: '#fff', borderRadius: 14, paddingVertical: 12, alignItems: 'center', ...shadows.card },
  statValue: { fontSize: 17, fontWeight: '800', color: colors.ink[900] },
  statLabel: { fontSize: 11.5, color: colors.neutral[500], marginTop: 2 },
  card: { backgroundColor: '#fff', borderRadius: 16, padding: 16, gap: 6, ...shadows.card },
  title: { fontSize: 15.5, fontWeight: '700', color: colors.ink[900] },
  sectionTitle: { fontSize: 16, fontWeight: '800', color: colors.ink[900], marginBottom: 4 },
  muted: { fontSize: 12.5, color: colors.neutral[500] },
  capNote: { fontSize: 12.5, color: colors.amber[700], fontWeight: '600', marginTop: 4 },
  step: { flexDirection: 'row', gap: 12, paddingVertical: 6 },
  stepIcon: { width: 32, height: 32, borderRadius: 16, backgroundColor: colors.brand[50], alignItems: 'center', justifyContent: 'center' },
  stepTitle: { fontSize: 14, fontWeight: '700', color: colors.ink[900] },
  friendRow: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 10, borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: colors.neutral[100] },
  avatar: { width: 36, height: 36, borderRadius: 18, backgroundColor: colors.brand[50], alignItems: 'center', justifyContent: 'center' },
  avatarText: { fontSize: 15, fontWeight: '800', color: colors.brand[700] },
  friendName: { fontSize: 14, fontWeight: '700', color: colors.ink[900] },
  friendAmount: { fontSize: 14, fontWeight: '800', color: colors.ink[900] },
  pill: { fontSize: 11, fontWeight: '800', paddingHorizontal: 8, paddingVertical: 3, borderRadius: 999, overflow: 'hidden' },
  applyRow: { flexDirection: 'row', gap: 8, marginTop: 6 },
  input: {
    flex: 1,
    height: 46,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    paddingHorizontal: 14,
    fontSize: 15,
    fontWeight: '700',
    letterSpacing: 1,
    color: colors.ink[900],
  },
  applyBtn: { height: 46, paddingHorizontal: 18, borderRadius: 12, backgroundColor: colors.ink[900], alignItems: 'center', justifyContent: 'center' },
  applyText: { fontSize: 14.5, fontWeight: '800', color: '#fff' },
  primary: { marginTop: 8, height: 46, borderRadius: 12, backgroundColor: colors.ink[900], alignItems: 'center', justifyContent: 'center' },
  primaryText: { fontSize: 15, fontWeight: '800', color: '#fff' },
  disabled: { opacity: 0.55 },
});
