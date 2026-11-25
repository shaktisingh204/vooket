import { useState } from 'react';
import { Pressable, Text, View } from 'react-native';
import { MapPin } from 'lucide-react-native';
import { BottomSheet } from '@/shared/components/ui/BottomSheet';
import { useShareLiveLocation } from '@/shared/hooks/useShareLiveLocation';
import { toast } from '@/shared/stores/toastStore';
import { colors } from '@/shared/theme';
import { fg, themedStyles } from '@/shared/theme/adapt';

/**
 * Live location sharing on a tracking screen: the one-time consent sheet,
 * then a small "Sharing live location" pill with Stop while it is on.
 *
 * Nothing is sent before the customer taps Allow. "Not now" is remembered on
 * the account (Settings → "Share live location during deliveries" changes
 * it); Stop ends sharing for this order / ride only.
 */
export function LiveLocationSharing({
  active,
  kind,
  id,
  inset = true,
}: {
  active: boolean;
  kind: 'order' | 'ride';
  id: number | null | undefined;
  /** Add the screen gutter around the pill (false inside already padded content). */
  inset?: boolean;
}) {
  const scope = id ? `${kind}:${id}` : null;
  const { status, allow, decline, stop } = useShareLiveLocation(active && !!scope, scope);
  const [dismissed, setDismissed] = useState(false);
  const [saving, setSaving] = useState(false);

  const helper = kind === 'ride' ? 'driver' : 'delivery partner';
  const thing = kind === 'ride' ? 'ride' : 'order';

  const answer = async (allowSharing: boolean) => {
    setSaving(true);
    try {
      await (allowSharing ? allow() : decline());
      setDismissed(true);
      if (!allowSharing) toast('You can turn this on in Settings', 'info');
    } catch {
      toast('Could not save your choice. Please try again.', 'error');
    } finally {
      setSaving(false);
    }
  };

  return (
    <>
      {status === 'sharing' ? (
        <View style={[styles.pill, inset ? styles.pillInset : styles.pillFlush]}>
          <View style={styles.dot} />
          <MapPin size={14} color={fg(colors.success)} />
          <Text style={styles.pillText}>Sharing live location</Text>
          <Pressable
            onPress={stop}
            hitSlop={8}
            style={styles.stopBtn}
            accessibilityRole="button"
            accessibilityLabel="Stop sharing live location"
          >
            <Text style={styles.stopText}>Stop</Text>
          </Pressable>
        </View>
      ) : null}

      <BottomSheet
        visible={status === 'ask' && !dismissed}
        onClose={() => setDismissed(true)}
        title="Share your live location?"
      >
        <View style={styles.iconWrap}>
          <MapPin size={26} color={fg(colors.brand[600])} />
        </View>
        <Text style={styles.body}>
          Share your live location with your {helper} while this {thing} is active, so they can find you. Sharing stops
          automatically when it ends.
        </Text>
        <Text style={styles.note}>
          Vooket support can see it too while the {thing} is active. You can change this anytime in Settings.
        </Text>
        <View style={styles.actions}>
          <Pressable
            style={[styles.button, styles.secondary]}
            onPress={() => void answer(false)}
            disabled={saving}
            accessibilityRole="button"
            accessibilityLabel="Not now"
          >
            <Text style={styles.secondaryText}>Not now</Text>
          </Pressable>
          <Pressable
            style={[styles.button, styles.primary, saving && { opacity: 0.6 }]}
            onPress={() => void answer(true)}
            disabled={saving}
            accessibilityRole="button"
            accessibilityLabel="Allow"
          >
            <Text style={styles.primaryText}>Allow</Text>
          </Pressable>
        </View>
      </BottomSheet>
    </>
  );
}

const styles = themedStyles({
  pill: {
    alignSelf: 'flex-start',
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    paddingLeft: 10,
    paddingRight: 4,
    paddingVertical: 4,
    borderRadius: 999,
    backgroundColor: '#ecfdf3',
    borderWidth: 1,
    borderColor: '#bbf7d0',
  },
  pillInset: { marginHorizontal: 16, marginTop: 10 },
  pillFlush: { marginBottom: 0 },
  dot: { width: 7, height: 7, borderRadius: 4, backgroundColor: colors.success },
  pillText: { fontSize: 12, fontWeight: '700', color: '#166534' },
  stopBtn: {
    marginLeft: 4,
    paddingHorizontal: 10,
    paddingVertical: 4,
    borderRadius: 999,
    backgroundColor: '#fff',
    borderWidth: 1,
    borderColor: '#bbf7d0',
  },
  stopText: { fontSize: 12, fontWeight: '800', color: colors.danger },
  iconWrap: {
    width: 48,
    height: 48,
    borderRadius: 24,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.brand[50],
    marginBottom: 12,
  },
  body: { fontSize: 15, lineHeight: 21, color: colors.ink[800] },
  note: { marginTop: 8, fontSize: 12, lineHeight: 17, color: colors.neutral[500] },
  actions: { flexDirection: 'row', gap: 10, marginTop: 18, marginBottom: 4 },
  button: { flex: 1, height: 48, borderRadius: 14, alignItems: 'center', justifyContent: 'center' },
  primary: { backgroundColor: colors.ink[900] },
  primaryText: { color: '#fff', fontSize: 15, fontWeight: '800' },
  secondary: { backgroundColor: colors.ink[50], borderWidth: 1, borderColor: colors.neutral[200] },
  secondaryText: { color: colors.ink[800], fontSize: 15, fontWeight: '700' },
});
