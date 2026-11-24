import React, { useEffect, useMemo, useState } from 'react';
import { Modal, Pressable, ScrollView, Switch, Text, View } from 'react-native';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Card, Loading, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import {
  DAY_NAMES,
  DEFAULT_SLOT,
  MAX_SLOTS,
  WEEK_ORDER,
  describeDay,
  formatTime12,
  from12h,
  normaliseWeek,
  suggestNextSlot,
  to12h,
  toPayload,
  weekProblems,
  type DayHours,
  type Period,
  type TimeSlot,
} from '@/lib/hours';
import type { HoursResponse } from '@/lib/types';
import { storeApi } from '@/repositories/vendor';

const HOURS_12 = [12, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11];
const MINUTES = [0, 5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55];

function Option({ label, selected, onPress }: { label: string; selected: boolean; onPress: () => void }) {
  return (
    <Pressable
      onPress={onPress}
      accessibilityRole="button"
      accessibilityState={{ selected }}
      style={{
        paddingVertical: 8,
        paddingHorizontal: 12,
        borderRadius: 8,
        marginBottom: 4,
        backgroundColor: selected ? colors.primary : 'transparent',
      }}
    >
      <Text style={{ color: selected ? '#fff' : colors.text, fontWeight: selected ? '700' : '400', textAlign: 'center' }}>{label}</Text>
    </Pressable>
  );
}

/** A "9:00 AM" button that opens an hour / minute / AM-PM picker. Values are 24-hour "HH:MM". */
function TimeField({ value, onChange, label }: { value: string; onChange: (v: string) => void; label: string }) {
  const [open, setOpen] = useState(false);
  const [draft, setDraft] = useState(to12h(value));

  useEffect(() => {
    if (open) setDraft(to12h(value));
  }, [open, value]);

  return (
    <>
      <Pressable
        onPress={() => setOpen(true)}
        accessibilityRole="button"
        accessibilityLabel={`${label}: ${formatTime12(value)}`}
        style={[styles.input, { flex: 1, justifyContent: 'center', marginBottom: 0 }]}
      >
        <Text style={styles.text}>{formatTime12(value)}</Text>
      </Pressable>
      <Modal visible={open} transparent animationType="fade" onRequestClose={() => setOpen(false)}>
        <View style={{ flex: 1, backgroundColor: 'rgba(0,0,0,0.4)', justifyContent: 'center', padding: 24 }}>
          <View style={{ backgroundColor: '#fff', borderRadius: 16, padding: 16, maxHeight: '80%' }}>
            <Text style={[styles.h2, { marginBottom: 8 }]}>{label}</Text>
            <View style={{ flexDirection: 'row', gap: 8, maxHeight: 320 }}>
              <ScrollView style={{ flex: 1 }}>
                {HOURS_12.map((h) => (
                  <Option key={h} label={String(h)} selected={draft.hour === h} onPress={() => setDraft((d) => ({ ...d, hour: h }))} />
                ))}
              </ScrollView>
              <ScrollView style={{ flex: 1 }}>
                {MINUTES.map((m) => (
                  <Option key={m} label={String(m).padStart(2, '0')} selected={draft.minute === m} onPress={() => setDraft((d) => ({ ...d, minute: m }))} />
                ))}
              </ScrollView>
              <View style={{ flex: 1 }}>
                {(['AM', 'PM'] as Period[]).map((p) => (
                  <Option key={p} label={p} selected={draft.period === p} onPress={() => setDraft((d) => ({ ...d, period: p }))} />
                ))}
              </View>
            </View>
            <View style={{ flexDirection: 'row', gap: 10, marginTop: 12 }}>
              <Button title="Cancel" variant="secondary" onPress={() => setOpen(false)} style={{ flex: 1 }} />
              <Button
                title="Done"
                onPress={() => {
                  onChange(from12h(draft.hour, draft.minute, draft.period));
                  setOpen(false);
                }}
                style={{ flex: 1 }}
              />
            </View>
          </View>
        </View>
      </Modal>
    </>
  );
}

