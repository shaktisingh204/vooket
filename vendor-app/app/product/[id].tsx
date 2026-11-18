import React, { useEffect, useState } from 'react';
import { Alert, Image, KeyboardAvoidingView, Platform, Pressable, ScrollView, Switch, Text, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import * as ImagePicker from 'expo-image-picker';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Badge, Button, Card, Field, Loading, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { productsApi } from '@/repositories/vendor';
import { isDarkStoreStaff, useAuthStore, usesPickPackFlow } from '@/store/authStore';

/** Edit price/stock of an existing product, or add a new one (id = "new"). */
export default function ProductEditScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const isNew = id === 'new';
  const productId = Number(id);
  const qc = useQueryClient();
  const user = useAuthStore((s) => s.user);
  const grocery = usesPickPackFlow(user);
  const staff = isDarkStoreStaff(user);

  const product = useQuery({ queryKey: ['products', 'detail', productId], queryFn: () => productsApi.get(productId), enabled: !isNew });
  const categories = useQuery({ queryKey: ['products', 'categories'], queryFn: productsApi.categories, enabled: isNew });

  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [price, setPrice] = useState('');
  const [stock, setStock] = useState('');
  const [trackStock, setTrackStock] = useState(true);
  const [isVeg, setIsVeg] = useState(true);
  const [categoryId, setCategoryId] = useState<number | null>(null);
  const [image, setImage] = useState<string | null>(null);
  const [uploading, setUploading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const p = product.data;
    if (!p) return;
    setName(p.name);
    setDescription(p.description ?? '');
    setPrice(String(Number(p.price)));
    setStock(p.inventory ? String(Number(p.inventory.quantity)) : '');
    setTrackStock(p.inventory?.track_inventory ?? !!p.inventory);
    setIsVeg(p.is_veg ?? true);
    setImage(p.image ?? null);
  }, [product.data]);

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

  const save = async () => {
    const priceNum = Number(price);
    if (!Number.isFinite(priceNum) || priceNum < 0) {
      setError('Enter a valid price.');
      return;
    }
    const stockNum = stock.trim() === '' ? null : Number(stock);
    if (stockNum !== null && (!Number.isFinite(stockNum) || stockNum < 0)) {
      setError('Enter a valid stock quantity.');
      return;
    }
    setSaving(true);
    setError(null);
    try {
      if (isNew) {
        if (!name.trim()) throw new Error('Enter a product name.');
        if (!categoryId) throw new Error('Choose a category.');
        await productsApi.create({
          name: name.trim(),
          description: description.trim() || undefined,
          price: priceNum,
          category_id: categoryId,
          ...(image ? { image } : {}),
          ...(grocery ? {} : { is_veg: isVeg }),
          track_inventory: trackStock && stockNum !== null,
          ...(stockNum !== null ? { quantity: stockNum } : {}),
        });
      } else {
        if (!staff) {
          await productsApi.update(productId, {
            price: priceNum,
            ...(name.trim() ? { name: name.trim() } : {}),
            ...(image && image !== product.data?.image ? { image } : {}),
          });
        }
        if (stockNum !== null) {
          await productsApi.inventory(productId, { quantity: stockNum, track_inventory: trackStock });
        }
      }
      qc.invalidateQueries({ queryKey: ['products'] });
      qc.invalidateQueries({ queryKey: ['dashboard'] });
      router.back();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setSaving(false);
    }
  };

  if (!isNew && product.isLoading) return <Screen title="Product" back><Loading /></Screen>;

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
            {!staff ? (
              <View style={{ flexDirection: 'row', gap: 10, marginTop: 12 }}>
                <Button title="Gallery" variant="secondary" onPress={() => pickImage(false)} loading={uploading} />
                {Platform.OS !== 'web' ? <Button title="Camera" variant="secondary" onPress={() => pickImage(true)} disabled={uploading} /> : null}
              </View>
            ) : null}
          </Card>

          <Field label="Name" value={name} onChangeText={setName} editable={!staff} />
          {isNew ? <Field label="Description" value={description} onChangeText={setDescription} multiline style={{ minHeight: 70 }} /> : null}
          <Field label="Price (₹)" value={price} onChangeText={setPrice} keyboardType="decimal-pad" editable={!staff} />
          <Field label="Stock quantity" value={stock} onChangeText={setStock} keyboardType="number-pad" placeholder="Leave empty to not track" />
          <View style={[styles.row, { alignItems: 'center', marginBottom: 12 }]}>
            <Text style={styles.text}>Track stock</Text>
            <Switch value={trackStock} onValueChange={setTrackStock} trackColor={{ true: colors.success, false: '#d1d5db' }} />
          </View>
          {isNew && !grocery ? (
            <View style={[styles.row, { alignItems: 'center', marginBottom: 12 }]}>
              <Text style={styles.text}>Vegetarian</Text>
              <Switch value={isVeg} onValueChange={setIsVeg} trackColor={{ true: colors.success, false: '#d1d5db' }} />
            </View>
          ) : null}
          {isNew ? (
            <Card>
              <Text style={styles.h2}>Category</Text>
              {categories.isLoading ? <Text style={styles.muted}>Loading…</Text> : null}
              {categories.isError ? <Text style={styles.error}>{errorMessage(categories.error)}</Text> : null}
              <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
                {(categories.data ?? []).map((c) => (
                  <Pressable key={c.id} onPress={() => setCategoryId(c.id)}>
                    <Badge text={c.name} color={categoryId === c.id ? colors.primary : colors.muted} />
                  </Pressable>
                ))}
              </View>
            </Card>
          ) : null}
          {isNew ? <Text style={[styles.muted, { marginBottom: 12, fontSize: 12 }]}>New products may need admin approval before customers see them.</Text> : null}
          <Button title={isNew ? 'Add product' : 'Save changes'} onPress={save} loading={saving} disabled={uploading} />
        </ScrollView>
      </KeyboardAvoidingView>
    </Screen>
  );
}
