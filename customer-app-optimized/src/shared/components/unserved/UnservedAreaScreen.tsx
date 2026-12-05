import { useState } from 'react';
import { ActivityIndicator, Image, Pressable, Text, View } from 'react-native';
import { LinearGradient } from 'expo-linear-gradient';
import { CheckCircle2, Landmark, MapPin, Megaphone, Vote } from 'lucide-react-native';
import { useBranding } from '@/shared/hooks/useBranding';
import { imageUrl } from '@/shared/utils/images';
import { voteDigits, type AreaVoteService, type ZonePoint } from '@/shared/repositories/serviceAreas';
import { OdishaSkyline } from './OdishaSkyline';
import { ServedZonesMap } from './ServedZonesMap';
import { UNSERVED_COLORS as C } from './palette';
import { useAreaVote } from './useAreaVote';
import { bg, bgStops, fg, themedStyles } from '@/shared/theme/adapt';

interface UnservedAreaScreenProps {
  /** The customer's location (delivery address, or ride pickup). */
  location: ZonePoint | null;
  /** The service the customer was looking for; recorded with the vote. */
  service: AreaVoteService;
  onChangeLocation: () => void;
}

/**
 * The Vooket-branded "we're not in your area yet" screen, shown when the
 * customer's location is outside every service zone: brand header, a map of
 * the served areas with the customer's pin, and a vote to bring Vooket here.
 */
export function UnservedAreaScreen({ location, service, onChangeLocation }: UnservedAreaScreenProps) {
  const { name, logo } = useBranding();
  const brand = name || 'Vooket';
  const [logoFailed, setLogoFailed] = useState(false);
  const logoUri = logo ? imageUrl(logo) : '';
  const showLogo = Boolean(logoUri) && !logoFailed;
  const { summary, zones, vote, voting, voteError, hasVoted } = useAreaVote(location, service);
  const [later, setLater] = useState(false);
  const areaLabel = summary?.area.label ?? 'your area';
  const digits = voteDigits(summary?.votes ?? 0);

  return (
    <View style={styles.root} testID="unserved-area-screen">
      <LinearGradient colors={bgStops([C.pinkSoft, C.pinkWash, '#ffffff'])} style={styles.hero}>
        <View style={styles.heroArt}>
          <OdishaSkyline width={260} height={66} opacity={0.4} />
        </View>
        <View style={styles.brandRow}>
          {showLogo ? (
            <Image
              source={{ uri: logoUri }}
              style={styles.logo}
              resizeMode="contain"
              accessibilityLabel={`${brand} logo`}
              testID="unserved-brand-logo"
              onError={() => setLogoFailed(true)}
            />
          ) : null}
          <Text style={styles.wordmark} accessibilityRole="header">
            {brand}
          </Text>
        </View>
        <View style={styles.originRow}>
          <Text style={styles.flag}>🇮🇳</Text>
          <Text style={styles.originText}>Made in India</Text>
        </View>
        <View style={styles.originRow}>
          <View style={styles.originIcon}>
            <Landmark size={12} color={fg(C.pink)} />
          </View>
          <Text style={styles.originText}>Crafted in Odisha</Text>
        </View>
      </LinearGradient>

      <View style={styles.mapCard}>
        <View style={styles.legend}>
          <View style={styles.legendRow}>
            <View style={[styles.legendDot, { backgroundColor: bg(C.served) }]} />
            <Text style={styles.legendText}>Service available</Text>
          </View>
          <View style={styles.legendRow}>
            <View style={[styles.legendDot, { backgroundColor: bg(C.unserved) }]} />
            <Text style={styles.legendText}>Service not available</Text>
          </View>
          <View style={styles.legendRow}>
            <MapPin size={14} color={fg(C.pink)} />
            <Text style={styles.legendText}>Your area</Text>
          </View>
        </View>
        <ServedZonesMap zones={zones} pin={location} />
      </View>

      {later ? (
        <Pressable style={styles.laterBar} onPress={() => setLater(false)} accessibilityRole="button">
          <Vote size={16} color={fg(C.pink)} />
          <Text style={styles.laterText}>{hasVoted ? `You voted for ${areaLabel}` : `Vote to bring ${brand} to your area`}</Text>
        </Pressable>
      ) : (
        <View style={styles.sheet}>
          <View style={styles.handle} />
          <View style={styles.titleRow}>
            <View style={styles.megaphone}>
              <Megaphone size={22} color={fg(C.pink)} />
            </View>
            <Text style={styles.title}>
              {`${brand} is `}
              <Text style={styles.titleAccent}>not currently available</Text>
              {' in your area. We are working hard to expand our services to your location soon.'}
            </Text>
          </View>

          <View style={styles.voteBox}>
            <View style={styles.voteHint}>
              <MapPin size={14} color={fg(C.pink)} />
              <Text style={styles.voteHintText}>{`Vote now to bring ${brand} to your area quickly!`}</Text>
            </View>
            <View style={styles.digits} accessibilityLabel={`${summary?.votes ?? 0} votes so far`}>
              {digits.map((d, i) => (
                <View key={`${i}-${d}`} style={styles.digitBox}>
                  <Text style={styles.digit}>{d}</Text>
                </View>
              ))}
            </View>
            <Text style={styles.votesCaption}>votes from {areaLabel}</Text>
          </View>

          {hasVoted ? (
            <View style={styles.thanks} testID="area-vote-thanks">
              <CheckCircle2 size={18} color={fg(C.served)} />
              <Text style={styles.thanksText}>Thanks! You&apos;ve voted for {areaLabel}</Text>
            </View>
          ) : null}

          <Pressable
            style={[styles.primary, (hasVoted || voting || !location) && styles.primaryDisabled]}
            onPress={vote}
            disabled={hasVoted || voting || !location}
            accessibilityRole="button"
            accessibilityState={{ disabled: hasVoted || voting || !location }}
          >
            {voting ? <ActivityIndicator color={fg('#fff')} /> : <Vote size={18} color={fg('#fff')} />}
            <Text style={styles.primaryText}>{hasVoted ? 'Vote added' : 'Add your vote now'}</Text>
          </Pressable>
          {voteError ? <Text style={styles.error}>{voteError}</Text> : null}

          <View style={styles.secondaryRow}>
            <Pressable onPress={() => setLater(true)} accessibilityRole="button" hitSlop={8}>
              <Text style={styles.secondary}>Maybe later</Text>
            </Pressable>
            <Text style={styles.dot}>·</Text>
            <Pressable onPress={onChangeLocation} accessibilityRole="button" hitSlop={8}>
              <Text style={[styles.secondary, styles.changeLocation]}>Change location</Text>
            </Pressable>
          </View>

          <View style={styles.footerArt}>
            <OdishaSkyline width={320} height={80} opacity={0.3} />
          </View>
        </View>
      )}
    </View>
  );
}

