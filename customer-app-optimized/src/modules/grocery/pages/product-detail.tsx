import { useMemo, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useLocalSearchParams, useRouter } from 'expo-router';
import * as Linking from 'expo-linking';
import { ActivityIndicator, Pressable, ScrollView, Share, Text, View } from 'react-native';
import { ChevronRight, Clock, Info, Minus, Plus, Share2, Store as StoreIcon, Tag } from 'lucide-react-native';
import type { OptionGroup, Product, ProductOption } from '@/shared/types/catalog';
import {
  activeOptionGroups,
  defaultSelections,
  groupIsSingle,
  groupMaxSelect,
  groupMinSelect,
  needsOptionSelection,
  optionAvailable,
  optionPrice,
  unitPricePreview,
} from '@/shared/utils/productOptions';
import { AddToCartControl } from '@/shared/components/product/AddToCart';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { EmptyState, Loader } from '@/shared/components/ui/primitives';
import { ApiError } from '@/shared/services/client';
import { repositories } from '@/shared/repositories';
import { useAppStore } from '@/shared/stores/appStore';
import { DEFAULT_LOCATION } from '@/shared/utils/location';
import { coordsKey } from '@/shared/utils/geo';
import { productStockState } from '@/shared/utils/stock';
import { useCartAdd } from '@/features/cart/hooks/useCart';
import { toast } from '@/shared/stores/toastStore';
import { takeProduct, type CarriedProduct } from '@/shared/utils/routeState';
import { discountPercent, formatCurrency } from '@/shared/utils/utils';
import { colors, withAlpha } from '@/modules/grocery/styles/theme';
import { useTrackAiView } from '@/features/ai';
import { bd, bg, fg, themedStyles } from '@/shared/theme/adapt';

const COLLAPSE_THRESHOLD = 3;

function selectionRule(group: OptionGroup): string {
  const min = groupMinSelect(group);
  const max = groupMaxSelect(group);
  if (groupIsSingle(group)) return min > 0 ? 'Required · choose 1' : 'Select up to 1 option';
  if (min === max) return `Select ${min} option${min > 1 ? 's' : ''}`;
  if (min > 0) return `Select ${min}–${max} options`;
  return `Select up to ${max} options`;
}

type ServiceType = 'food' | 'grocery';

function isNotFound(err: unknown): boolean {
  return err instanceof ApiError && err.status === 404;
}

/**
 * Product / food item page.
 *
 * In-app navigation carries the tapped product so the page paints instantly,
 * but the page always loads the item from the single-product API too, so a
 * shared or deep link (`superbasket://product/12?service=food`, an Admin
 * banner pointing at `/product/12`) opens the real item — with live stock —
 * instead of "not found". Without a `service` param the grocery catalogue is
 * tried first and then the food menu.
 */
