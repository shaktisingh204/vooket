import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Alert, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { Badge, Button, Card, Field, Loading, Segmented, colors, styles as uiStyles } from '@/components/ui';
import {
  availabilityWindowsApi,
  type AvailabilityWindow,
  type AvailabilityWindowInput,
  type AvailabilityWindowType,
} from '@/repositories/availabilityWindows';
import { errorMessage } from '@/lib/api';

/**
 * Scheduled availability windows for one product (R4-5).
 *
 * The vendor manages when a dish / item is sold here: a weekly rule
 * ("Sundays only"), a date range ("festival week"), or a one-off opening.
 * The editor is embedded in the product editor screen and talks to
 * `/api/v1/vendor/products/{id}/availability-windows` through
 * `availabilityWindowsApi`.
 */
export interface AvailabilityWindowsEditorProps {
  productId: number;
}

const DAY_LABELS: { key: number; label: string }[] = [
  { key: 0, label: 'Sun' },
  { key: 1, label: 'Mon' },
  { key: 2, label: 'Tue' },
  { key: 3, label: 'Wed' },
  { key: 4, label: 'Thu' },
  { key: 5, label: 'Fri' },
  { key: 6, label: 'Sat' },
];

const TYPE_OPTIONS: { key: AvailabilityWindowType; label: string }[] = [
  { key: 'weekly', label: 'Weekly' },
  { key: 'date_range', label: 'Date range' },
  { key: 'one_off', label: 'One-off' },
];

interface DraftState {
  type: AvailabilityWindowType;
  days_of_week: number[];
  starts_at: string;
  ends_at: string;
  starts_on: string;
  ends_on: string;
  note: string;
}

const emptyDraft = (): DraftState => ({
  type: 'weekly',
  days_of_week: [],
  starts_at: '',
  ends_at: '',
  starts_on: '',
  ends_on: '',
  note: '',
});

const TIME_RE = /^([01]\d|2[0-3]):([0-5]\d)$/;
const DATE_RE = /^\d{4}-\d{2}-\d{2}$/;

function windowSummary(w: AvailabilityWindow): string {
  const time = w.starts_at && w.ends_at ? ` · ${w.starts_at}–${w.ends_at}` : '';
  if (w.type === 'weekly') {
    const days = (w.days_of_week ?? []).map((d) => DAY_LABELS[d]?.label ?? '').filter(Boolean);
    return `${days.join(', ') || 'Every day'}${time}`;
  }
  if (w.type === 'date_range') {
    const end = w.ends_on ? ` → ${w.ends_on}` : '';
    return `${w.starts_on ?? '—'}${end}${time}`;
  }
  return `${w.starts_on ?? '—'}${time}`;
}

