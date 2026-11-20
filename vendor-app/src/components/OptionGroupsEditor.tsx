import React from 'react';
import { Pressable, Switch, Text, TextInput, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { Button, Card, colors, styles } from '@/components/ui';
import type { ProductOptionGroup } from '@/lib/types';
import { customerPriceFor, type VendorMarkupInfo } from '@/lib/markup';

/**
 * Size / variant and add-on groups for a product, edited in place and sent
 * as `option_groups` with the product save (server: ProductOptionService).
 *
 * - "Choose one" groups (sizes, portions): the chosen option's price replaces
 *   the base price when it is above zero.
 * - "Choose many" groups (add-ons, toppings): every chosen option's price is
 *   added on top.
 */

export type SelectionKind = 'SINGLE' | 'MULTIPLE';

export type OptionDraft = { key: string; id?: number; name: string; price: string; is_available: boolean };

export type OptionGroupDraft = {
  key: string;
  id?: number;
  name: string;
  selection_type: SelectionKind;
  is_required: boolean;
  is_active: boolean;
  min_select: string;
  max_select: string;
  options: OptionDraft[];
};

let seq = 0;
const nextKey = () => `k${Date.now().toString(36)}${(seq++).toString(36)}`;

const newOption = (name = '', price = '0'): OptionDraft => ({ key: nextKey(), name, price, is_available: true });

export const newSizeGroup = (): OptionGroupDraft => ({
  key: nextKey(),
  name: 'Size',
  selection_type: 'SINGLE',
  is_required: true,
  is_active: true,
  min_select: '1',
  max_select: '1',
  options: [newOption('Regular'), newOption('Large')],
});

export const newAddOnGroup = (): OptionGroupDraft => ({
  key: nextKey(),
  name: 'Add-ons',
  selection_type: 'MULTIPLE',
  is_required: false,
  is_active: true,
  min_select: '0',
  max_select: '3',
  options: [newOption(), newOption()],
});

/** Server groups → editable drafts. */
export function toGroupDrafts(groups: ProductOptionGroup[] | undefined | null): OptionGroupDraft[] {
  return [...(groups ?? [])]
    .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0))
    .map((g) => {
      const multi =
        g.is_multi_select === true || g.type === 'checkbox' || (g.selection_type ?? '').toUpperCase() === 'MULTIPLE';
      return {
        key: nextKey(),
        id: g.id,
        name: g.name,
        selection_type: multi ? 'MULTIPLE' : 'SINGLE',
        is_required: !!g.is_required,
        is_active: g.is_active !== false,
        min_select: String(g.min_select ?? (g.is_required ? 1 : 0)),
        max_select: String(multi ? g.max_select || Math.max((g.values ?? []).length, 1) : 1),
        options: [...(g.values ?? [])]
          .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0))
          .map((v) => ({
            key: nextKey(),
            id: v.id,
            name: v.name,
            price: String(Number(v.vendor_price_adjustment ?? v.price_adjustment ?? 0)),
            is_available: v.is_available !== false,
          })),
      };
    });
}

/** Returns a user-facing problem with the drafts, or null when they can be saved. */
export function validateGroups(groups: OptionGroupDraft[]): string | null {
  // Checkout uses only the first priced "choose one" group to replace the
  // item price; prices in a second one would silently be ignored.
  const pricedSingles = groups.filter(
    (g) => g.selection_type === 'SINGLE' && g.options.some((o) => o.name.trim() && Number(o.price || 0) > 0),
  );
  if (pricedSingles.length > 1) {
    return `Only one "choose one" group can have prices (now: ${pricedSingles
      .map((g) => `"${g.name.trim()}"`)
      .join(', ')}). Set the other group's prices to 0, or make it a "choose many" add-on group to charge extra.`;
  }
  const names = new Set<string>();
  for (const g of groups) {
    const name = g.name.trim();
    if (!name) return 'Every option group needs a name.';
    if (names.has(name.toLowerCase())) return `Two option groups are called "${name}".`;
    names.add(name.toLowerCase());
    const options = g.options.filter((o) => o.name.trim());
    if (options.length === 0) return `Add at least one option to "${name}".`;
    const optionNames = new Set<string>();
    for (const o of options) {
      const price = Number(o.price || 0);
      if (!Number.isFinite(price) || price < 0) return `Enter a valid price for "${o.name.trim()}" in "${name}".`;
      const lower = o.name.trim().toLowerCase();
      if (optionNames.has(lower)) return `"${o.name.trim()}" appears twice in "${name}".`;
      optionNames.add(lower);
    }
    if (g.selection_type === 'MULTIPLE') {
      const min = Number(g.min_select || 0);
      const max = Number(g.max_select || 0);
      if (!Number.isInteger(min) || min < 0) return `Enter a valid minimum for "${name}".`;
      if (!Number.isInteger(max) || max < 1) return `"${name}" must allow at least 1 choice.`;
      if (max < min) return `In "${name}" the maximum cannot be lower than the minimum.`;
      if (options.length < min) return `"${name}" needs at least ${min} options.`;
    }
  }
  return null;
}