export default function ProductScreen() {
  const params = useLocalSearchParams<{ id: string; service?: string }>();
  const productId = Number(params.id);
  const validId = Number.isFinite(productId) && productId > 0;
  const requested: ServiceType | null =
    params.service === 'food' || params.service === 'grocery' ? params.service : null;
  useTrackAiView('product', productId, { vertical: requested === 'food' ? 'food' : 'grocery' });
  const router = useRouter();
  const carriedRef = useRef<CarriedProduct | null | undefined>(null);
  if (carriedRef.current === null) carriedRef.current = takeProduct(productId);
  const carried = carriedRef.current ?? undefined;

  const location = useAppStore((st) => st.location);
  const openLocationSelector = useAppStore((st) => st.openLocationSelector);
  const origin = location ?? DEFAULT_LOCATION;
  const coords = { latitude: origin.latitude, longitude: origin.longitude };
  const initialType: ServiceType | null = requested ?? carried?.type ?? null;

  const remote = useQuery({
    queryKey: ['product-detail', productId, initialType, coordsKey(origin)],
    queryFn: async () => {
      const order: ServiceType[] = initialType ? [initialType] : ['grocery', 'food'];
      let lastError: unknown = null;
      for (const service of order) {
        try {
          const result =
            service === 'food'
              ? await repositories.food.getProduct(productId, coords)
              : await repositories.grocery.getProduct(productId, coords);
          return { ...result, type: service };
        } catch (err) {
          lastError = err;
          if (!isNotFound(err)) throw err;
        }
      }
      throw lastError;
    },
    enabled: validId,
    retry: (count, err) => !isNotFound(err) && count < 2,
  });

  const fetched = remote.data?.product ?? null;
  const product: Product | undefined = fetched ?? carried?.product;
  const type: ServiceType = remote.data?.type ?? initialType ?? 'grocery';
  const unavailableHere = remote.isSuccess && remote.data.product === null;

  if (product && !unavailableHere) {
    return <ProductDetail key={product.id} product={product} type={type} />;
  }

  if (validId && remote.isLoading) {
    return (
      <Screen header={<AppHeader variant="dark" title="Product" />}>
        <View style={styles.notFound}>
          <Loader label="Loading product…" />
        </View>
      </Screen>
    );
  }

  if (unavailableHere) {
    return (
      <Screen header={<AppHeader variant="dark" title="Product" />}>
        <View style={styles.notFound}>
          <EmptyState
            title="Not available at your location"
            message={`This ${type === 'food' ? 'restaurant' : 'store'} doesn't deliver to your current delivery address. Try another address.`}
            actionLabel="Change location"
            onAction={openLocationSelector}
          />
        </View>
      </Screen>
    );
  }

  if (remote.isError && !isNotFound(remote.error)) {
    return (
      <Screen header={<AppHeader variant="dark" title="Product" />}>
        <View style={styles.notFound}>
          <EmptyState
            title="Couldn't load this product"
            message="Please check your connection and try again."
            actionLabel="Retry"
            onAction={() => remote.refetch()}
          />
        </View>
      </Screen>
    );
  }

  return (
    <Screen header={<AppHeader variant="dark" title="Product" />}>
      <View style={styles.notFound}>
        <EmptyState
          title="Product not found"
          message="This item may have been removed. Browse from a store or search instead."
          actionLabel="Go to search"
          onAction={() => router.replace('/search' as never)}
        />
      </View>
    </Screen>
  );
}

