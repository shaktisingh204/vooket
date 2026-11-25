import { Text, View, type StyleProp, type ViewStyle } from 'react-native';
import { CloudRain, CloudRainWind, ThermometerSun } from 'lucide-react-native';
import { useZoneWeather } from '@/shared/hooks/useZoneWeather';
import type { ZoneWeatherMode } from '@/shared/types/models';
import { bd, bg, fg, themedStyles } from '@/shared/theme/adapt';

const TONES: Record<Exclude<ZoneWeatherMode, 'normal'>, { bg: string; border: string; fg: string; icon: typeof CloudRain }> = {
  rain: { bg: '#eff6ff', border: '#bfdbfe', fg: '#1e3a8a', icon: CloudRain },
  heavy_rain: { bg: '#eef2ff', border: '#c7d2fe', fg: '#312e81', icon: CloudRainWind },
  extreme_heat: { bg: '#fff7ed', border: '#fed7aa', fg: '#9a3412', icon: ThermometerSun },
};

/**
 * "It's raining in your area — deliveries may take longer." Shown on the
 * homes while Admin has the customer's zone in a weather mode; renders
 * nothing in normal weather.
 */
export function WeatherBanner({ style }: { style?: StyleProp<ViewStyle> }) {
  const { data } = useZoneWeather();
  if (!data?.is_active || data.mode === 'normal' || !data.message) return null;

  const tone = TONES[data.mode] ?? TONES.rain;
  const Icon = tone.icon;
  const extra = data.eta_buffer_minutes > 0 ? `Up to ${data.eta_buffer_minutes} min extra.` : null;

  return (
    <View
      style={[styles.banner, { backgroundColor: bg(tone.bg), borderColor: bd(tone.border) }, style]}
      accessibilityRole="alert"
      testID="weather-banner"
    >
      <Icon size={22} color={fg(tone.fg)} />
      <View style={styles.copy}>
        <Text style={[styles.message, { color: fg(tone.fg) }]}>{data.message}</Text>
        {extra ? <Text style={[styles.extra, { color: fg(tone.fg) }]}>{extra}</Text> : null}
      </View>
    </View>
  );
}

const styles = themedStyles({
  banner: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    borderWidth: 1,
    borderRadius: 14,
    paddingHorizontal: 12,
    paddingVertical: 10,
  },
  copy: {
    flex: 1,
    minWidth: 0,
  },
  message: {
    fontSize: 13,
    fontWeight: '700',
    lineHeight: 18,
  },
  extra: {
    marginTop: 1,
    fontSize: 11,
    opacity: 0.8,
  },
});
