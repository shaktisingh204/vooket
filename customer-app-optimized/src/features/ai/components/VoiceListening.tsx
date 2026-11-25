/**
 * Listening sheet shown while the voice assistant hears the customer: a
 * pulsing mic, the live transcript and Done / Cancel. Tapping Done stops
 * listening and uses what was heard so far.
 */
import { useEffect, useRef } from 'react';
import { Animated, Easing, Modal, Pressable, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { Mic } from 'lucide-react-native';
import { colors } from '@/shared/theme';
import { bg, fg, themedStyles } from '@/shared/theme/adapt';

export function VoiceListeningSheet({
  visible,
  transcript,
  hint = 'Try “paneer biryani” or “milk and bread”',
  accent = colors.brand[600],
  onDone,
  onCancel,
}: {
  visible: boolean;
  transcript: string;
  hint?: string;
  accent?: string;
  onDone: () => void;
  onCancel: () => void;
}) {
  const insets = useSafeAreaInsets();
  const pulse = useRef(new Animated.Value(0)).current;

  useEffect(() => {
    if (!visible) return;
    const loop = Animated.loop(
      Animated.timing(pulse, { toValue: 1, duration: 1200, easing: Easing.out(Easing.ease), useNativeDriver: true })
    );
    loop.start();
    return () => {
      loop.stop();
      pulse.setValue(0);
    };
  }, [visible, pulse]);

  const ringScale = pulse.interpolate({ inputRange: [0, 1], outputRange: [1, 1.8] });
  const ringOpacity = pulse.interpolate({ inputRange: [0, 1], outputRange: [0.35, 0] });

  return (
    <Modal visible={visible} transparent animationType="fade" onRequestClose={onCancel}>
      <Pressable style={styles.backdrop} onPress={onCancel} accessibilityLabel="Cancel voice input" />
      <View style={[styles.sheet, { paddingBottom: Math.max(insets.bottom, 16) + 8 }]} accessibilityViewIsModal>
        <Text style={styles.title} accessibilityLiveRegion="polite">
          {transcript ? 'Listening…' : 'Speak now'}
        </Text>
        <Text style={[styles.transcript, !transcript && styles.hint]} numberOfLines={3}>
          {transcript || hint}
        </Text>

        <View style={styles.micWrap}>
          <Animated.View
            style={[styles.ring, { backgroundColor: bg(accent), opacity: ringOpacity, transform: [{ scale: ringScale }] }]}
          />
          <Pressable
            onPress={onDone}
            style={[styles.mic, { backgroundColor: bg(accent) }]}
            accessibilityRole="button"
            accessibilityLabel="Stop listening"
          >
            <Mic size={30} color={fg('#fff')} />
          </Pressable>
        </View>

        <View style={styles.actions}>
          <Pressable onPress={onCancel} style={styles.secondary} accessibilityRole="button">
            <Text style={styles.secondaryText}>Cancel</Text>
          </Pressable>
          <Pressable onPress={onDone} style={[styles.primary, { backgroundColor: bg(accent) }]} accessibilityRole="button">
            <Text style={styles.primaryText}>Done</Text>
          </Pressable>
        </View>
      </View>
    </Modal>
  );
}

const styles = themedStyles({
  backdrop: { flex: 1, backgroundColor: 'rgba(15, 23, 42, 0.45)' },
  sheet: {
    position: 'absolute',
    left: 0,
    right: 0,
    bottom: 0,
    alignItems: 'center',
    gap: 10,
    paddingTop: 24,
    paddingHorizontal: 20,
    borderTopLeftRadius: 24,
    borderTopRightRadius: 24,
    backgroundColor: '#fff',
  },
  title: { fontFamily: 'Outfit_800ExtraBold', fontSize: 18, color: colors.ink[900] },
  transcript: {
    minHeight: 44,
    fontFamily: 'Outfit_600SemiBold',
    fontSize: 16,
    color: colors.ink[900],
    textAlign: 'center',
  },
  hint: { fontFamily: 'Outfit_400Regular', fontSize: 14, color: colors.neutral[500] },
  micWrap: { width: 120, height: 120, alignItems: 'center', justifyContent: 'center', marginVertical: 8 },
  ring: { position: 'absolute', width: 76, height: 76, borderRadius: 38 },
  mic: { width: 76, height: 76, borderRadius: 38, alignItems: 'center', justifyContent: 'center' },
  actions: { flexDirection: 'row', gap: 12, alignSelf: 'stretch' },
  secondary: {
    flex: 1,
    height: 46,
    borderRadius: 12,
    alignItems: 'center',
    justifyContent: 'center',
    borderWidth: 1,
    borderColor: colors.neutral[200],
  },
  secondaryText: { fontFamily: 'Outfit_700Bold', fontSize: 14, color: colors.neutral[700] },
  primary: { flex: 1, height: 46, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  primaryText: { fontFamily: 'Outfit_700Bold', fontSize: 14, color: '#fff' },
});
