import React, { useEffect, useState } from 'react';
import { Alert, KeyboardAvoidingView, Platform, Pressable, RefreshControl, ScrollView, Switch, Text, TextInput, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Badge, Button, Card, Empty, Loading, Screen, Segmented, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import type { MenuSection } from '@/lib/types';
import { menuSectionsApi } from '@/repositories/vendor';
import { useAuthStore, usesPickPackFlow } from '@/store/authStore';

type Tab = 'sections' | 'listing';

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

/**
 * Menu sections (the vendor's own categories): create, rename, show/hide,
 * reorder, delete and restore; plus which platform categories the store is
 * listed under. Owners and dark store staff both manage these; the server
 * enforces the vendor_categories permissions and store scoping.
 */
export default function CategoriesScreen() {
  const qc = useQueryClient();
  const user = useAuthStore((s) => s.user);
  const grocery = usesPickPackFlow(user);
  const [tab, setTab] = useState<Tab>('sections');
  const [showDeleted, setShowDeleted] = useState(false);
  const [newName, setNewName] = useState('');
  const [editingId, setEditingId] = useState<number | null>(null);
  const [editName, setEditName] = useState('');
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [order, setOrder] = useState<MenuSection[]>([]);

  const sections = useQuery({ queryKey: ['menu-sections', 'list'], queryFn: () => menuSectionsApi.list() });
  const deleted = useQuery({ queryKey: ['menu-sections', 'trashed'], queryFn: () => menuSectionsApi.list(true), enabled: showDeleted });
  const platform = useQuery({ queryKey: ['menu-sections', 'platform'], queryFn: menuSectionsApi.platform, enabled: tab === 'listing' });
  const [selected, setSelected] = useState<number[] | null>(null);

  useEffect(() => {
    if (sections.data) setOrder(sections.data);
  }, [sections.data]);

  useEffect(() => {
    if (platform.data && selected === null) setSelected(platform.data.selected_category_ids);
  }, [platform.data, selected]);

  const refresh = () => {
    qc.invalidateQueries({ queryKey: ['menu-sections'] });
    qc.invalidateQueries({ queryKey: ['products'] });
  };

  const run = async (key: string, fn: () => Promise<unknown>) => {
    setBusy(key);
    setError(null);
    try {
      await fn();
      refresh();
      return true;
    } catch (e) {
      setError(errorMessage(e));
      return false;
    } finally {
      setBusy(null);
    }
  };

  const create = async () => {
    const name = newName.trim();
    if (!name) {
      setError('Enter a section name.');
      return;
    }
    const ok = await run('create', () => menuSectionsApi.create({ name, sort_order: order.length }));
    if (ok) setNewName('');
  };

  const rename = async (section: MenuSection) => {
    const name = editName.trim();
    if (!name) {
      setError('Enter a section name.');
      return;
    }
    const ok = name === section.name ? true : await run(`rename-${section.id}`, () => menuSectionsApi.update(section.id, { name }));
    if (ok) setEditingId(null);
  };

  const move = async (index: number, delta: number) => {
    const target = index + delta;
    if (target < 0 || target >= order.length) return;
    const next = [...order];
    [next[index], next[target]] = [next[target], next[index]];
    const previous = order;
    setOrder(next);
    const ok = await run('reorder', () => menuSectionsApi.reorder(next.map((s, i) => ({ id: s.id, sort_order: i }))));
    if (!ok) setOrder(previous);
  };

  const remove = (section: MenuSection) => {
    const count = section.products_count ?? 0;
    Alert.alert(
      `Delete "${section.name}"?`,
      count > 0
        ? `${count} product(s) are in this section. They stay on sale but will no longer have a section. You can restore the section from "Show deleted".`
        : 'Any products in it stay on sale without a section. You can restore it later from "Show deleted".',
      [
        { text: 'Cancel', style: 'cancel' },
        // Always keep the products (force): the count shown may be stale.
        { text: 'Delete', style: 'destructive', onPress: () => void run(`delete-${section.id}`, () => menuSectionsApi.remove(section.id, true)) },
      ],
    );
  };

  const savePlatform = () => {
    if (!selected) return;
    void run('platform', () => menuSectionsApi.syncPlatform(selected)).then((ok) => {
      if (ok) Alert.alert('Saved', 'Your store listing categories were updated.');
    });
  };

  const sectionLabel = grocery ? 'aisle' : 'menu section';

  return (
    <Screen title={grocery ? 'Aisles & categories' : 'Menu sections'} back>
      <Segmented<Tab>
        options={[
          { key: 'sections', label: grocery ? 'Aisles' : 'Sections' },
          { key: 'listing', label: 'Listed under' },
        ]}
        value={tab}
        onChange={setTab}
      />
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView
          contentContainerStyle={styles.content}
          keyboardShouldPersistTaps="handled"
          refreshControl={<RefreshControl refreshing={false} onRefresh={refresh} />}
        >
          {error ? <Text style={styles.error}>{error}</Text> : null}

          {tab === 'sections' ? (
            <>
              <Text style={[styles.muted, { marginBottom: 12 }]}>
                {grocery
                  ? 'Aisles organise your catalogue in this app. Customers browse by the categories under "Listed under".'
                  : 'Customers see your menu in these sections, in this order. Inactive sections are hidden as headings; their dishes move to "More items".'}
              </Text>
              <Card>
                <Text style={styles.h2}>Add a {sectionLabel}</Text>
                <View style={{ flexDirection: 'row', gap: 10, alignItems: 'center' }}>
                  <TextInput
                    value={newName}
                    onChangeText={setNewName}
                    placeholder={grocery ? 'e.g. Dairy & eggs' : 'e.g. Starters'}
                    placeholderTextColor="#9ca3af"
                    maxLength={120}
                    style={[styles.input, { flex: 1 }]}
                    onSubmitEditing={create}
                    returnKeyType="done"
                    accessibilityLabel="New section name"
                  />
                  <Button title="Add" onPress={create} loading={busy === 'create'} />
                </View>
              </Card>

              {sections.isLoading ? (
                <Loading />
              ) : sections.isError ? (
                <Empty text={errorMessage(sections.error)} onRetry={() => sections.refetch()} />
              ) : order.length === 0 ? (
                <Text style={[styles.muted, { textAlign: 'center', marginVertical: 16 }]}>
                  No {sectionLabel}s yet. Group your products so they are easier to manage.
                </Text>
              ) : (
                order.map((s, index) => (
                  <Card key={s.id}>
                    {editingId === s.id ? (
                      <View style={{ flexDirection: 'row', gap: 8, alignItems: 'center' }}>
                        <TextInput
                          value={editName}
                          onChangeText={setEditName}
                          autoFocus
                          maxLength={120}
                          style={[styles.input, { flex: 1 }]}
                          onSubmitEditing={() => rename(s)}
                          accessibilityLabel="Section name"
                        />
                        <IconButton name="checkmark-circle" label="Save name" color={colors.success} onPress={() => rename(s)} disabled={busy === `rename-${s.id}`} />
                        <IconButton name="close-circle" label="Cancel rename" onPress={() => setEditingId(null)} />
                      </View>
                    ) : (
                      <View style={{ flexDirection: 'row', alignItems: 'center', gap: 6 }}>
                        <View style={{ flex: 1 }}>
                          <Text style={styles.bold} numberOfLines={1}>
                            {s.name}
                          </Text>
                          <View style={{ flexDirection: 'row', gap: 6, marginTop: 4 }}>
                            <Text style={[styles.muted, { fontSize: 12 }]}>{s.products_count ?? 0} products</Text>
                            {!s.is_active ? <Badge text="Inactive" color={colors.warn} /> : null}
                          </View>
                        </View>
                        <IconButton name="arrow-up" label={`Move ${s.name} up`} onPress={() => move(index, -1)} disabled={index === 0 || busy === 'reorder'} />
                        <IconButton
                          name="arrow-down"
                          label={`Move ${s.name} down`}
                          onPress={() => move(index, 1)}
                          disabled={index === order.length - 1 || busy === 'reorder'}
                        />
                        <IconButton
                          name="create-outline"
                          label={`Rename ${s.name}`}
                          onPress={() => {
                            setEditingId(s.id);
                            setEditName(s.name);
                          }}
                        />
                        <IconButton name="trash-outline" label={`Delete ${s.name}`} color={colors.primary} onPress={() => remove(s)} disabled={busy === `delete-${s.id}`} />
                      </View>
                    )}
                    <View style={[styles.row, { alignItems: 'center', marginTop: 8 }]}>
                      <Text style={[styles.muted, { fontSize: 13 }]}>Active</Text>
                      <Switch
                        value={s.is_active}
                        disabled={busy === `toggle-${s.id}`}
                        onValueChange={(is_active) => void run(`toggle-${s.id}`, () => menuSectionsApi.update(s.id, { is_active }))}
                        trackColor={{ true: colors.success, false: '#d1d5db' }}
                        accessibilityLabel={`${s.name} active`}
                      />
                    </View>
                  </Card>
                ))
              )}

              <Button
                title={showDeleted ? 'Hide deleted' : 'Show deleted'}
                variant="ghost"
                onPress={() => setShowDeleted((v) => !v)}
              />
              {showDeleted ? (
                deleted.isLoading ? (
                  <Loading />
                ) : (deleted.data ?? []).length === 0 ? (
                  <Text style={[styles.muted, { textAlign: 'center' }]}>Nothing deleted.</Text>
                ) : (
                  (deleted.data ?? []).map((s) => (
                    <Card key={s.id} style={{ flexDirection: 'row', alignItems: 'center' }}>
                      <Text style={[styles.text, { flex: 1 }]}>{s.name}</Text>
                      <Button title="Restore" variant="secondary" loading={busy === `restore-${s.id}`} onPress={() => void run(`restore-${s.id}`, () => menuSectionsApi.restore(s.id))} />
                    </Card>
                  ))
                )
              ) : null}
            </>
          ) : platform.isLoading ? (
            <Loading />
          ) : platform.isError ? (
            <Empty text={errorMessage(platform.error)} onRetry={() => platform.refetch()} />
          ) : (
            <>
              <Text style={[styles.muted, { marginBottom: 12 }]}>
                Choose the {grocery ? 'categories' : 'cuisines and categories'} customers can find your store under
                {platform.data?.outlet?.name ? ` (${platform.data.outlet.name})` : ''}.
              </Text>
              <Card>
                <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
                  {(platform.data?.categories ?? [])
                    .filter((c) => c.is_active !== false)
                    .map((c) => {
                      const on = (selected ?? []).includes(c.id);
                      return (
                        <Pressable
                          key={c.id}
                          accessibilityRole="checkbox"
                          accessibilityState={{ checked: on }}
                          onPress={() => setSelected((cur) => (on ? (cur ?? []).filter((x) => x !== c.id) : [...(cur ?? []), c.id]))}
                        >
                          <Badge text={on ? `✓ ${c.name}` : c.name} color={on ? colors.primary : colors.muted} />
                        </Pressable>
                      );
                    })}
                </View>
              </Card>
              <Button title="Save listing" onPress={savePlatform} loading={busy === 'platform'} disabled={!selected} />
            </>
          )}
        </ScrollView>
      </KeyboardAvoidingView>
    </Screen>
  );
}
