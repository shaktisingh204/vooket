import { Pressable, Text, View } from 'react-native';
import { useRouter } from 'expo-router';
import { ChevronRight, Crown } from 'lucide-react-native';
import { colors } from '@/shared/theme';
import { GOLD_BRAND } from '../services/membershipApi';
import { fg, themedStyles } from '@/shared/theme/adapt';

/** Profile card (black and gold) that opens the Membership screen. */
export function GoldJoinCard({ label }: { label?: string }) {
  const router = useRouter();
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label ?? `Join ${GOLD_BRAND}`}
      onPress={() => router.push('/membership' as never)}
      style={styles.card}
    >
      <View style={styles.icon}>
        <Crown size={18} color={fg(colors.zGold)} />
      </View>
      <Text style={styles.text} numberOfLines={1}>{label ?? `Join ${GOLD_BRAND}`}</Text>
      <ChevronRight size={18} color={fg(colors.zGold)} />
    </Pressable>
  );
}

const styles = themedStyles({
  card: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    paddingVertical: 14,
    paddingHorizontal: 16,
    borderRadius: 16,
    backgroundColor: '#1c1f24',
    marginTop: 12,
  },
  icon: {
    width: 32,
    height: 32,
    borderRadius: 16,
    backgroundColor: 'rgba(205,154,80,0.15)',
    alignItems: 'center',
    justifyContent: 'center',
  },
  text: { flex: 1, fontSize: 15, fontWeight: '700', color: '#f2c66d' },
});
