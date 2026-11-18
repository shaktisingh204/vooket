import React, { useEffect, useState } from 'react';
import { ScrollView, Switch, Text, TextInput, View } from 'react-native';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Card, Loading, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import type { HoursRow } from '@/lib/types';
import { storeApi } from '@/repositories/vendor';

const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
const HHMM = /^([01]\d|2[0-3]):[0-5]\d$/;

const defaults = (): HoursRow[] => DAYS.map((_, day) => ({ day, open: '09:00', close: '22:00', closed: false }));

/** Normalise server rows into exactly one row per day (0 = Sunday … 6 = Saturday). */
const normalise = (rows: HoursRow[]): HoursRow[] =>
  defaults().map((d) => {
    const r = rows.find((x) => Number(x.day) === d.day);
    return r ? { day: d.day, open: (r.open ?? d.open).slice(0, 5), close: (r.close ?? d.close).slice(0, 5), closed: !!r.closed } : d;
  });

export default function HoursScreen() {
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ['hours'], queryFn: storeApi.getHours });
  const [rows, setRows] = useState<HoursRow[]>(defaults());
  const [saving, setSaving] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);

  useEffect(() => {
    if (q.data) setRows(normalise(q.data));
  }, [q.data]);

  const update = (day: number, patch: Partial<HoursRow>) => setRows((rs) => rs.map((r) => (r.day === day ? { ...r, ...patch } : r)));

  const save = async () => {
    const bad = rows.find((r) => !r.closed && (!HHMM.test(r.open) || !HHMM.test(r.close)));
    if (bad) {
      setMsg({ ok: false, text: `${DAYS[bad.day]}: use 24h HH:MM times.` });
      return;
    }
    setSaving(true);
    setMsg(null);
    try {
      await storeApi.saveHours(rows);
      qc.invalidateQueries({ queryKey: ['hours'] });
      setMsg({ ok: true, text: 'Store hours saved.' });
    } catch (e) {
      setMsg({ ok: false, text: errorMessage(e) });
    } finally {
      setSaving(false);
    }
  };

  if (q.isLoading) return <Screen title="Store hours" back><Loading /></Screen>;

  return (
    <Screen title="Store hours" back>
      <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
        {q.isError ? <Text style={styles.error}>{errorMessage(q.error)} — showing defaults.</Text> : null}
        {rows.map((r) => (
          <Card key={r.day}>
            <View style={[styles.row, { alignItems: 'center' }]}>
              <Text style={styles.bold}>{DAYS[r.day]}</Text>
              <View style={{ flexDirection: 'row', alignItems: 'center', gap: 6 }}>
                <Text style={styles.muted}>{r.closed ? 'Closed' : 'Open'}</Text>
                <Switch value={!r.closed} onValueChange={(v) => update(r.day, { closed: !v })} trackColor={{ true: colors.success, false: '#d1d5db' }} />
              </View>
            </View>
            {!r.closed ? (
              <View style={{ flexDirection: 'row', gap: 10, marginTop: 8, alignItems: 'center' }}>
                <TextInput value={r.open} onChangeText={(t) => update(r.day, { open: t })} style={[styles.input, { flex: 1 }]} maxLength={5} placeholder="09:00" accessibilityLabel={`${DAYS[r.day]} opens`} />
                <Text style={styles.muted}>to</Text>
                <TextInput value={r.close} onChangeText={(t) => update(r.day, { close: t })} style={[styles.input, { flex: 1 }]} maxLength={5} placeholder="22:00" accessibilityLabel={`${DAYS[r.day]} closes`} />
              </View>
            ) : null}
          </Card>
        ))}
        {msg ? <Text style={msg.ok ? [styles.text, { color: colors.success, marginBottom: 10 }] : styles.error}>{msg.text}</Text> : null}
        <Button title="Save hours" onPress={save} loading={saving} />
      </ScrollView>
    </Screen>
  );
}
