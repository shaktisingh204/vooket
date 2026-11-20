import React, { useEffect, useState } from 'react';
import { ActivityIndicator, FlatList, Image, Pressable, RefreshControl, Switch, Text, TextInput, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useInfiniteQuery, useMutation, useQueryClient, type InfiniteData } from '@tanstack/react-query';
import { Badge, Card, Empty, Loading, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { money } from '@/lib/orderStatus';
import { stockState } from '@/lib/stock';
import type { Paginated, VendorProduct } from '@/lib/types';
import { productsApi } from '@/repositories/vendor';
import { useAuthStore, usesPickPackFlow } from '@/store/authStore';

export default function ProductsScreen() {
  const [search, setSearch] = useState('');
  const [term, setTerm] = useState('');
  const qc = useQueryClient();
  const user = useAuthStore((s) => s.user);
  const grocery = usesPickPackFlow(user);
  // Low-stock / sold-out filter; the dashboard tiles open this tab with ?stock=.
  const params = useLocalSearchParams<{ stock?: string }>();
  const [stockFilter, setStockFilter] = useState<'all' | 'low' | 'out'>('all');
  useEffect(() => {
    if (params.stock !== 'low' && params.stock !== 'out') return;
    setStockFilter(params.stock);
    // Consume the param so tapping the same dashboard tile again re-applies it
    // after the vendor switched chips here.
    router.setParams({ stock: undefined });
  }, [params.stock]);
  const key = ['products', term, stockFilter];

  const q = useInfiniteQuery({
    queryKey: key,
    queryFn: ({ pageParam }) => productsApi.list({ page: pageParam, search: term || null, per_page: 30, stock: stockFilter === 'all' ? null : stockFilter }),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.current_page < last.last_page ? last.current_page + 1 : undefined),
  });

  // The switch shows (and sets) the vendor's manual flag, never the
  // effective is_available: a sold-out product is still "on" by hand and
  // comes back by itself once restocked.
  const toggle = useMutation({
    mutationFn: ({ product, available }: { product: VendorProduct; available: boolean }) =>
      productsApi.toggle(product.id, available),
    onMutate: async ({ product, available }) => {
      qc.setQueryData<InfiniteData<Paginated<VendorProduct>>>(key, (old) =>
        old
          ? {
              ...old,
              pages: old.pages.map((pg) => ({
                ...pg,
                data: pg.data.map((x) =>
                  x.id === product.id
                    ? { ...x, manual_available: available, is_available: available && (x.in_stock ?? true) }
                    : x,
                ),
              })),
            }
          : old,
      );
    },
    onSettled: () => qc.invalidateQueries({ queryKey: ['products'] }),
  });

  const items = (q.data?.pages ?? []).flatMap((p) => p.data);

  return (
    <Screen
      title={grocery ? 'Products' : 'Menu'}
      right={
        // Owners and dark store staff both run the catalogue (server-scoped).
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 14 }}>
          <Pressable onPress={() => router.push('/categories')} accessibilityLabel={grocery ? 'Aisles and categories' : 'Menu sections'} hitSlop={10}>
            <Ionicons name="albums-outline" size={24} color={colors.text} />
          </Pressable>
          <Pressable onPress={() => router.push('/product/new')} accessibilityLabel="Add product" hitSlop={10}>
            <Ionicons name="add-circle" size={28} color={colors.primary} />
          </Pressable>
        </View>
      }
    >
      <View style={{ paddingHorizontal: 16, paddingTop: 12 }}>
        <TextInput
          value={search}
          onChangeText={setSearch}
          onSubmitEditing={() => setTerm(search.trim())}
          onEndEditing={() => setTerm(search.trim())}
          placeholder="Search products"
          returnKeyType="search"
          style={styles.input}
          placeholderTextColor="#9ca3af"
        />
        <View style={{ flexDirection: 'row', gap: 8, marginTop: 10 }} accessibilityRole="tablist">
          {(
            [
              ['all', 'All'],
              ['low', 'Low stock'],
              ['out', 'Sold out'],
            ] as const
          ).map(([k, label]) => (
            <Pressable
              key={k}
              onPress={() => setStockFilter(k)}
              accessibilityRole="tab"
              accessibilityState={{ selected: stockFilter === k }}
              style={{
                paddingHorizontal: 12,
                paddingVertical: 6,
                borderRadius: 999,
                borderWidth: 1,
                borderColor: stockFilter === k ? colors.primary : colors.border,
                backgroundColor: stockFilter === k ? `${colors.primary}14` : '#fff',
              }}
            >
              <Text style={{ fontWeight: '600', color: stockFilter === k ? colors.primary : colors.muted }}>{label}</Text>
            </Pressable>
          ))}
        </View>
      </View>
      {toggle.isError ? <Text style={[styles.error, { marginHorizontal: 16, marginTop: 8 }]}>{errorMessage(toggle.error)}</Text> : null}
      {q.isLoading ? (
        <Loading />
      ) : q.isError ? (
        <Empty text={errorMessage(q.error)} onRetry={() => q.refetch()} />
      ) : (
        <FlatList
          data={items}
          keyExtractor={(p) => String(p.id)}
          contentContainerStyle={[styles.content, items.length === 0 && { flex: 1 }]}
          refreshControl={<RefreshControl refreshing={false} onRefresh={() => q.refetch()} />}
          ListEmptyComponent={
            <Empty
              text={
                stockFilter === 'low'
                  ? 'No products are running low.'
                  : stockFilter === 'out'
                    ? 'Nothing is sold out.'
                    : 'No products found.'
              }
            />
          }
          onEndReached={() => q.hasNextPage && !q.isFetchingNextPage && q.fetchNextPage()}
          ListFooterComponent={q.isFetchingNextPage ? <ActivityIndicator color={colors.primary} /> : null}
          renderItem={({ item }) => {
            const stock = item.inventory?.track_inventory === false ? null : item.inventory?.quantity;
            return (
              <Pressable onPress={() => router.push(`/product/${item.id}`)}>
                <Card style={{ flexDirection: 'row', alignItems: 'center', gap: 12 }}>
                  {item.image ? (
                    <Image source={{ uri: item.image }} style={{ width: 52, height: 52, borderRadius: 8, backgroundColor: '#eee' }} />
                  ) : (
                    <View style={{ width: 52, height: 52, borderRadius: 8, backgroundColor: '#f1f0ee', alignItems: 'center', justifyContent: 'center' }}>
                      <Ionicons name="image-outline" size={20} color={colors.muted} />
                    </View>
                  )}
                  <View style={{ flex: 1 }}>
                    <Text style={styles.bold} numberOfLines={1}>
                      {item.name}
                    </Text>
                    <Text style={styles.muted}>
                      {money(item.vendor_price ?? item.price)}
                      {item.vendor_price != null && item.markup_rate != null ? ` (customer ${money(item.price)})` : ''}
                      {item.unit_label ? ` · ${item.unit_label}` : ''}
                      {stock !== undefined && stock !== null ? ` · Stock ${Number(stock)}` : ''}
                    </Text>
                    {item.vendor_category?.name || item.option_groups_count ? (
                      <Text style={[styles.muted, { fontSize: 12 }]} numberOfLines={1}>
                        {[
                          item.vendor_category?.name,
                          item.option_groups_count ? `${item.option_groups_count} option group${item.option_groups_count > 1 ? 's' : ''}` : null,
                        ]
                          .filter(Boolean)
                          .join(' · ')}
                      </Text>
                    ) : null}
                    {!item.is_active ? <Text style={[styles.muted, { fontSize: 12 }]}>Inactive / pending review</Text> : null}
                    {item.in_stock === false ? (
                      <Text style={[styles.muted, { fontSize: 12, color: colors.warn }]}>Sold out</Text>
                    ) : null}
                    {stockState(item) === 'low' ? (
                      <View style={{ marginTop: 4 }}>
                        <Badge
                          text={`Low stock · ${Number(item.inventory?.available_quantity ?? item.inventory?.quantity ?? 0)} left (alert at ${item.inventory?.low_stock_threshold ?? 10})`}
                          color={colors.warn}
                        />
                      </View>
                    ) : null}
                  </View>
                  <Switch
                    value={!!(item.manual_available ?? item.is_available)}
                    onValueChange={(next) => toggle.mutate({ product: item, available: next })}
                    trackColor={{ true: colors.success, false: '#d1d5db' }}
                    accessibilityLabel={`${item.name} available`}
                  />
                </Card>
              </Pressable>
            );
          }}
        />
      )}
    </Screen>
  );
}
