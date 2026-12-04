import React from 'react';
import { Alert, FlatList, Image, Pressable, RefreshControl, Switch, Text, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Empty, Loading, Screen, colors } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { money } from '@/lib/orderStatus';
import type { VendorProduct } from '@/lib/types';
import { productsApi } from '@/repositories/vendor';

/**
 * Simple product list for one vendor-owned category (vendor_categories.id).
 *
 * Mirrors the reference flow: image + name + price, three quick-action pills
 * (quantity / add-ons / timings), on/off switch and a delete. The full editor
 * sits behind the edit icon in the header. Everything else — detailed add-on
 * groups, inventory thresholds, markup — opens from `/product/[id]`.
 */
export default function CategoryProductsScreen() {
  const { id, name } = useLocalSearchParams<{ id: string; name?: string }>();
  const categoryId = Number(id);
  const qc = useQueryClient();

  // The list endpoint doesn't filter by vendor_category_id, so we page through
  // and slice in-memory. Simple enough for a single category's menu size.
  const q = useQuery({
    queryKey: ['products', 'by-vendor-cat', categoryId],
    queryFn: async () => {
      const all: VendorProduct[] = [];
      let page = 1;
      // eslint-disable-next-line no-constant-condition
      while (true) {
        const res = await productsApi.list({ page, per_page: 60 });
        all.push(...res.data);
        if (res.current_page >= res.last_page) break;
        page += 1;
        if (page > 10) break;
      }
      return all.filter((p) => p.vendor_category_id === categoryId);
    },
    enabled: Number.isFinite(categoryId) && categoryId > 0,
  });

  const toggleMut = useMutation({
    mutationFn: ({ id, on }: { id: number; on: boolean }) => productsApi.toggle(id, on),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['products'] }),
    onError: (e) => Alert.alert('Could not change', errorMessage(e)),
  });

  const removeMut = useMutation({
    mutationFn: (id: number) => productsApi.remove(id),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['products'] }),
    onError: (e) => Alert.alert('Could not delete', errorMessage(e)),
  });

  const confirmRemove = (p: VendorProduct) =>
    Alert.alert(`Delete "${p.name}"?`, 'This hides it from customers. Past orders keep the item.', [
      { text: 'Cancel', style: 'cancel' },
      { text: 'Delete', style: 'destructive', onPress: () => removeMut.mutate(p.id) },
    ]);

  return (
    <Screen
      title={name || 'Category'}
      back
      right={
        <Pressable
          onPress={() => router.push({ pathname: '/product/[id]', params: { id: 'new', vendor_category_id: String(categoryId) } })}
          hitSlop={8}
          accessibilityRole="button"
          accessibilityLabel="Add product"
        >
          <Ionicons name="create-outline" size={22} color={colors.text} />
        </Pressable>
      }
    >
      <Text style={{ paddingHorizontal: 16, paddingTop: 6, fontSize: 12, color: colors.muted }}>Category</Text>

      {q.isLoading ? (
        <Loading />
      ) : !q.data || q.data.length === 0 ? (
        <Empty
          text="No products in this category yet."
          onRetry={undefined}
        />
      ) : (
        <FlatList
          contentContainerStyle={{ paddingHorizontal: 12, paddingTop: 10, paddingBottom: 24, gap: 10 }}
          data={q.data}
          keyExtractor={(p) => String(p.id)}
          refreshControl={<RefreshControl refreshing={q.isFetching && !q.isLoading} onRefresh={() => q.refetch()} />}
          renderItem={({ item }) => <ProductRow product={item} onToggle={(on) => toggleMut.mutate({ id: item.id, on })} onDelete={() => confirmRemove(item)} />}
        />
      )}

      <View style={{ paddingHorizontal: 16, paddingBottom: 16 }}>
        <Button
          title="Add new product in this category"
          onPress={() => router.push({ pathname: '/product/[id]', params: { id: 'new', vendor_category_id: String(categoryId) } })}
        />
      </View>
    </Screen>
  );
}

function ProductRow({ product, onToggle, onDelete }: { product: VendorProduct; onToggle: (on: boolean) => void; onDelete: () => void }) {
  const open = (tab?: 'quantity' | 'addons' | 'timings') =>
    router.push({ pathname: '/product/[id]', params: { id: String(product.id), ...(tab ? { tab } : {}) } });

  return (
    <View style={{ flexDirection: 'row', alignItems: 'center', backgroundColor: '#fff', borderRadius: 14, padding: 10, borderWidth: 1, borderColor: '#efece7' }}>
      <Pressable onPress={() => open()} accessibilityLabel={`Edit ${product.name}`}>
        {product.image ? (
          <Image source={{ uri: product.image }} style={{ width: 64, height: 64, borderRadius: 12 }} />
        ) : (
          <View style={{ width: 64, height: 64, borderRadius: 12, backgroundColor: '#f3f0ea', alignItems: 'center', justifyContent: 'center' }}>
            <Ionicons name="fast-food-outline" size={28} color="#9c948a" />
          </View>
        )}
      </Pressable>

      <View style={{ flex: 1, paddingHorizontal: 12 }}>
        <Pressable onPress={() => open()}>
          <Text style={{ fontSize: 15, fontWeight: '700', color: colors.text }} numberOfLines={1}>{product.name}</Text>
          <Text style={{ fontSize: 14, color: '#1e9f3a', fontWeight: '700', marginTop: 2 }}>₹ {money(product.price)}</Text>
        </Pressable>
        <View style={{ flexDirection: 'row', gap: 6, marginTop: 8 }}>
          <Pill label="ADD QUANTITY" onPress={() => open('quantity')} />
          <Pill label="ADD ONS" onPress={() => open('addons')} />
          <Pill label="ADD TIMINGS" onPress={() => open('timings')} />
        </View>
      </View>

      <View style={{ alignItems: 'center', gap: 10 }}>
        <Switch
          value={!!product.manual_available}
          onValueChange={onToggle}
          trackColor={{ false: '#d8d6d2', true: '#2ea043' }}
          thumbColor="#fff"
        />
        <Pressable
          onPress={onDelete}
          hitSlop={6}
          accessibilityRole="button"
          accessibilityLabel={`Delete ${product.name}`}
        >
          <Ionicons name="trash-outline" size={20} color="#e24a3a" />
        </Pressable>
      </View>
    </View>
  );
}

function Pill({ label, onPress }: { label: string; onPress: () => void }) {
  return (
    <Pressable
      onPress={onPress}
      style={{ paddingHorizontal: 8, paddingVertical: 4, borderRadius: 6, borderWidth: 1, borderColor: '#4f6bd6' }}
      accessibilityRole="button"
    >
      <Text style={{ fontSize: 10, fontWeight: '700', color: '#4f6bd6', letterSpacing: 0.3 }}>{label}</Text>
    </Pressable>
  );
}
