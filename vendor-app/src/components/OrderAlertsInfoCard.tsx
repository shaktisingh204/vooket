import React, { useEffect } from 'react';
import { Switch, Text, View } from 'react-native';
import { Card, Segmented, colors, styles } from '@/components/ui';
import { useAlertStore } from '@/store/alertStore';
import { usePrintStore, type ThermalWidth } from '@/store/printStore';

/**
 * Tells the store, before it matters, how new orders ring and how bills are
 * printed. With `settings` it also holds this phone's thermal printer choices.
 */
export function OrderAlertsInfoCard({ settings = false }: { settings?: boolean }) {
  const ringMinutes = useAlertStore((s) => s.ringMinutes);
  const { thermalWidth, includeKot, load, setThermalWidth, setIncludeKot } = usePrintStore();

  useEffect(() => {
    void load();
  }, [load]);

  const line = (text: string) => (
    <Text style={[styles.text, { marginTop: 6, fontSize: 13 }]}>• {text}</Text>
  );

  return (
    <Card style={{ borderColor: '#FCD34D', borderWidth: 1, backgroundColor: '#FFFBEB' }}>
      <Text style={styles.h2}>New-order ring and bill printing</Text>
      {line(
        `A new order rings on loop for up to ${ringMinutes} minutes, or until you accept it, reject it, open it or tap "Stop ring". A blinking banner shows on top.`,
      )}
      {line('Keep the app open, notifications allowed and the phone volume up. Silent mode on iPhone does not mute the ring.')}
      {line('Every order has "Print bill" (A4) and "Print thermal bill" (58mm or 80mm receipt) in the order details. The bill opens in your browser to print.')}
      {line('The thermal bill starts with a kitchen order ticket (KOT) in large print to tear off for the kitchen.')}

      {settings ? (
        <View style={{ marginTop: 12, gap: 10 }}>
          <Text style={styles.bold}>Thermal printer paper on this phone</Text>
          <Segmented<'58' | '80'>
            options={[
              { key: '58', label: '58mm' },
              { key: '80', label: '80mm' },
            ]}
            value={String(thermalWidth) as '58' | '80'}
            onChange={(v) => setThermalWidth(Number(v) as ThermalWidth)}
          />
          <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }}>
            <Text style={[styles.text, { flex: 1 }]}>Print the kitchen ticket (KOT) with thermal bills</Text>
            <Switch
              value={includeKot}
              onValueChange={setIncludeKot}
              trackColor={{ true: colors.success, false: '#d1d5db' }}
              accessibilityLabel="Print kitchen ticket"
            />
          </View>
        </View>
      ) : null}
    </Card>
  );
}
