import React from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useAlertStore } from '@/store/alertStore';
import { money } from '@/lib/orderStatus';

/** Sticky alert shown while new orders are waiting for acceptance. */
export function NewOrderBanner() {
  const alerts = useAlertStore((s) => s.alerts);
  const dismiss = useAlertStore((s) => s.dismiss);
  const insets = useSafeAreaInsets();
  if (alerts.length === 0) return null;
  const first = alerts[0];
  return (
    <View style={[s.wrap, { top: insets.top + 6 }]} pointerEvents="box-none">
      <Pressable
        style={s.banner}
        accessibilityRole="button"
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
            {first.total !== undefined ? `${money(first.total)} · ` : ''}Tap to view and accept
          </Text>
        </View>
        <Pressable hitSlop={10} onPress={() => dismiss()} accessibilityLabel="Silence alerts">
          <Text style={s.mute}>Silence</Text>
        </Pressable>
      </Pressable>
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
  title: { color: '#fff', fontWeight: '800', fontSize: 16 },
  sub: { color: '#fde2e2', marginTop: 2 },
  mute: { color: '#fff', fontWeight: '700', textDecorationLine: 'underline' },
});