const styles = themedStyles({
  root: { gap: 14, paddingBottom: 12 },
  hero: { borderRadius: 24, paddingHorizontal: 18, paddingTop: 18, paddingBottom: 16, overflow: 'hidden' },
  heroArt: { position: 'absolute', right: -10, top: 6 },
  brandRow: { flexDirection: 'row', alignItems: 'center', gap: 10, marginBottom: 6 },
  logo: { width: 48, height: 48, borderRadius: 12 },
  wordmark: { fontSize: 40, fontWeight: '900', fontStyle: 'italic', color: C.pink, letterSpacing: -1 },
  originRow: { flexDirection: 'row', alignItems: 'center', gap: 8, marginTop: 4 },
  flag: { fontSize: 16 },
  originIcon: { width: 18, height: 18, borderRadius: 4, backgroundColor: C.pinkSoft, alignItems: 'center', justifyContent: 'center' },
  originText: { fontSize: 15, fontWeight: '700', color: C.ink },
  mapCard: { borderRadius: 20, backgroundColor: '#fff', borderWidth: 1, borderColor: '#F3D3E3', padding: 12, gap: 10 },
  legend: { flexDirection: 'row', flexWrap: 'wrap', columnGap: 14, rowGap: 6 },
  legendRow: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  legendDot: { width: 12, height: 12, borderRadius: 6, borderWidth: 1, borderColor: 'rgba(0,0,0,0.12)' },
  legendText: { fontSize: 12, fontWeight: '600', color: C.ink },
  sheet: {
    borderRadius: 24,
    backgroundColor: '#fff',
    paddingHorizontal: 16,
    paddingTop: 8,
    gap: 12,
    overflow: 'hidden',
    shadowColor: '#000',
    shadowOpacity: 0.08,
    shadowRadius: 16,
    shadowOffset: { width: 0, height: -4 },
    elevation: 3,
  },
  handle: { alignSelf: 'center', width: 44, height: 4, borderRadius: 2, backgroundColor: '#E4E4E7' },
  titleRow: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  megaphone: { width: 44, height: 44, borderRadius: 22, backgroundColor: C.pinkSoft, alignItems: 'center', justifyContent: 'center' },
  title: { flex: 1, fontSize: 18, fontWeight: '800', color: C.ink, lineHeight: 24 },
  titleAccent: { color: C.pink },
  voteBox: { borderRadius: 18, backgroundColor: C.pinkWash, borderWidth: 1, borderColor: '#F8CFE2', padding: 12, gap: 10, alignItems: 'center' },
  voteHint: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  voteHintText: { flexShrink: 1, fontSize: 13, fontWeight: '700', color: C.pinkDeep },
  digits: { flexDirection: 'row', gap: 8 },
  digitBox: {
    width: 48,
    height: 56,
    borderRadius: 12,
    backgroundColor: '#fff',
    borderWidth: 1,
    borderColor: '#F1C4DA',
    alignItems: 'center',
    justifyContent: 'center',
  },
  digit: { fontSize: 28, fontWeight: '900', color: C.ink, fontVariant: ['tabular-nums'] },
  votesCaption: { fontSize: 11, color: C.muted },
  thanks: { flexDirection: 'row', alignItems: 'center', gap: 8, justifyContent: 'center' },
  thanksText: { flexShrink: 1, fontSize: 14, fontWeight: '700', color: '#15803D' },
  primary: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 8,
    height: 52,
    borderRadius: 26,
    backgroundColor: C.pink,
  },
  primaryDisabled: { backgroundColor: '#F0A6C9' },
  primaryText: { color: '#fff', fontSize: 16, fontWeight: '800' },
  error: { textAlign: 'center', fontSize: 12, color: '#DC2626' },
  secondaryRow: { flexDirection: 'row', justifyContent: 'center', alignItems: 'center', gap: 10 },
  secondary: { fontSize: 14, fontWeight: '700', color: C.muted },
  changeLocation: { color: C.pink },
  dot: { color: C.muted },
  footerArt: { alignItems: 'center', marginTop: 4, marginHorizontal: -16 },
  laterBar: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 8,
    borderRadius: 16,
    borderWidth: 1,
    borderColor: '#F8CFE2',
    backgroundColor: C.pinkWash,
    paddingVertical: 12,
  },
  laterText: { fontSize: 14, fontWeight: '700', color: C.pinkDeep },
});
