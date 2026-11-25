import { Pressable, Text, View, type StyleProp, type ViewStyle } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { useRouter } from 'expo-router';
import { ChevronRight, Gift } from 'lucide-react-native';
import { useAuthStore } from '@/features/auth/store/authStore';
import { colors } from '@/shared/theme';
import { referralApi, rupees } from '../services/referralApi';
import { fg, themedStyles } from '@/shared/theme/adapt';

/**
 * "Refer & earn" banner for the profile and home screens; opens /refer. Shows
 * the live reward amount once the overview has loaded (shared query cache
 * with the Refer & earn screen) and hides itself while the programme is off.
 */
export function ReferEarnBanner({ compact = false, hideForGuests = false, style }: { compact?: boolean; hideForGuests?: boolean; style?: StyleProp<ViewStyle> }) {
  const router = useRouter();
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const overview = useQuery({
    queryKey: ['referral'],
    queryFn: () => referralApi.overview(),
    enabled: isAuthenticated,
    staleTime: 5 * 60_000,
  });

  if ((hideForGuests && !isAuthenticated) || (overview.data && !overview.data.is_active)) return null;

  const reward = overview.data?.rule.referrer_reward ?? 0;
  const title = reward > 0 ? `Refer & earn ${rupees(reward)}` : 'Refer & earn';
  const subtitle = overview.data && overview.data.rule.referee_reward > 0
    ? `Your friend gets ${rupees(overview.data.rule.referee_reward)} on their first order`
    : 'Invite friends to Vooket and earn wallet cash';

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={title}
      testID="refer-earn-banner"
      onPress={() => router.push((isAuthenticated ? '/refer' : { pathname: '/auth/login', params: { redirect: '/refer' } }) as never)}
      style={[styles.card, compact && styles.compact, style]}
    >
      <View style={styles.icon}>
        <Gift size={18} color={fg(colors.brand[700])} />
      </View>
      <View style={{ flex: 1, minWidth: 0 }}>
        <Text style={styles.title} numberOfLines={1}>{title}</Text>
        {!compact && <Text style={styles.subtitle} numberOfLines={1}>{subtitle}</Text>}
      </View>
      <ChevronRight size={18} color={fg(colors.brand[700])} />
    </Pressable>
  );
}

const styles = themedStyles({
  card: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    paddingVertical: 12,
    paddingHorizontal: 14,
    borderRadius: 16,
    backgroundColor: colors.brand[50],
    borderWidth: 1,
    borderColor: colors.brand[100],
    marginTop: 12,
  },
  compact: { paddingVertical: 10 },
  icon: {
    width: 34,
    height: 34,
    borderRadius: 17,
    backgroundColor: '#fff',
    alignItems: 'center',
    justifyContent: 'center',
  },
  title: { fontSize: 15, fontWeight: '800', color: colors.brand[900] },
  subtitle: { fontSize: 12, color: colors.brand[800], marginTop: 1 },
});
