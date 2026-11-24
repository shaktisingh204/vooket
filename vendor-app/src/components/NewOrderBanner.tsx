import React, { useEffect, useRef } from 'react';
import { Animated, Pressable, StyleSheet, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useAlertStore } from '@/store/alertStore';
import { money } from '@/lib/orderStatus';

/**
 * Sticky alert shown while new orders are waiting for acceptance. It blinks
 * while the ringtone plays (up to the ring window); "Stop ring" silences it
 * and leaves a calm reminder until the order is accepted or rejected.
 */
export function NewOrderBanner() {
  const alerts = useAlertStore((s) => s.alerts);
  const ringing = useAlertStore((s) => s.ringing);
  const dismiss = useAlertStore((s) => s.dismiss);
  const stopRing = useAlertStore((s) => s.stopRing);
  const insets = useSafeAreaInsets();
  const blink = useRef(new Animated.Value(1)).current;

  useEffect(() => {
    if (!ringing || alerts.length === 0) {
      blink.setValue(1);
      return;
    }
    const loop = Animated.loop(
      Animated.sequence([
        Animated.timing(blink, { toValue: 0.45, duration: 500, useNativeDriver: true }),
        Animated.timing(blink, { toValue: 1, duration: 500, useNativeDriver: true }),
      ]),
    );
    loop.start();
    return () => loop.stop();
  }, [ringing, alerts.length, blink]);

  if (alerts.length === 0) return null;
  const first = alerts[0];
  return (
    <View style={[s.wrap, { top: insets.top + 6 }]} pointerEvents="box-none">
      <Animated.View style={{ opacity: blink }}>
        <Pressable
          style={[s.banner, !ringing && s.quiet]}
          accessibilityRole="button"
          accessibilityLabel={`View new order${first.orderNumber ? ` #${first.orderNumber}` : ''}`}
          onPress={() => {
            dismiss(first.orderId);
            router.push(`/order/${first.orderId}`);
          }}
        >
          <View style={{ flex: 1 }}>
            <Text style={s.title}>
              New order{alerts.length > 1 ? `s (${alerts.length})` : ''} {first.orderNumber ? `#${first.orderNumber}` : ''}
            </Text>
            <Text style={s.sub}>
              {first.total !== undefined ? `${money(first.total)} · ` : ''}
              {ringing ? 'Tap to view and accept' : 'Still waiting · tap to view'}
            </Text>
          </View>
          {ringing ? (
            <Pressable hitSlop={10} onPress={stopRing} accessibilityLabel="Stop ring" accessibilityRole="button">
              <Text style={s.mute}>Stop ring</Text>
            </Pressable>
          ) : (
            <Pressable hitSlop={10} onPress={() => dismiss()} accessibilityLabel="Dismiss alerts" accessibilityRole="button">
              <Text style={s.mute}>Dismiss</Text>
            </Pressable>
          )}
        </Pressable>
      </Animated.View>
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { position: 'absolute', left: 12, right: 12, zIndex: 100 },
  banner: {
    backgroundColor: '#D72022',
    borderRadius: 14,
    padding: 14,
    flexDirection: 'row',
    alignItems: 'center',
    shadowColor: '#000',
    shadowOpacity: 0.25,
    shadowRadius: 8,
    shadowOffset: { width: 0, height: 4 },
    elevation: 8,
  },
  quiet: { backgroundColor: '#B45309' },
  title: { color: '#fff', fontWeight: '800', fontSize: 16 },
  sub: { color: '#fde2e2', marginTop: 2 },
  mute: { color: '#fff', fontWeight: '700', textDecorationLine: 'underline' },
});
