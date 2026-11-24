import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Alert, Image, KeyboardAvoidingView, Platform, Pressable, ScrollView, Switch, Text, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import * as ImagePicker from 'expo-image-picker';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Badge, Button, Card, Field, Loading, Screen, colors, styles } from '@/components/ui';
import {
  OptionGroupsEditor,
  buildOptionGroupsPayload,
  toGroupDrafts,
  validateGroups,
  type OptionGroupDraft,
} from '@/components/OptionGroupsEditor';
import { ApiError, errorMessage } from '@/lib/api';
import type { ProductUnitType, VendorProduct } from '@/lib/types';
import { menuSectionsApi, productsApi } from '@/repositories/vendor';
import { useVendorMarkup } from '@/repositories/pricing';
import { customerPriceFor, effectiveMarkupFor } from '@/lib/markup';
import { useAuthStore, usesPickPackFlow } from '@/store/authStore';
import { MEAL_TIME_OPTIONS, normalizeMealTimes, toggleMealTime, type MealTime } from '@/lib/mealTimes';

const UNIT_TYPES: { key: ProductUnitType; label: string }[] = [
  { key: 'item', label: 'Item' },
  { key: 'piece', label: 'Piece' },
  { key: 'g', label: 'g' },
  { key: 'kg', label: 'kg' },
  { key: 'ml', label: 'ml' },
  { key: 'l', label: 'L' },
  { key: 'pack', label: 'Pack' },
  { key: 'dozen', label: 'Dozen' },
];

const numberText = (v: string | number | null | undefined): string =>
  v === null || v === undefined || v === '' ? '' : String(Number(v));

/** Parses an optional numeric field: '' → null, invalid → NaN. */
const optionalNumber = (v: string): number | null => (v.trim() === '' ? null : Number(v));

function Chip({ label, active, onPress }: { label: string; active: boolean; onPress: () => void }) {
  return (
    <Pressable onPress={onPress} accessibilityRole="radio" accessibilityState={{ selected: active }} hitSlop={4}>
      <Badge text={label} color={active ? colors.primary : colors.muted} />
    </Pressable>
  );
}

function SwitchRow({ label, hint, value, onChange }: { label: string; hint?: string; value: boolean; onChange: (v: boolean) => void }) {
  return (
    <View style={[styles.row, { alignItems: 'center', marginBottom: 12, gap: 12 }]}>
      <View style={{ flex: 1 }}>
        <Text style={styles.text}>{label}</Text>
        {hint ? <Text style={[styles.muted, { fontSize: 12 }]}>{hint}</Text> : null}
      </View>
      <Switch value={value} onValueChange={onChange} trackColor={{ true: colors.success, false: '#d1d5db' }} accessibilityLabel={label} />
    </View>
  );
}

/**
 * Add a product (id = "new") or edit every catalogue field of an existing
 * one: photo, name, description, price/MRP, unit, order limits, veg flag,
 * availability, category, menu section, stock and (restaurants) size and
 * add-on groups. Restaurant owners, grocery owners and dark store staff all
 * manage the catalogue; the server scopes every call to their store.
 */
