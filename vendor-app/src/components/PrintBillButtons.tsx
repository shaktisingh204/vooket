import React, { useEffect, useState } from 'react';
import { Alert, Linking, Text, View } from 'react-native';
import { Button, Card, Segmented, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { orderBillsApi, type BillLayout } from '@/repositories/orderBills';
import { usePrintStore, type ThermalWidth } from '@/store/printStore';

/**
 * "Print bill" (A4) and "Print thermal bill" (58mm / 80mm receipt with the
 * kitchen ticket) for one order. The bill opens in the phone's browser, which
 * shows the print dialog (Android print service / AirPrint, or a Bluetooth
 * receipt printer app that adds itself as a print service).
 */
export function PrintBillButtons({ orderId }: { orderId: number }) {
  const { thermalWidth, includeKot, load, setThermalWidth } = usePrintStore();
  const [busy, setBusy] = useState<BillLayout | null>(null);

  useEffect(() => {
    void load();
  }, [load]);

  const open = async (layout: BillLayout) => {
    setBusy(layout);
    try {
      const { url } = await orderBillsApi.link(orderId, layout, thermalWidth, includeKot);
      await Linking.openURL(url);
    } catch (e) {
      Alert.alert('Could not open the bill', errorMessage(e));
    } finally {
      setBusy(null);
    }
  };

  return (
    <Card>
      <Text style={styles.h2}>Print</Text>
      <View style={{ gap: 10 }}>
        <Button title="Print bill" variant="secondary" loading={busy === 'a4'} disabled={busy !== null} onPress={() => void open('a4')} />
        <Button
          title={`Print thermal bill (${thermalWidth}mm)`}
          variant="secondary"
          loading={busy === 'thermal'}
          disabled={busy !== null}
          onPress={() => void open('thermal')}
        />
        <Segmented<'58' | '80'>
          options={[
            { key: '58', label: '58mm paper' },
            { key: '80', label: '80mm paper' },
          ]}
          value={String(thermalWidth) as '58' | '80'}
          onChange={(v) => setThermalWidth(Number(v) as ThermalWidth)}
        />
      </View>
    </Card>
  );
}
