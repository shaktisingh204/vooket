import { Pressable, Text, View } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { useRouter } from 'expo-router';
import { Crown } from 'lucide-react-native';
import { colors } from '@/shared/theme';
import { membershipApi } from '../services/membershipApi';
import { fg, themedStyles } from '@/shared/theme/adapt';

/**
 * Home strip: "FREE delivery with Gold above ₹49 at your location. Know more »".
 * Renders nothing unless a Gold plan with free delivery runs in the zone at
 * the delivery location.
 */
export function GoldStrip({ latitude, longitude }: { latitude?: number | null; longitude?: number | null }) {
  const router = useRouter();
  const strip = useQuery({
    queryKey: ['gold-strip', latitude ?? null, longitude ?? null],
    queryFn: () => membershipApi.strip({ latitude, longitude }),
    staleTime: 5 * 60_000,
  });

  if (!strip.data) return null;

  return (
    <Pressable
      accessibilityRole="link"
      accessibilityLabel={`${strip.data.text} Know more`}
      onPress={() => router.push('/membership' as never)}
      style={styles.strip}
    >
      <View style={styles.icon}>
        <Crown size={14} color={fg(colors.zGold)} />
      </View>
      <Text style={styles.text} numberOfLines={2}>
        {strip.data.text} <Text style={styles.more}>Know more »</Text>
      </Text>
    </Pressable>
  );
}

const styles = themedStyles({
  strip: {
    marginHorizontal: 16,
    marginTop: 8,
    paddingVertical: 10,
    paddingHorizontal: 12,
    borderRadius: 12,
    backgroundColor: colors.zGoldSoft,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
  },
  icon: {
    width: 26,
    height: 26,
    borderRadius: 13,
    backgroundColor: '#1c1f24',
    alignItems: 'center',
    justifyContent: 'center',
  },
  text: { flex: 1, fontSize: 12.5, fontWeight: '600', color: '#5c4314' },
  more: { fontWeight: '800', color: '#1c1f24' },
});