export default function ProductEditScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const isNew = id === 'new';
  const productId = Number(id);
  const qc = useQueryClient();
  const user = useAuthStore((s) => s.user);
  const grocery = usesPickPackFlow(user);

  const product = useQuery({ queryKey: ['products', 'detail', productId], queryFn: () => productsApi.get(productId), enabled: !isNew });
  const categories = useQuery({ queryKey: ['products', 'categories'], queryFn: productsApi.categories });
  const sections = useQuery({ queryKey: ['menu-sections', 'list'], queryFn: () => menuSectionsApi.list() });
  const vendorMarkup = useVendorMarkup();

  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [price, setPrice] = useState('');
  const [mrp, setMrp] = useState('');
  const [unitType, setUnitType] = useState<ProductUnitType>('item');
  const [unitValue, setUnitValue] = useState('');
  const [unitLabel, setUnitLabel] = useState('');
  const [minQty, setMinQty] = useState('1');
  const [maxQty, setMaxQty] = useState('');
  const [prepTime, setPrepTime] = useState('');
  const [isVeg, setIsVeg] = useState(true);
  /** Meals the dish fits on the customer time-of-day rail; empty = picked from the name. */
  const [mealTimes, setMealTimes] = useState<MealTime[]>([]);
  const [available, setAvailable] = useState(true);
  const [couponEligible, setCouponEligible] = useState(true);
  const [categoryId, setCategoryId] = useState<number | null>(null);
  const [sectionId, setSectionId] = useState<number | null>(null);
  const [trackStock, setTrackStock] = useState(false);
  const [stock, setStock] = useState('');
  const [lowStock, setLowStock] = useState('10');
  /** On-hand quantity the stock field was loaded with (sent as expected_quantity). */
  const [stockBaseline, setStockBaseline] = useState<number | null>(null);
  const [groups, setGroups] = useState<OptionGroupDraft[]>([]);
  const [image, setImage] = useState<string | null>(null);
  const [uploading, setUploading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [deleting, setDeleting] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const loadInto = (p: VendorProduct) => {
    setName(p.name);
    setDescription(p.description ?? '');
    // The vendor edits their own price; the customer price is derived on the server.
    setPrice(numberText(p.vendor_price ?? p.price));
    setMrp(numberText(p.compare_at_price));
    setUnitType((p.unit_type as ProductUnitType) || 'item');
    setUnitValue(numberText(p.unit_value));
    setUnitLabel(p.unit_label ?? '');
    setMinQty(p.min_order_qty ? String(p.min_order_qty) : '1');
    setMaxQty(p.max_order_qty ? String(p.max_order_qty) : '');
    setPrepTime(numberText(p.preparation_time_min));
    setIsVeg(p.is_veg ?? true);
    setMealTimes(normalizeMealTimes(p.meal_times));
    setAvailable(p.manual_available ?? p.is_available);
    setCouponEligible(p.meta?.coupon_eligible !== false);
    setCategoryId(p.category_id ?? p.category?.id ?? null);
    setSectionId(p.vendor_category_id ?? p.vendor_category?.id ?? null);
    const tracked = !!p.inventory?.track_inventory;
    setTrackStock(tracked);
    setStock(p.inventory ? numberText(p.inventory.quantity) : '');
    setStockBaseline(p.inventory && tracked ? Number(p.inventory.quantity) : null);
    setLowStock(p.inventory?.low_stock_threshold != null ? String(p.inventory.low_stock_threshold) : '10');
    setGroups(toGroupDrafts(p.variation_options));
    setImage(p.image ?? null);
  };

  // Fill the form once: later refetches (after removing the photo, say)
  // must not wipe edits the vendor has not saved yet.
  const loaded = useRef(false);
  useEffect(() => {
    if (product.data && !loaded.current) {
      loaded.current = true;
      loadInto(product.data);
    }
  }, [product.data]);

  /** The markup the server applies on save (an unchanged price keeps the product's own). */
  const markup = { data: effectiveMarkupFor(vendorMarkup.data, isNew ? null : product.data, price) };

  /** Read-only preview of what customers pay for the vendor's price. */
  const customerPrice = price.trim() === '' ? null : customerPriceFor(price, markup.data, mrp);

  const discount = useMemo(() => {
    const p = customerPrice ?? Number(price);
    const m = Number(mrp);
    return mrp && price && m > p && p >= 0 ? Math.round(((m - p) / m) * 100) : 0;
  }, [price, mrp, customerPrice]);

  const pickImage = async (camera: boolean) => {
    const perm = camera ? await ImagePicker.requestCameraPermissionsAsync() : await ImagePicker.requestMediaLibraryPermissionsAsync();
    if (!perm.granted) {
      Alert.alert('Permission needed', 'Allow access to add a product photo.');
      return;
    }
    const opts: ImagePicker.ImagePickerOptions = { mediaTypes: ['images'], quality: 0.7, allowsEditing: true, aspect: [1, 1] };
    const res = camera ? await ImagePicker.launchCameraAsync(opts) : await ImagePicker.launchImageLibraryAsync(opts);
    if (res.canceled || !res.assets?.[0]) return;
    const asset = res.assets[0];
    setUploading(true);
    setError(null);
    try {
      const uploaded = await productsApi.uploadImage(asset.uri, asset.mimeType, asset.fileName);
      setImage(uploaded.image ?? uploaded.url ?? null);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setUploading(false);
    }
  };

  const removeImage = () => {
    const saved = !isNew && !!product.data?.image && image === product.data.image;
    if (!saved) {
      // A photo picked in this session but not saved yet: just drop it.
      setImage(null);
      return;
    }
    Alert.alert('Remove photo?', 'Customers will see this item without a photo.', [
      { text: 'Cancel', style: 'cancel' },
      {
        text: 'Remove',
        style: 'destructive',
        onPress: async () => {
          setUploading(true);
          setError(null);
          try {
            await productsApi.removeImage(productId);
            setImage(null);
            qc.invalidateQueries({ queryKey: ['products'] });
          } catch (e) {
            setError(errorMessage(e));
          } finally {
            setUploading(false);
          }
        },
      },
    ]);
  };

  const confirmDelete = () => {
    Alert.alert('Delete product?', `"${product.data?.name ?? name}" will be removed from your ${grocery ? 'catalogue' : 'menu'}. This cannot be undone here.`, [
      { text: 'Cancel', style: 'cancel' },
      {
        text: 'Delete',
        style: 'destructive',
        onPress: async () => {
          setDeleting(true);
          setError(null);
          try {
            await productsApi.remove(productId);
            qc.invalidateQueries({ queryKey: ['products'] });
            qc.invalidateQueries({ queryKey: ['dashboard'] });
            qc.invalidateQueries({ queryKey: ['menu-sections'] });
            router.back();
          } catch (e) {
            setError(errorMessage(e));
            setDeleting(false);
          }
        },
      },
    ]);
  };

  /** Builds the request body, or returns a validation message. */
  const buildBody = (): Record<string, unknown> | string => {
    if (!name.trim()) return 'Enter a product name.';
    const priceNum = Number(price);
    if (price.trim() === '' || !Number.isFinite(priceNum) || priceNum < 0) return 'Enter a valid price.';
    const mrpNum = optionalNumber(mrp);
    if (mrpNum !== null && (!Number.isFinite(mrpNum) || mrpNum < 0)) return 'Enter a valid MRP.';
    if (mrpNum !== null && mrpNum > 0 && mrpNum < priceNum) return 'MRP cannot be lower than the selling price.';
    const unitValueNum = optionalNumber(unitValue);
    if (unitValueNum !== null && (!Number.isFinite(unitValueNum) || unitValueNum < 0)) return 'Enter a valid unit quantity.';
    const minNum = Number(minQty || 1);
    if (!Number.isInteger(minNum) || minNum < 1) return 'Minimum order quantity must be 1 or more.';
    const maxNum = optionalNumber(maxQty);
    if (maxNum !== null && (!Number.isInteger(maxNum) || maxNum < 1)) return 'Enter a valid maximum order quantity.';
    if (maxNum !== null && maxNum < minNum) return 'Maximum order quantity cannot be lower than the minimum.';
    const prepNum = optionalNumber(prepTime);
    if (prepNum !== null && (!Number.isInteger(prepNum) || prepNum < 1)) return 'Enter preparation time in whole minutes.';
    if (!categoryId) return 'Choose a category.';

    let stockFields: Record<string, unknown> = { track_inventory: trackStock };
    if (trackStock) {
      const stockNum = Number(stock);
      if (stock.trim() === '' || !Number.isInteger(stockNum) || stockNum < 0) return 'Enter the stock quantity.';
      const lowNum = Number(lowStock || 0);
      if (!Number.isInteger(lowNum) || lowNum < 0) return 'Enter a valid low-stock alert level.';
      // Send stock only when it was edited, with the quantity the form loaded:
      // if a sale landed meanwhile the server answers 409 instead of
      // overwriting it with a stale number.
      const edited = isNew || stockBaseline === null || stockNum !== stockBaseline;
      stockFields = {
        track_inventory: true,
        low_stock_threshold: lowNum,
        ...(edited ? { quantity: stockNum } : {}),
        ...(edited && !isNew && stockBaseline !== null ? { expected_quantity: stockBaseline } : {}),
      };
    }

    let optionFields: Record<string, unknown> = {};
    if (!grocery) {
      const groupError = validateGroups(groups);
      if (groupError) return groupError;
      optionFields =
        groups.length > 0
          ? { product_type: 'variable', option_groups: buildOptionGroupsPayload(groups) }
          : isNew
            ? {}
            : { product_type: 'simple' };
    }

    return {
      name: name.trim(),
      description: description.trim() || null,
      // Vendors send only their own price; the platform adds its markup.
      vendor_price: priceNum,
      compare_at_price: mrpNum,
      unit_type: unitType,
      unit_value: unitValueNum,
      unit_label: unitLabel.trim() || null,
      min_order_qty: minNum,
      max_order_qty: maxNum,
      category_id: categoryId,
      vendor_category_id: sectionId,
      is_available: available,
      coupon_eligible: couponEligible,
      ...(grocery ? {} : { is_veg: isVeg, preparation_time_min: prepNum, meal_times: mealTimes }),
      ...(isNew ? (image ? { image } : {}) : image !== (product.data?.image ?? null) ? { image } : {}),
      ...stockFields,
      ...optionFields,
    };
  };

  const save = async () => {
    const body = buildBody();
    if (typeof body === 'string') {
      setError(body);
      return;
    }
    setSaving(true);
    setError(null);
    try {
      if (isNew) await productsApi.create(body);
      else await productsApi.update(productId, body);
      qc.invalidateQueries({ queryKey: ['products'] });
      qc.invalidateQueries({ queryKey: ['dashboard'] });
      qc.invalidateQueries({ queryKey: ['menu-sections'] });
      router.back();
    } catch (e) {
      setError(errorMessage(e));
      if (!isNew && e instanceof ApiError && e.status === 409) {
        // Stock moved while the form was open: load the live quantity so the
        // vendor can review it and save again.
        try {
          const fresh = await productsApi.get(productId);
          const live = fresh.inventory?.quantity != null ? Number(fresh.inventory.quantity) : null;
          setStockBaseline(live);
          if (live !== null) setStock(String(live));
          setError('Stock changed while you were editing (an order came in). The live quantity is loaded — check it and save again.');
        } catch {
          /* keep the original error */
        }
      }
    } finally {
      setSaving(false);
    }
  };

  if (!isNew && product.isLoading) return <Screen title="Product" back><Loading /></Screen>;

  const sectionList = (sections.data ?? []).filter((s) => !s.deleted_at);

  return (
    <Screen title={isNew ? 'Add product' : 'Edit product'} back>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
          {error ? <Text style={styles.error}>{error}</Text> : null}
          {product.isError ? <Text style={styles.error}>{errorMessage(product.error)}</Text> : null}

          <Card style={{ alignItems: 'center' }}>
            {image ? (
              <Image source={{ uri: image }} style={{ width: 140, height: 140, borderRadius: 12, backgroundColor: '#eee' }} />
            ) : (
              <View style={{ width: 140, height: 140, borderRadius: 12, backgroundColor: '#f1f0ee', alignItems: 'center', justifyContent: 'center' }}>
                <Text style={styles.muted}>No photo</Text>
              </View>
            )}
            <View style={{ flexDirection: 'row', gap: 10, marginTop: 12, flexWrap: 'wrap', justifyContent: 'center' }}>
              <Button title="Gallery" variant="secondary" onPress={() => pickImage(false)} loading={uploading} />
              {Platform.OS !== 'web' ? <Button title="Camera" variant="secondary" onPress={() => pickImage(true)} disabled={uploading} /> : null}
              {image ? <Button title="Remove" variant="danger" onPress={removeImage} disabled={uploading} /> : null}
            </View>
          </Card>

          <Field label="Name *" value={name} onChangeText={setName} maxLength={255} />
          <Field label="Description" value={description} onChangeText={setDescription} multiline maxLength={5000} style={{ minHeight: 80, textAlignVertical: 'top' }} />

          <Card>
            <Text style={styles.h2}>Pricing</Text>
            <View style={{ flexDirection: 'row', gap: 10 }}>
              <View style={{ flex: 1 }}>
                <Field label="Your price (₹) *" value={price} onChangeText={setPrice} keyboardType="decimal-pad" />
              </View>
              <View style={{ flex: 1 }}>
                <Field label="MRP (₹)" value={mrp} onChangeText={setMrp} keyboardType="decimal-pad" placeholder="Optional" />
              </View>
            </View>
            {markup.data?.enabled ? (
              <Text style={[styles.muted, { marginTop: -4, marginBottom: 4 }]} accessibilityLabel="Customer price">
                Customer price: {customerPrice === null ? '—' : `₹${customerPrice}`} (includes {Number(markup.data.markup_percent)}% platform charge
                {markup.data.mrp_cap ? ', never above MRP' : ''})
              </Text>
            ) : null}
            {discount > 0 ? <Text style={[styles.muted, { color: colors.success, marginTop: -4 }]}>Customers see {discount}% off the MRP.</Text> : null}
          </Card>

          <Card>
            <Text style={styles.h2}>Unit & quantity</Text>
            <Text style={styles.label}>Sold by</Text>
            <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginBottom: 12 }}>
              {UNIT_TYPES.map((u) => (
                <Chip key={u.key} label={u.label} active={unitType === u.key} onPress={() => setUnitType(u.key)} />
              ))}
            </View>
            <View style={{ flexDirection: 'row', gap: 10 }}>
              <View style={{ flex: 1 }}>
                <Field label="Pack size" value={unitValue} onChangeText={setUnitValue} keyboardType="decimal-pad" placeholder="e.g. 500" />
              </View>
              <View style={{ flex: 1 }}>
                <Field label="Unit label" value={unitLabel} onChangeText={setUnitLabel} maxLength={30} placeholder={grocery ? 'e.g. 500 g' : 'e.g. Serves 2'} />
              </View>
            </View>
            <View style={{ flexDirection: 'row', gap: 10 }}>
              <View style={{ flex: 1 }}>
                <Field label="Min per order" value={minQty} onChangeText={setMinQty} keyboardType="number-pad" />
              </View>
              <View style={{ flex: 1 }}>
                <Field label="Max per order" value={maxQty} onChangeText={setMaxQty} keyboardType="number-pad" placeholder="No limit" />
              </View>
            </View>
          </Card>

          <Card>
            <SwitchRow
              label="Available to order"
              hint="Turn off to hide it for now. Sold-out items come back automatically when restocked."
              value={available}
              onChange={setAvailable}
            />
            <SwitchRow
              label="Coupons apply to this item"
              hint="Turn off to keep it out of coupon discounts; customers see “Not eligible for coupons”."
              value={couponEligible}
              onChange={setCouponEligible}
            />
            {!grocery ? (
              <>
                <SwitchRow label={isVeg ? 'Vegetarian' : 'Non-vegetarian'} hint="Shows the veg / non-veg mark" value={isVeg} onChange={setIsVeg} />
                <Field label="Preparation time (minutes)" value={prepTime} onChangeText={setPrepTime} keyboardType="number-pad" placeholder="Optional" />
              </>
            ) : null}
          </Card>

          {!grocery ? (
            <Card>
              <Text style={styles.h2}>Meal times</Text>
              <Text style={[styles.muted, { marginBottom: 8 }]}>
                {mealTimes.length === 0
                  ? 'When customers see this dish in "Picked for you". Leave empty and we pick from the dish name.'
                  : product.data?.meal_times_inferred &&
                      mealTimes.join() === normalizeMealTimes(product.data.meal_times).join()
                    ? 'Suggested from the dish name: tap to change.'
                    : 'When customers see this dish in "Picked for you" on the Food home.'}
              </Text>
              <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }} testID="meal-times">
                {MEAL_TIME_OPTIONS.map((option) => {
                  const on = mealTimes.includes(option.value);
                  return (
                    <Pressable
                      key={option.value}
                      onPress={() => setMealTimes((current) => toggleMealTime(current, option.value))}
                      accessibilityRole="checkbox"
                      accessibilityState={{ checked: on }}
                      accessibilityLabel={option.label}
                      hitSlop={4}
                    >
                      <Badge text={option.label} color={on ? colors.primary : colors.muted} />
                    </Pressable>
                  );
                })}
              </View>
            </Card>
          ) : null}

          <Card>
            <Text style={styles.h2}>Category *</Text>
            {categories.isLoading ? <Text style={styles.muted}>Loading…</Text> : null}
            {categories.isError ? <Text style={styles.error}>{errorMessage(categories.error)}</Text> : null}
            <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
              {(categories.data ?? []).map((c) => (
                <Chip key={c.id} label={c.name} active={categoryId === c.id} onPress={() => setCategoryId(c.id)} />
              ))}
            </View>
          </Card>

          <Card>
            <View style={[styles.row, { alignItems: 'center', marginBottom: 6 }]}>
              <Text style={[styles.h2, { marginBottom: 0 }]}>{grocery ? 'Aisle / section' : 'Menu section'}</Text>
              <Pressable onPress={() => router.push('/categories')} accessibilityRole="link" hitSlop={8}>
                <Text style={{ color: colors.primary, fontWeight: '700' }}>Manage</Text>
              </Pressable>
            </View>
            {sections.isError ? <Text style={styles.error}>{errorMessage(sections.error)}</Text> : null}
            <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
              <Chip label="None" active={sectionId === null} onPress={() => setSectionId(null)} />
              {sectionList.map((s) => (
                <Chip key={s.id} label={s.is_active ? s.name : `${s.name} (inactive)`} active={sectionId === s.id} onPress={() => setSectionId(s.id)} />
              ))}
            </View>
            {!sections.isLoading && sectionList.length === 0 ? (
              <Text style={[styles.muted, { fontSize: 12, marginTop: 8 }]}>No sections yet. Tap Manage to create them.</Text>
            ) : null}
          </Card>

          <Card>
            <Text style={styles.h2}>Stock</Text>
            <SwitchRow label="Track stock" hint="Sold-out automatically when stock reaches 0" value={trackStock} onChange={setTrackStock} />
            {trackStock ? (
              <View style={{ flexDirection: 'row', gap: 10 }}>
                <View style={{ flex: 1 }}>
                  <Field label="In stock" value={stock} onChangeText={setStock} keyboardType="number-pad" />
                </View>
                <View style={{ flex: 1 }}>
                  <Field label="Low-stock alert at" value={lowStock} onChangeText={setLowStock} keyboardType="number-pad" />
                </View>
              </View>
            ) : null}
          </Card>

          {!grocery ? (
            <View style={{ marginBottom: 12 }}>
              <Text style={[styles.h2, { marginTop: 4 }]}>Sizes & add-ons</Text>
              <OptionGroupsEditor groups={groups} onChange={setGroups} markup={markup.data} />
            </View>
          ) : null}

          {isNew ? <Text style={[styles.muted, { marginBottom: 12, fontSize: 12 }]}>New products may need admin approval before customers see them.</Text> : null}
          <Button title={isNew ? 'Add product' : 'Save changes'} onPress={save} loading={saving} disabled={uploading || deleting} />
          {!isNew ? (
            <Button title="Delete product" variant="danger" onPress={confirmDelete} loading={deleting} disabled={saving} style={{ marginTop: 12 }} />
          ) : null}
        </ScrollView>
      </KeyboardAvoidingView>
    </Screen>
  );
}