function ProductDetail({ product, type }: { product: Product; type: ServiceType }) {
  const router = useRouter();

  const groups = useMemo(() => activeOptionGroups(product), [product]);
  const needsOptions = needsOptionSelection(product);

  const [selected, setSelected] = useState<Record<number, number[]>>(() =>
    Object.fromEntries(groups.map((g) => [g.id, defaultSelections(g)]))
  );
  const [quantity, setQuantity] = useState(1);
  const [expanded, setExpanded] = useState<Record<number, boolean>>({});
  const [error, setError] = useState<string | null>(null);
  const { submit, isPending } = useCartAdd();

  const unitPrice = useMemo(() => unitPricePreview(product, selected), [product, selected]);
  const total = Math.round(unitPrice * quantity * 100) / 100;

  const canSubmit = groups.every((group) => {
    const ids = selected[group.id] ?? [];
    return ids.length >= groupMinSelect(group) && ids.length <= groupMaxSelect(group);
  });

  const stock = productStockState(product);
  // Food dishes switched off by the kitchen read "unavailable"; grocery items
  // read "out of stock".
  const unavailable = stock.outOfStock;
  const outlet = type === 'food' ? product.restaurant : product.store;
  const outletRoute = outlet ? (type === 'food' ? `/restaurant/${outlet.id}` : `/store/${outlet.id}`) : null;

  const shareProduct = () => {
    const url = Linking.createURL(`/product/${product.id}`, { queryParams: { service: type } });
    Share.share({ message: `${product.name} — ${url}`, url }).catch(() => undefined);
  };

  const off = discountPercent(product);
  const hasOffer = off !== null;
  const accent = type === 'grocery' ? colors.success : colors.food[600];
  const compare = product.compare_at_price ? parseFloat(product.compare_at_price) : null;
  const price = parseFloat(product.price);
  const hasDiscount = compare !== null && compare > price;

  const selectSingle = (groupId: number, optionId: number) => {
    setError(null);
    setSelected((prev) => ({ ...prev, [groupId]: [optionId] }));
  };

  const toggleMultiple = (group: OptionGroup, optionId: number) => {
    setError(null);
    setSelected((prev) => {
      const current = prev[group.id] ?? [];
      if (current.includes(optionId)) {
        return { ...prev, [group.id]: current.filter((id) => id !== optionId) };
      }
      if (current.length >= groupMaxSelect(group)) return prev;
      return { ...prev, [group.id]: [...current, optionId] };
    });
  };

  const handleAdd = () => {
    const payload: { group_id: number; option_id: number }[] = [];
    for (const group of groups) {
      const ids = selected[group.id] ?? [];
      const min = groupMinSelect(group);
      const max = groupMaxSelect(group);
      if (ids.length === 0 && min > 0) {
        setError(`Please select "${group.name}".`);
        return;
      }
      if (ids.length < min) {
        setError(`Please select at least ${min} option(s) for "${group.name}".`);
        return;
      }
      if (ids.length > max) {
        setError(`You can select at most ${max} option(s) for "${group.name}".`);
        return;
      }
      for (const id of ids) payload.push({ group_id: group.id, option_id: id });
    }

    submit(
      { product_id: product.id, quantity, cart_type: type, selected_options: payload },
      {
        productName: product.name,
        onSuccess: () => {
          toast('Added to cart');
          router.back();
        },
        onError: (err) => {
          const msg = err instanceof Error ? err.message : 'Could not add to cart';
          setError(msg);
          toast(msg, 'error');
        },
      }
    );
  };

  const showConfig = needsOptions || product.product_type === 'variable';

  return (
    <Screen
      header={<AppHeader variant="dark" title={product.name} />}
      bottomBar={
        showConfig ? (
          <View style={styles.footer}>
            <View style={styles.qtyStepper}>
              <Pressable
                onPress={() => setQuantity((q) => Math.max(1, q - 1))}
                disabled={quantity <= 1}
                style={[styles.qtyBtn, quantity <= 1 && { opacity: 0.4 }]}
                accessibilityLabel="Decrease quantity"
              >
                <Minus size={14} color={fg(colors.neutral[700])} />
              </Pressable>
              <Text style={styles.qtyText}>{quantity}</Text>
              <Pressable
                onPress={() => setQuantity((q) => q + 1)}
                style={[styles.qtyBtn, { backgroundColor: bg(accent) }]}
                accessibilityLabel="Increase quantity"
              >
                <Plus size={14} color={fg('#fff')} />
              </Pressable>
            </View>
            <Text style={styles.footerTotal}>{formatCurrency(total)}</Text>
            <Pressable
              style={[styles.addBtn, { backgroundColor: bg(accent) }, (!canSubmit || isPending || unavailable) && { opacity: 0.5 }]}
              disabled={!canSubmit || isPending || unavailable}
              onPress={handleAdd}
            >
              {isPending ? (
                <ActivityIndicator size="small" color={fg('#fff')} />
              ) : unavailable ? (
                <Text style={styles.addBtnText}>{type === 'food' ? 'Currently unavailable' : 'Out of stock'}</Text>
              ) : (
                <Text style={styles.addBtnText}>Add item {formatCurrency(total)}</Text>
              )}
            </Pressable>
          </View>
        ) : undefined
      }
    >
      <ScrollView contentContainerStyle={styles.content} showsVerticalScrollIndicator={false}>
        <View style={styles.coverWrap}>
          <ProductImage src={product.image ?? ''} style={styles.cover} rounded={false} />
          {hasOffer && (
            <View style={styles.offBadge}>
              <Text style={styles.offBadgeText}>{off}% off</Text>
            </View>
          )}
        </View>

        <View style={styles.body}>
          <View style={styles.nameRow}>
            <Text style={[styles.name, { flex: 1 }]}>{product.name}</Text>
            <Pressable
              onPress={shareProduct}
              hitSlop={8}
              style={styles.shareBtn}
              accessibilityRole="button"
              accessibilityLabel="Share this product"
            >
              <Share2 size={18} color={fg(colors.neutral[700])} />
            </Pressable>
          </View>
          {product.unit_label ? <Text style={styles.unitLabel}>{product.unit_label}</Text> : null}
          <View style={styles.priceRow}>
            <Text style={styles.price}>{formatCurrency(price)}</Text>
            {hasDiscount && <Text style={styles.compare}>{formatCurrency(compare as number)}</Text>}
            {!needsOptions && !unavailable && (
              <View style={styles.inlineAdd}>
                <AddToCartControl productId={product.id} type={type} size="md" product={product} />
              </View>
            )}
          </View>
          <View
            style={[
              styles.stockPill,
              {
                backgroundColor: bg(withAlpha(
                  unavailable ? colors.danger : stock.lowStockLeft !== null ? colors.food[600] : colors.success,
                  0.1
                )),
              },
            ]}
            accessibilityRole="text"
          >
            <View
              style={[
                styles.stockDot,
                {
                  backgroundColor: bg(unavailable
                    ? colors.danger
                    : stock.lowStockLeft !== null
                      ? colors.food[600]
                      : colors.success),
                },
              ]}
            />
            <Text
              style={[
                styles.stockText,
                {
                  color: fg(unavailable ? colors.danger : stock.lowStockLeft !== null ? colors.food[600] : colors.success),
                },
              ]}
            >
              {unavailable
                ? type === 'food'
                  ? 'Currently unavailable'
                  : 'Out of stock'
                : stock.lowStockLeft !== null
                  ? `Only ${stock.lowStockLeft} left in stock`
                  : type === 'food'
                    ? 'Available'
                    : 'In stock'}
            </Text>
          </View>
          {outlet && outletRoute ? (
            <Pressable
              onPress={() => router.push(outletRoute as never)}
              style={styles.outletRow}
              accessibilityRole="link"
              accessibilityLabel={`Open ${outlet.name}`}
            >
              <StoreIcon size={14} color={fg(colors.neutral[500])} />
              <Text style={styles.outletText} numberOfLines={1}>
                Sold by <Text style={styles.outletName}>{outlet.name}</Text>
              </Text>
              <ChevronRight size={14} color={fg(colors.neutral[400])} />
            </Pressable>
          ) : null}
        </View>

        {showConfig && (
          <View style={styles.card}>
            <View style={styles.cardHead}>
              <Tag size={16} color={fg(colors.neutral[400])} />
              <Text style={styles.cardHeadText}>Customize</Text>
            </View>
            <View style={styles.groups}>
              {groups.map((group) => {
                const min = groupMinSelect(group);
                const values = (group.values ?? []).slice();
                const isOpen = expanded[group.id] ?? false;
                const visible = values.length > COLLAPSE_THRESHOLD && !isOpen ? values.slice(0, COLLAPSE_THRESHOLD) : values;
                const hiddenCount = values.length - visible.length;
                return (
                  <View key={group.id}>
                    <View style={styles.groupHead}>
                      <View style={styles.groupTitleRow}>
                        <Text style={styles.groupName}>{group.name}</Text>
                        {min > 0 && (
                          <View style={styles.required}>
                            <Text style={styles.requiredText}>Required</Text>
                          </View>
                        )}
                      </View>
                      <Text style={styles.groupRule}>{selectionRule(group)}</Text>
                    </View>

                    {visible.map((value: ProductOption) => {
                      const vPrice = optionPrice(value);
                      const active = (selected[group.id] ?? []).includes(value.id);
                      const available = optionAvailable(value);
                      const maxed =
                        !groupIsSingle(group) &&
                        !active &&
                        (selected[group.id] ?? []).length >= groupMaxSelect(group);
                      const disabled = !available || maxed;
                      return (
                        <Pressable
                          key={value.id}
                          onPress={() => {
                            if (disabled) return;
                            if (groupIsSingle(group)) selectSingle(group.id, value.id);
                            else toggleMultiple(group, value.id);
                          }}
                          style={({ pressed }) => [styles.optionRow, disabled && { opacity: 0.4 }, pressed && { opacity: 0.7 }]}
                        >
                          {groupIsSingle(group) ? (
                            <View style={[styles.radio, active && { borderColor: bd(accent) }]}>
                              {active ? <View style={[styles.radioDot, { backgroundColor: bg(accent) }]} /> : null}
                            </View>
                          ) : (
                            <View style={[styles.check, active && { backgroundColor: bg(accent), borderColor: bd(accent) }]}>
                              {active && <Text style={styles.checkMark}>✓</Text>}
                            </View>
                          )}
                          <Text style={[styles.optionName, active && { fontWeight: '700', color: fg(colors.ink[900]) }]} numberOfLines={2}>
                            {value.name}
                          </Text>
                          {vPrice > 0 && <Text style={styles.optionPrice}>{formatCurrency(vPrice)}</Text>}
                        </Pressable>
                      );
                    })}
                    {hiddenCount > 0 && (
                      <Pressable onPress={() => setExpanded((prev) => ({ ...prev, [group.id]: true }))}>
                        <Text style={[styles.more, { color: fg(accent) }]}>+{hiddenCount} more</Text>
                      </Pressable>
                    )}
                    <View style={styles.groupDivider} />
                  </View>
                );
              })}
              {error && <Text style={styles.error}>{error}</Text>}
            </View>
          </View>
        )}

        {product.description ? (
          <View style={styles.card}>
            <View style={styles.cardHead}>
              <Info size={16} color={fg(colors.neutral[400])} />
              <Text style={styles.cardHeadText}>Description</Text>
            </View>
            <Text style={styles.desc}>{product.description}</Text>
          </View>
        ) : null}

        {(product.preparation_time_min || product.tax_rate != null) && (
          <View style={styles.metaGrid}>
            {product.preparation_time_min ? (
              <View style={styles.metaCard}>
                <Clock size={16} color={fg(colors.neutral[400])} />
                <View>
                  <Text style={styles.metaLabel}>Prep time</Text>
                  <Text style={styles.metaValue}>{product.preparation_time_min} min</Text>
                </View>
              </View>
            ) : null}
            {product.tax_rate != null && Number(product.tax_rate) > 0 ? (
              <View style={styles.metaCard}>
                <Tag size={16} color={fg(colors.neutral[400])} />
                <View>
                  <Text style={styles.metaLabel}>Tax</Text>
                  <Text style={styles.metaValue}>{product.tax_rate}%</Text>
                </View>
              </View>
            ) : null}
          </View>
        )}
      </ScrollView>
    </Screen>
  );
}