function ScheduleLines({ hours }: { hours: DayHours[] }) {
  const week = normaliseWeek(hours);
  return (
    <View style={{ marginTop: 6 }}>
      {WEEK_ORDER.map((day) => (
        <Text key={day} style={[styles.muted, { fontSize: 12 }]}>
          {DAY_NAMES[day]}: {describeDay(week[day])}
        </Text>
      ))}
    </View>
  );
}

/**
 * Store hours: Monday to Sunday, each a holiday or up to three time slots
 * (split shifts). Saving sends the hours to an admin for approval; customers
 * keep seeing the approved hours until then.
 */
export default function HoursScreen() {
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ['hours'], queryFn: storeApi.getHours });
  const [rows, setRows] = useState<DayHours[]>(normaliseWeek([]));
  const [dirty, setDirty] = useState(false);
  const [saving, setSaving] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);

  const pending = q.data?.pending_change ?? null;
  const rejected = q.data?.last_rejected_change ?? null;
  const maxSlots = q.data?.max_slots_per_day ?? MAX_SLOTS;

  useEffect(() => {
    if (!q.data || dirty) return;
    setRows(normaliseWeek((q.data.pending_change?.requested.hours ?? q.data.hours) as DayHours[]));
  }, [q.data, dirty]);

  const problems = useMemo(() => weekProblems(rows), [rows]);

  const update = (day: number, change: (row: DayHours) => DayHours) => {
    setDirty(true);
    setMsg(null);
    setRows((rs) => rs.map((r) => (r.day === day ? change(r) : r)));
  };

  const setHoliday = (day: number, holiday: boolean) =>
    update(day, (r) => {
      const slots = r.slots && r.slots.length > 0 ? r.slots : [{ ...DEFAULT_SLOT }];
      return { ...r, closed: holiday, slots, open: slots[0].open, close: slots[0].close };
    });

  const setSlot = (day: number, index: number, patch: Partial<TimeSlot>) =>
    update(day, (r) => {
      const slots = (r.slots ?? []).map((s, i) => (i === index ? { ...s, ...patch } : s));
      return { ...r, slots, open: slots[0]?.open ?? null, close: slots[0]?.close ?? null };
    });

  const addSlot = (day: number) =>
    update(day, (r) => {
      const slots = r.slots ?? [];
      return { ...r, closed: false, slots: [...slots, suggestNextSlot(slots)] };
    });

  const removeSlot = (day: number, index: number) =>
    update(day, (r) => {
      const slots = (r.slots ?? []).filter((_, i) => i !== index);
      return { ...r, slots, closed: slots.length === 0, open: slots[0]?.open ?? null, close: slots[0]?.close ?? null };
    });

  const applyToAll = (day: number) => {
    const source = rows.find((r) => r.day === day);
    if (!source) return;
    setDirty(true);
    setRows((rs) => rs.map((r) => ({ ...r, closed: source.closed, slots: (source.slots ?? []).map((s) => ({ ...s })), open: source.open, close: source.close })));
    setMsg({ ok: true, text: `${DAY_NAMES[day]}'s hours copied to every day. Submit to send them for approval.` });
  };

  const save = async () => {
    const bad = WEEK_ORDER.find((day) => problems[day]);
    if (bad !== undefined) {
      setMsg({ ok: false, text: `${DAY_NAMES[bad]}: ${problems[bad]}` });
      return;
    }
    setSaving(true);
    setMsg(null);
    try {
      const saved = await storeApi.saveHours(toPayload(rows));
      qc.setQueryData<HoursResponse>(['hours'], saved);
      setDirty(false);
      setMsg({
        ok: true,
        text: saved?.pending_change ? 'Sent for admin approval. Customers see your current hours until it is approved.' : 'Your hours are unchanged.',
      });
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
        {q.isError ? <Text style={styles.error}>{errorMessage(q.error)}</Text> : null}

        {pending ? (
          <Card style={{ borderColor: colors.warn, borderWidth: 1 }}>
            <Text style={[styles.bold, { color: colors.warn }]}>Pending admin approval</Text>
            <Text style={styles.muted}>Customers see your current hours until an admin approves these:</Text>
            <ScheduleLines hours={(pending.requested.hours ?? []) as DayHours[]} />
          </Card>
        ) : rejected ? (
          <Card style={{ borderColor: colors.primary, borderWidth: 1 }}>
            <Text style={[styles.bold, { color: colors.primary }]}>Your last change was not approved</Text>
            {rejected.review_note ? <Text style={styles.muted}>Reason: {rejected.review_note}</Text> : null}
          </Card>
        ) : (
          <Text style={[styles.muted, { marginBottom: 10 }]}>
            Add up to {maxSlots} time slots a day, for example if you close in the afternoon. Turn on Holiday for a day you stay closed.
            Changes apply after admin approval.
          </Text>
        )}

        {WEEK_ORDER.map((day) => {
          const r = rows.find((x) => x.day === day);
          if (!r) return null;
          const slots = r.closed ? [] : r.slots ?? [];
          return (
            <Card key={day}>
              <View style={[styles.row, { alignItems: 'center' }]}>
                <Text style={styles.bold}>{DAY_NAMES[day]}</Text>
                <View style={{ flexDirection: 'row', alignItems: 'center', gap: 6 }}>
                  <Text style={styles.muted}>Holiday</Text>
                  <Switch
                    value={r.closed}
                    onValueChange={(v) => setHoliday(day, v)}
                    trackColor={{ true: colors.primary, false: '#d1d5db' }}
                    accessibilityLabel={`${DAY_NAMES[day]} holiday`}
                  />
                </View>
              </View>
              {r.closed ? <Text style={[styles.muted, { marginTop: 6 }]}>Closed all day</Text> : null}
              {slots.map((slot, index) => (
                <View key={index} style={{ marginTop: 10 }}>
                  <Text style={[styles.muted, { fontSize: 12, marginBottom: 4 }]}>Schedule {index + 1}</Text>
                  <View style={{ flexDirection: 'row', gap: 8, alignItems: 'center' }}>
                    <TimeField label={`${DAY_NAMES[day]} schedule ${index + 1} opens`} value={slot.open} onChange={(open) => setSlot(day, index, { open })} />
                    <Text style={styles.muted}>to</Text>
                    <TimeField label={`${DAY_NAMES[day]} schedule ${index + 1} closes`} value={slot.close} onChange={(close) => setSlot(day, index, { close })} />
                    {slots.length > 1 ? (
                      <Pressable onPress={() => removeSlot(day, index)} accessibilityRole="button" accessibilityLabel={`Remove ${DAY_NAMES[day]} schedule ${index + 1}`} hitSlop={8}>
                        <Text style={{ color: colors.primary, fontWeight: '700' }}>✕</Text>
                      </Pressable>
                    ) : null}
                  </View>
                </View>
              ))}
              {problems[day] && dirty ? <Text style={[styles.error, { marginTop: 6 }]}>{problems[day]}</Text> : null}
              <View style={{ flexDirection: 'row', gap: 10, marginTop: 10 }}>
                {!r.closed && slots.length < maxSlots ? (
                  <Button title="+ Add time slot" variant="secondary" onPress={() => addSlot(day)} style={{ flex: 1 }} />
                ) : null}
                <Button title="Apply to all days" variant="ghost" onPress={() => applyToAll(day)} style={{ flex: 1 }} />
              </View>
            </Card>
          );
        })}
        {msg ? <Text style={msg.ok ? [styles.text, { color: colors.success, marginBottom: 10 }] : styles.error}>{msg.text}</Text> : null}
        <Button title="Submit for approval" onPress={save} loading={saving} disabled={!dirty} />
      </ScrollView>
    </Screen>
  );
}