export function AvailabilityWindowsEditor({ productId }: AvailabilityWindowsEditorProps) {
  const [windows, setWindows] = useState<AvailabilityWindow[]>([]);
  const [loading, setLoading] = useState(true);
  const [draft, setDraft] = useState<DraftState | null>(null);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const { windows: rows } = await availabilityWindowsApi.list(productId);
      setWindows(rows ?? []);
    } catch (e) {
      Alert.alert('Availability windows', errorMessage(e));
    } finally {
      setLoading(false);
    }
  }, [productId]);

  useEffect(() => {
    void load();
  }, [load]);

  const startAdd = () => {
    setEditingId(null);
    setDraft(emptyDraft());
  };

  const startEdit = (w: AvailabilityWindow) => {
    setEditingId(w.id);
    setDraft({
      type: w.type,
      days_of_week: w.days_of_week ?? [],
      starts_at: w.starts_at ?? '',
      ends_at: w.ends_at ?? '',
      starts_on: w.starts_on ?? '',
      ends_on: w.ends_on ?? '',
      note: w.note ?? '',
    });
  };

  const cancel = () => {
    setDraft(null);
    setEditingId(null);
  };

  const toPayload = (d: DraftState): AvailabilityWindowInput | string => {
    if (d.type === 'weekly' && d.days_of_week.length === 0) {
      return 'Pick at least one weekday.';
    }
    if (d.type !== 'weekly' && !DATE_RE.test(d.starts_on)) {
      return 'Enter a start date as YYYY-MM-DD.';
    }
    if (d.type === 'date_range' && d.ends_on && !DATE_RE.test(d.ends_on)) {
      return 'Enter the end date as YYYY-MM-DD, or leave it blank.';
    }
    if (d.starts_at && !TIME_RE.test(d.starts_at)) {
      return 'Enter the start time as HH:MM.';
    }
    if (d.ends_at && !TIME_RE.test(d.ends_at)) {
      return 'Enter the end time as HH:MM.';
    }
    if ((d.starts_at && !d.ends_at) || (!d.starts_at && d.ends_at)) {
      return 'Set both start and end time, or leave both blank.';
    }

    return {
      type: d.type,
      days_of_week: d.type === 'weekly' ? d.days_of_week : null,
      starts_at: d.starts_at || null,
      ends_at: d.ends_at || null,
      starts_on: d.type === 'weekly' ? null : d.starts_on || null,
      ends_on: d.type === 'date_range' ? d.ends_on || null : null,
      note: d.note.trim() || null,
      is_active: true,
    };
  };

  const save = async () => {
    if (!draft) return;
    const built = toPayload(draft);
    if (typeof built === 'string') {
      Alert.alert('Availability windows', built);
      return;
    }

    setSaving(true);
    try {
      if (editingId === null) {
        await availabilityWindowsApi.create(productId, built);
      } else {
        await availabilityWindowsApi.update(productId, editingId, built);
      }
      setDraft(null);
      setEditingId(null);
      await load();
    } catch (e) {
      Alert.alert('Availability windows', errorMessage(e));
    } finally {
      setSaving(false);
    }
  };

  const remove = (w: AvailabilityWindow) => {
    Alert.alert('Remove window?', windowSummary(w), [
      { text: 'Cancel', style: 'cancel' },
      {
        text: 'Remove',
        style: 'destructive',
        onPress: async () => {
          try {
            await availabilityWindowsApi.delete(productId, w.id);
            await load();
          } catch (e) {
            Alert.alert('Availability windows', errorMessage(e));
          }
        },
      },
    ]);
  };

  const toggleDay = (day: number) => {
    if (!draft) return;
    const has = draft.days_of_week.includes(day);
    setDraft({
      ...draft,
      days_of_week: has ? draft.days_of_week.filter((d) => d !== day) : [...draft.days_of_week, day].sort(),
    });
  };

  const typeLabel = useMemo(
    () => Object.fromEntries(TYPE_OPTIONS.map((t) => [t.key, t.label])) as Record<AvailabilityWindowType, string>,
    []
  );

  if (loading) {
    return <Loading />;
  }

  return (
    <View>
      <View style={localStyles.header}>
        <Text style={localStyles.sectionTitle}>Availability windows</Text>
        {draft === null ? (
          <Button title="Add window" variant="secondary" onPress={startAdd} />
        ) : null}
      </View>
      <Text style={[uiStyles.muted, { marginBottom: 12 }]}>
        Only sell this item during the times, weekdays or dates below. Leave empty to sell whenever the item is in stock.
      </Text>

      {windows.length === 0 && draft === null ? (
        <Card>
          <Text style={uiStyles.muted}>No availability windows yet.</Text>
        </Card>
      ) : null}

      <ScrollView>
        {windows.map((w) => (
          <Card key={w.id} style={{ marginBottom: 12 }}>
            <View style={localStyles.row}>
              <View style={{ flex: 1 }}>
                <Badge text={typeLabel[w.type]} color={colors.primary} />
                <Text style={[uiStyles.text, { marginTop: 6 }]}>{windowSummary(w)}</Text>
                {w.note ? <Text style={[uiStyles.muted, { marginTop: 4 }]}>{w.note}</Text> : null}
              </View>
              <View style={{ gap: 8 }}>
                <Button title="Edit" variant="secondary" onPress={() => startEdit(w)} />
                <Button title="Remove" variant="danger" onPress={() => remove(w)} />
              </View>
            </View>
          </Card>
        ))}

        {draft ? (
          <Card style={{ marginBottom: 12 }}>
            <Text style={[localStyles.sectionTitle, { marginBottom: 12 }]}>
              {editingId === null ? 'New window' : 'Edit window'}
            </Text>

            <Segmented<AvailabilityWindowType>
              options={TYPE_OPTIONS}
              value={draft.type}
              onChange={(t) => setDraft({ ...draft, type: t })}
            />

            {draft.type === 'weekly' ? (
              <View style={{ marginTop: 12 }}>
                <Text style={uiStyles.label}>Days of the week</Text>
                <View style={localStyles.chipRow}>
                  {DAY_LABELS.map((d) => {
                    const active = draft.days_of_week.includes(d.key);
                    return (
                      <Pressable
                        key={d.key}
                        onPress={() => toggleDay(d.key)}
                        accessibilityRole="checkbox"
                        accessibilityState={{ checked: active }}
                        style={[localStyles.chip, active && localStyles.chipActive]}
                      >
                        <Text style={[localStyles.chipText, active && localStyles.chipTextActive]}>{d.label}</Text>
                      </Pressable>
                    );
                  })}
                </View>
              </View>
            ) : null}

            {draft.type !== 'weekly' ? (
              <View style={{ marginTop: 12 }}>
                <Field
                  label="Start date (YYYY-MM-DD)"
                  placeholder="2026-12-24"
                  autoCapitalize="none"
                  value={draft.starts_on}
                  onChangeText={(t) => setDraft({ ...draft, starts_on: t })}
                />
                {draft.type === 'date_range' ? (
                  <Field
                    label="End date (optional)"
                    placeholder="2026-12-31"
                    autoCapitalize="none"
                    value={draft.ends_on}
                    onChangeText={(t) => setDraft({ ...draft, ends_on: t })}
                  />
                ) : null}
              </View>
            ) : null}

            <View style={localStyles.timeRow}>
              <View style={{ flex: 1 }}>
                <Field
                  label="Start time (HH:MM)"
                  placeholder="11:00"
                  autoCapitalize="none"
                  value={draft.starts_at}
                  onChangeText={(t) => setDraft({ ...draft, starts_at: t })}
                />
              </View>
              <View style={{ flex: 1 }}>
                <Field
                  label="End time (HH:MM)"
                  placeholder="14:00"
                  autoCapitalize="none"
                  value={draft.ends_at}
                  onChangeText={(t) => setDraft({ ...draft, ends_at: t })}
                />
              </View>
            </View>

            <Field
              label="Note (optional)"
              placeholder="Lunch only"
              value={draft.note}
              onChangeText={(t) => setDraft({ ...draft, note: t })}
              maxLength={200}
            />

            <View style={{ flexDirection: 'row', gap: 12, marginTop: 8 }}>
              <Button title="Cancel" variant="ghost" onPress={cancel} />
              <Button title={editingId === null ? 'Add' : 'Save'} onPress={save} loading={saving} />
            </View>
          </Card>
        ) : null}
      </ScrollView>
    </View>
  );
}

const localStyles = StyleSheet.create({
  header: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    marginBottom: 4,
  },
  sectionTitle: {
    fontSize: 16,
    fontWeight: '700',
    color: colors.text,
  },
  row: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: 12,
  },
  chipRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 8,
    marginTop: 8,
  },
  chip: {
    paddingHorizontal: 12,
    paddingVertical: 8,
    borderRadius: 999,
    borderWidth: StyleSheet.hairlineWidth,
    borderColor: colors.border,
    backgroundColor: '#fff',
  },
  chipActive: {
    borderColor: colors.primary,
    backgroundColor: `${colors.primary}1A`,
  },
  chipText: {
    color: colors.text,
    fontWeight: '600',
    fontSize: 13,
  },
  chipTextActive: {
    color: colors.primary,
  },
  timeRow: {
    flexDirection: 'row',
    gap: 12,
    marginTop: 4,
  },
});

export default AvailabilityWindowsEditor;