const styles = themedStyles({
  content: {
    padding: 16,
    gap: 16,
  },
  notFound: {
    padding: 24,
  },
  coverWrap: {
    aspectRatio: 4 / 3,
    borderRadius: 20,
    overflow: 'hidden',
    backgroundColor: colors.neutral[100],
  },
  cover: {
    width: '100%',
    height: '100%',
  },
  offBadge: {
    position: 'absolute',
    top: 12,
    left: 12,
    backgroundColor: colors.food[600],
    borderRadius: 8,
    paddingHorizontal: 8,
    paddingVertical: 4,
  },
  offBadgeText: {
    fontSize: 12,
    fontWeight: '800',
    color: '#fff',
  },
  body: {
    paddingHorizontal: 4,
  },
  name: {
    fontSize: 20,
    fontWeight: '800',
    color: colors.ink[900],
  },
  nameRow: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: 12,
  },
  shareBtn: {
    width: 36,
    height: 36,
    borderRadius: 18,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.neutral[100],
  },
  stockPill: {
    flexDirection: 'row',
    alignItems: 'center',
    alignSelf: 'flex-start',
    gap: 6,
    marginTop: 10,
    borderRadius: 999,
    paddingHorizontal: 10,
    paddingVertical: 4,
  },
  stockDot: {
    width: 6,
    height: 6,
    borderRadius: 3,
  },
  stockText: {
    fontSize: 12,
    fontWeight: '700',
  },
  outletRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    marginTop: 10,
  },
  outletText: {
    flex: 1,
    fontSize: 13,
    color: colors.neutral[500],
  },
  outletName: {
    fontWeight: '700',
    color: colors.ink[800],
  },
  unitLabel: {
    fontSize: 14,
    color: colors.neutral[500],
    marginTop: 2,
  },
  priceRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    marginTop: 12,
  },
  price: {
    fontSize: 20,
    fontWeight: '800',
    color: colors.ink[900],
  },
  compare: {
    fontSize: 14,
    color: colors.neutral[400],
    textDecorationLine: 'line-through',
  },
  inlineAdd: {
    marginLeft: 'auto',
  },
  card: {
    backgroundColor: '#fff',
    borderRadius: 16,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    padding: 16,
  },
  cardHead: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    marginBottom: 8,
  },
  cardHeadText: {
    fontSize: 14,
    fontWeight: '700',
    color: colors.ink[900],
  },
  groups: {
    gap: 4,
  },
  groupHead: {
    flexDirection: 'row',
    alignItems: 'baseline',
    justifyContent: 'space-between',
    gap: 8,
    marginBottom: 2,
  },
  groupTitleRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
  },
  groupName: {
    fontSize: 13,
    fontWeight: '700',
    color: colors.ink[900],
  },
  required: {
    backgroundColor: withAlpha(colors.danger, 0.1),
    borderRadius: 999,
    paddingHorizontal: 6,
    paddingVertical: 2,
  },
  requiredText: {
    fontSize: 10,
    fontWeight: '700',
    textTransform: 'uppercase',
    letterSpacing: 0.4,
    color: colors.danger,
  },
  groupRule: {
    fontSize: 11,
    fontWeight: '500',
    color: colors.neutral[400],
  },
  optionRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    paddingVertical: 10,
  },
  radio: {
    width: 20,
    height: 20,
    borderRadius: 10,
    borderWidth: 2,
    borderColor: colors.neutral[300],
    alignItems: 'center',
    justifyContent: 'center',
  },
  radioDot: {
    width: 10,
    height: 10,
    borderRadius: 5,
  },
  check: {
    width: 20,
    height: 20,
    borderRadius: 6,
    borderWidth: 2,
    borderColor: colors.neutral[300],
    alignItems: 'center',
    justifyContent: 'center',
  },
  checkMark: {
    color: '#fff',
    fontSize: 12,
    fontWeight: '800',
    lineHeight: 14,
  },
  optionName: {
    flex: 1,
    fontSize: 14,
    color: colors.neutral[700],
  },
  optionPrice: {
    fontSize: 14,
    fontWeight: '600',
    color: colors.neutral[700],
  },
  more: {
    marginTop: 4,
    fontSize: 13,
    fontWeight: '700',
  },
  groupDivider: {
    height: 1,
    backgroundColor: colors.neutral[100],
    marginVertical: 4,
  },
  error: {
    marginTop: 8,
    fontSize: 12,
    fontWeight: '500',
    color: colors.danger,
  },
  desc: {
    fontSize: 14,
    lineHeight: 20,
    color: colors.neutral[500],
  },
  metaGrid: {
    flexDirection: 'row',
    gap: 12,
  },
  metaCard: {
    flex: 1,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    backgroundColor: '#fff',
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    padding: 12,
  },
  metaLabel: {
    fontSize: 11,
    color: colors.neutral[500],
  },
  metaValue: {
    fontSize: 14,
    fontWeight: '600',
    color: colors.ink[800],
  },
  footer: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
  },
  qtyStepper: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 2,
    borderRadius: 999,
    backgroundColor: '#fff',
    padding: 4,
    borderWidth: 1,
    borderColor: colors.neutral[200],
  },
  qtyBtn: {
    width: 32,
    height: 32,
    borderRadius: 16,
    backgroundColor: colors.neutral[100],
    alignItems: 'center',
    justifyContent: 'center',
  },
  qtyText: {
    minWidth: 22,
    textAlign: 'center',
    fontSize: 14,
    fontWeight: '700',
    color: colors.ink[900],
  },
  footerTotal: {
    fontSize: 14,
    fontWeight: '800',
    color: colors.ink[900],
  },
  addBtn: {
    flex: 1,
    borderRadius: 999,
    paddingVertical: 12,
    alignItems: 'center',
    justifyContent: 'center',
  },
  addBtnText: {
    fontSize: 14,
    fontWeight: '700',
    color: '#fff',
  },
});