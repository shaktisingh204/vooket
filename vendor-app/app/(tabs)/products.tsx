import React, { useState } from 'react';
import { Alert, FlatList, Pressable, RefreshControl, Switch, Text, TextInput, View } from 'react-native';
import { router } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Empty, Loading, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import type { MenuSection } from '@/lib/types';
import { menuSectionsApi } from '@/repositories/vendor';

/**
 * "General Inventory" — the vendor-facing menu entry point.
 *
 * Deliberately flat: two top CTAs (New category · New product), then one row
 * per category with a visibility switch and a delete button. Tap a row to
 * drill into its product list. The old search / stock filter / product-first
 * screen moved to `app/products-advanced.tsx` for power users.
 */
export default function ProductsTabScreen() {
  const qc = useQueryClient();
  const [showNew, setShowNew] = useState(false);
  const [newName, setNewName] = useState('');
  const sections = useQuery({ queryKey: ['menu-sections', 'list'], queryFn: () => menuSectionsApi.list() });

  const createMut = useMutation({
    mutationFn: () => menuSectionsApi.create({ name: newName.trim() }),
    onSuccess: () => {
      setNewName('');
      setShowNew(false);
      qc.invalidateQueries({ queryKey: ['menu-sections'] });
    },
    onError: (e) => Alert.alert('Could not add', errorMessage(e)),
  });

  const toggleMut = useMutation({
    mutationFn: ({ id, on }: { id: number; on: boolean }) => menuSectionsApi.update(id, { is_active: on }),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['menu-sections'] }),
    onError: (e) => Alert.alert('Could not change', errorMessage(e)),
  });

  const removeMut = useMutation({
    mutationFn: (id: number) => menuSectionsApi.remove(id, false),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['menu-sections'] }),
    onError: (e) => Alert.alert('Could not delete', errorMessage(e)),
  });

  const confirmRemove = (sec: MenuSection) =>
    Alert.alert(`Delete "${sec.name}"?`, 'Products in this category stay, they just leave this section.', [
      { text: 'Cancel', style: 'cancel' },
      { text: 'Delete', style: 'destructive', onPress: () => removeMut.mutate(sec.id) },
    ]);

  return (
    <Screen title="Add General Inventory">
      <View style={{ flexDirection: 'row', gap: 10, paddingHorizontal: 16, paddingTop: 8 }}>
        <Pressable
          onPress={() => setShowNew((v) => !v)}
          style={{ flex: 1, backgroundColor: '#1844c8', paddingVertical: 14, borderRadius: 10, alignItems: 'center' }}
          accessibilityRole="button"
        >
          <Text style={{ color: '#fff', fontWeight: '700' }}>Add New Category</Text>
        </Pressable>
        <Pressable
          onPress={() => router.push({ pathname: '/product/[id]', params: { id: 'new' } })}
          style={{ flex: 1, backgroundColor: '#1844c8', paddingVertical: 14, borderRadius: 10, alignItems: 'center' }}
          accessibilityRole="button"
        >
          <Text style={{ color: '#fff', fontWeight: '700' }}>Add Products</Text>
        </Pressable>
      </View>

      {showNew && (
        <View style={{ flexDirection: 'row', gap: 8, paddingHorizontal: 16, paddingTop: 12 }}>
          <TextInput
            value={newName}
            onChangeText={setNewName}
            placeholder="New category name"
            placeholderTextColor={colors.muted}
            style={[styles.input, { flex: 1 }]}
            autoFocus
          />
          <Button
            title="Save"
            onPress={() => newName.trim() && createMut.mutate()}
            disabled={!newName.trim() || createMut.isPending}
          />
        </View>
      )}

      {sections.isLoading ? (
        <Loading />
      ) : !sections.data || sections.data.length === 0 ? (
        <Empty text="No categories yet. Tap “Add New Category” to start." />
      ) : (
        <FlatList
          contentContainerStyle={{ paddingHorizontal: 16, paddingTop: 12, paddingBottom: 24 }}
          data={sections.data}
          keyExtractor={(s) => String(s.id)}
          ItemSeparatorComponent={() => <View style={{ height: 1, backgroundColor: '#f0f0ef', marginVertical: 2 }} />}
          refreshControl={
            <RefreshControl refreshing={sections.isFetching && !sections.isLoading} onRefresh={() => sections.refetch()} />
          }
          renderItem={({ item }) => (
            <Pressable
              onPress={() => router.push({ pathname: '/category/[id]', params: { id: String(item.id), name: item.name } })}
              style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 14 }}
              accessibilityRole="button"
              accessibilityLabel={`Open ${item.name}`}
            >
              <Text style={{ flex: 1, fontSize: 15, fontWeight: '600', color: colors.text }}>{item.name}</Text>
              <Switch
                value={!!item.is_active}
                onValueChange={(v) => toggleMut.mutate({ id: item.id, on: v })}
                trackColor={{ false: '#d8d6d2', true: '#2ea043' }}
                thumbColor="#fff"
              />
              <Pressable
                onPress={() => confirmRemove(item)}
                hitSlop={8}
                style={{ marginLeft: 14, padding: 4 }}
                accessibilityRole="button"
                accessibilityLabel={`Delete ${item.name}`}
              >
                <Ionicons name="trash-outline" size={22} color="#e24a3a" />
              </Pressable>
            </Pressable>
          )}
        />
      )}
    </Screen>
  );
}