/** Drafts → the `option_groups` payload the vendor product endpoints accept. */
export function buildOptionGroupsPayload(groups: OptionGroupDraft[]) {
  return groups.map((g, index) => {
    const single = g.selection_type === 'SINGLE';
    const min = single ? (g.is_required ? 1 : 0) : Math.max(0, Number(g.min_select || 0));
    const max = single ? 1 : Math.max(Number(g.max_select || 1), min, 1);
    return {
      ...(g.id ? { id: g.id } : {}),
      name: g.name.trim(),
      selection_type: g.selection_type,
      is_required: single ? g.is_required : min >= 1,
      is_active: g.is_active,
      min_select: min,
      max_select: max,
      sort_order: index + 1,
      options: g.options
        .filter((o) => o.name.trim())
        .map((o, i) => ({
          ...(o.id ? { id: o.id } : {}),
          name: o.name.trim(),
          vendor_price: Number(o.price || 0),
          is_available: o.is_available,
          sort_order: i + 1,
        })),
    };
  });
}

function IconButton({
  name,
  label,
  onPress,
  disabled,
  color = colors.muted,
}: {
  name: React.ComponentProps<typeof Ionicons>['name'];
  label: string;
  onPress: () => void;
  disabled?: boolean;
  color?: string;
}) {
  return (
    <Pressable
      onPress={onPress}
      disabled={disabled}
      accessibilityRole="button"
      accessibilityLabel={label}
      hitSlop={8}
      style={{ padding: 4, opacity: disabled ? 0.3 : 1 }}
    >
      <Ionicons name={name} size={20} color={color} />
    </Pressable>
  );
}

const smallInput = [styles.input, { paddingVertical: 8, fontSize: 14 }];

