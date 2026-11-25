/**
 * Personalised ride suggestions for the rides screen (§7.1): trips the
 * customer usually takes around now, frequent destinations and the way back
 * from their last ride, learnt from their own ride history. Tapping one
 * prefills the destination. Renders nothing for guests, new riders, or when
 * the endpoint is switched off.
 */
import { Pressable, Text, View } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { Clock, CornerUpLeft, History, Sparkles } from 'lucide-react-native';
import { useAuthStore } from '@/features/auth/store/authStore';
import { colors } from '@/shared/theme';
import { aiApi, type AiRideSuggestion } from '../api';
import { useAiAvailable } from './AiSurfaces';
import { fg, themedStyles } from '@/shared/theme/adapt';

export function AiRideSuggestions({
  pickup,
  onPick,
}: {
  pickup: { latitude: number; longitude: number } | null;
  onPick: (destination: { latitude: number; longitude: number; label: string }, suggestion: AiRideSuggestion) => void;
}) {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const available = useAiAvailable('rideSuggestions');
  // Rounded so small GPS jitter does not refetch.
  const lat = pickup ? Math.round(pickup.latitude * 1000) / 1000 : null;
  const lng = pickup ? Math.round(pickup.longitude * 1000) / 1000 : null;
  const query = useQuery({
    queryKey: ['ai', 'ride-suggestions', lat, lng],
    queryFn: () => aiApi.rideSuggestions(lat !== null && lng !== null ? { latitude: lat, longitude: lng } : null),
    enabled: isAuthenticated && available,
    staleTime: 5 * 60 * 1000,
    retry: false,
    refetchOnWindowFocus: false,
  });

  const suggestions = (query.data ?? []).slice(0, 4);
  if (suggestions.length === 0) return null;

  return (
    <View style={styles.block}>
      <View style={styles.head}>
        <Sparkles size={13} color={fg(colors.brand[600])} />
        <Text style={styles.label}>Suggested for you</Text>
      </View>
      <View style={styles.card}>
        {suggestions.map((s, idx) => {
          const Icon = s.type === 'return_trip' ? CornerUpLeft : s.type === 'usual_time' ? Clock : History;
          return (
            <Pressable
              key={s.key}
              onPress={() => onPick({ latitude: s.latitude, longitude: s.longitude, label: s.label }, s)}
              style={[styles.row, idx > 0 && styles.rowBorder]}
              accessibilityRole="button"
              accessibilityLabel={`Ride to ${s.label}. ${s.reason}`}
            >
              <View style={[styles.icon, s.type === 'usual_time' || s.type === 'return_trip' ? styles.iconHot : null]}>
                <Icon
                  size={16}
                  color={fg(s.type === 'usual_time' || s.type === 'return_trip' ? colors.brand[700] : colors.neutral[500])}
                />
              </View>
              <View style={styles.text}>
                <Text style={styles.title} numberOfLines={1}>
                  {s.label}
                </Text>
                <Text style={styles.reason} numberOfLines={1}>
                  {s.reason}
                  {s.address && s.address !== s.label ? ` · ${s.address}` : ''}
                </Text>
              </View>
            </Pressable>
          );
        })}
      </View>
    </View>
  );
}

const styles = themedStyles({
  block: { gap: 8 },
  head: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  label: {
    fontFamily: 'Outfit_700Bold',
    fontSize: 11,
    letterSpacing: 0.6,
    textTransform: 'uppercase',
    color: colors.neutral[500],
  },
  card: {
    borderRadius: 16,
    borderWidth: 1,
    borderColor: colors.brand[100],
    backgroundColor: '#fff',
    overflow: 'hidden',
  },
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 14, paddingVertical: 12 },
  rowBorder: { borderTopWidth: 1, borderTopColor: colors.neutral[100] },
  icon: {
    width: 32,
    height: 32,
    borderRadius: 16,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.neutral[100],
  },
  iconHot: { backgroundColor: colors.brand[50] },
  text: { flex: 1, minWidth: 0, gap: 2 },
  title: { fontFamily: 'Outfit_700Bold', fontSize: 14, color: colors.ink[900] },
  reason: { fontFamily: 'Outfit_400Regular', fontSize: 12, color: colors.neutral[500] },
});