export function OptionGroupsEditor({
  groups,
  onChange,
  markup,
}: {
  groups: OptionGroupDraft[];
  onChange: (groups: OptionGroupDraft[]) => void;
  /** Platform markup, for the read-only customer price next to each option. */
  markup?: VendorMarkupInfo | null;
}) {
  const patchGroup = (index: number, patch: Partial<OptionGroupDraft>) =>
    onChange(groups.map((g, i) => (i === index ? { ...g, ...patch } : g)));

  const patchOption = (gIndex: number, oIndex: number, patch: Partial<OptionDraft>) =>
    patchGroup(gIndex, { options: groups[gIndex].options.map((o, i) => (i === oIndex ? { ...o, ...patch } : o)) });

  const move = (index: number, delta: number) => {
    const target = index + delta;
    if (target < 0 || target >= groups.length) return;
    const next = [...groups];
    [next[index], next[target]] = [next[target], next[index]];
    onChange(next);
  };

  return (
    <View>
      {groups.length === 0 ? (
        <Text style={[styles.muted, { marginBottom: 10 }]}>
          No sizes or add-ons. Customers order this item at its base price.
        </Text>
      ) : null}
      {groups.map((g, gIndex) => {
        const single = g.selection_type === 'SINGLE';
        return (
          <Card key={g.key} style={{ backgroundColor: '#fbfaf8' }}>
            <View style={{ flexDirection: 'row', alignItems: 'center', gap: 6, marginBottom: 8 }}>
              <TextInput
                value={g.name}
                onChangeText={(name) => patchGroup(gIndex, { name })}
                placeholder="Group name, e.g. Size"
                placeholderTextColor="#9ca3af"
                style={[...smallInput, { flex: 1, fontWeight: '700' }]}
                accessibilityLabel="Option group name"
              />
              <IconButton name="arrow-up" label="Move group up" onPress={() => move(gIndex, -1)} disabled={gIndex === 0} />
              <IconButton
                name="arrow-down"
                label="Move group down"
                onPress={() => move(gIndex, 1)}
                disabled={gIndex === groups.length - 1}
              />
              <IconButton
                name="trash-outline"
                label={`Delete group ${g.name}`}
                color={colors.primary}
                onPress={() => onChange(groups.filter((_, i) => i !== gIndex))}
              />
            </View>
            <View style={{ flexDirection: 'row', gap: 8, marginBottom: 8 }}>
              {(
                [
                  { key: 'SINGLE', label: 'Choose one (size)' },
                  { key: 'MULTIPLE', label: 'Choose many (add-on)' },
                ] as const
              ).map((opt) => {
                const active = g.selection_type === opt.key;
                return (
                  <Pressable
                    key={opt.key}
                    accessibilityRole="radio"
                    accessibilityState={{ selected: active }}
                    onPress={() =>
                      active
                        ? undefined
                        : patchGroup(gIndex, {
                            selection_type: opt.key,
                            is_required: opt.key === 'SINGLE',
                            min_select: opt.key === 'SINGLE' ? '1' : '0',
                            max_select: opt.key === 'SINGLE' ? '1' : String(Math.max(g.options.length, 1)),
                          })
                    }
                    style={{
                      flex: 1,
                      paddingVertical: 8,
                      borderRadius: 8,
                      alignItems: 'center',
                      borderWidth: 1,
                      borderColor: active ? colors.primary : colors.border,
                      backgroundColor: active ? `${colors.primary}12` : '#fff',
                    }}
                  >
                    <Text style={{ fontSize: 13, fontWeight: '700', color: active ? colors.primary : colors.muted }}>{opt.label}</Text>
                  </Pressable>
                );
              })}
            </View>
            <Text style={[styles.muted, { fontSize: 12, marginBottom: 8 }]}>
              {single
                ? 'The chosen option’s price replaces the item price (leave 0 to keep the item price).'
                : 'Each chosen option’s price is added to the item price.'}
            </Text>
            {single ? (
              <View style={[styles.row, { alignItems: 'center', marginBottom: 6 }]}>
                <Text style={styles.text}>Customer must choose one</Text>
                <Switch
                  value={g.is_required}
                  onValueChange={(is_required) => patchGroup(gIndex, { is_required })}
                  trackColor={{ true: colors.success, false: '#d1d5db' }}
                />
              </View>
            ) : (
              <View style={{ flexDirection: 'row', gap: 10, marginBottom: 6 }}>
                <View style={{ flex: 1 }}>
                  <Text style={styles.label}>Min choices</Text>
                  <TextInput
                    value={g.min_select}
                    onChangeText={(min_select) => patchGroup(gIndex, { min_select: min_select.replace(/[^0-9]/g, '') })}
                    keyboardType="number-pad"
                    style={smallInput}
                    accessibilityLabel="Minimum choices"
                  />
                </View>
                <View style={{ flex: 1 }}>
                  <Text style={styles.label}>Max choices</Text>
                  <TextInput
                    value={g.max_select}
                    onChangeText={(max_select) => patchGroup(gIndex, { max_select: max_select.replace(/[^0-9]/g, '') })}
                    keyboardType="number-pad"
                    style={smallInput}
                    accessibilityLabel="Maximum choices"
                  />
                </View>
              </View>
            )}
            <View style={[styles.row, { alignItems: 'center', marginBottom: 8 }]}>
              <Text style={styles.text}>Show this group to customers</Text>
              <Switch
                value={g.is_active}
                onValueChange={(is_active) => patchGroup(gIndex, { is_active })}
                trackColor={{ true: colors.success, false: '#d1d5db' }}
              />
            </View>

            {g.options.map((o, oIndex) => (
              <View key={o.key} style={{ flexDirection: 'row', alignItems: 'center', gap: 6, marginBottom: 8 }}>
                <TextInput
                  value={o.name}
                  onChangeText={(name) => patchOption(gIndex, oIndex, { name })}
                  placeholder={single ? 'e.g. Large' : 'e.g. Extra cheese'}
                  placeholderTextColor="#9ca3af"
                  style={[...smallInput, { flex: 1 }]}
                  accessibilityLabel="Option name"
                />
                <TextInput
                  value={o.price}
                  onChangeText={(price) => patchOption(gIndex, oIndex, { price: price.replace(/[^0-9.]/g, '') })}
                  keyboardType="decimal-pad"
                  placeholder="₹"
                  placeholderTextColor="#9ca3af"
                  style={[...smallInput, { width: 76 }]}
                  accessibilityLabel={`Price for ${o.name || 'option'}`}
                />
                {markup?.enabled ? (
                  <Text style={{ fontSize: 11, color: colors.muted, width: 52 }} accessibilityLabel={`Customer price for ${o.name || 'option'}`}>
                    ₹{customerPriceFor(o.price || '0', markup) ?? '—'}
                  </Text>
                ) : null}
                <Switch
                  value={o.is_available}
                  onValueChange={(is_available) => patchOption(gIndex, oIndex, { is_available })}
                  trackColor={{ true: colors.success, false: '#d1d5db' }}
                  accessibilityLabel={`${o.name || 'Option'} available`}
                />
                <IconButton
                  name="close-circle"
                  label={`Remove ${o.name || 'option'}`}
                  onPress={() => patchGroup(gIndex, { options: g.options.filter((_, i) => i !== oIndex) })}
                />
              </View>
            ))}
            <Pressable
              onPress={() => patchGroup(gIndex, { options: [...g.options, newOption()] })}
              accessibilityRole="button"
              style={{ flexDirection: 'row', alignItems: 'center', gap: 6, paddingVertical: 6 }}
            >
              <Ionicons name="add" size={18} color={colors.primary} />
              <Text style={{ color: colors.primary, fontWeight: '700' }}>Add option</Text>
            </Pressable>
          </Card>
        );
      })}
      <View style={{ flexDirection: 'row', gap: 10 }}>
        <Button title="+ Size group" variant="secondary" style={{ flex: 1 }} onPress={() => onChange([...groups, newSizeGroup()])} />
        <Button title="+ Add-on group" variant="secondary" style={{ flex: 1 }} onPress={() => onChange([...groups, newAddOnGroup()])} />
      </View>
    </View>
  );
}
