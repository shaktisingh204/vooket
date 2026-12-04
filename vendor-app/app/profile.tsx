import React, { useEffect, useState } from 'react';
import { Alert, Image, KeyboardAvoidingView, Platform, Pressable, ScrollView, Text, View } from 'react-native';
import { router } from 'expo-router';
import * as ImagePicker from 'expo-image-picker';
import { Ionicons } from '@expo/vector-icons';
import { Button, Card, Field, Screen, colors, styles } from '@/components/ui';
import { ApiError, errorMessage } from '@/lib/api';
import type { VendorProfileDetails } from '@/lib/accountTypes';
import { profileApi, type ImageType, type ProfileUpdate } from '@/repositories/account';
import { GeographyPicker } from '@/components/GeographyPicker';
import { geoServiceFor, geographyError, geographyFrom, geographyPayload, sameGeography, type GeographyValue } from '@/lib/geography';
import { isDarkStoreStaff, useAuthStore } from '@/store/authStore';

type Form = {
  business_name: string;
  owner_name: string;
  email: string;
  phone: string;
  gst_number: string;
  pan_number: string;
  fssai_number: string;
};

const FIELDS: (keyof Form)[] = ['business_name', 'owner_name', 'email', 'phone', 'gst_number', 'pan_number', 'fssai_number'];

function fromVendor(v: VendorProfileDetails | null | undefined): Form {
  return {
    business_name: v?.business_name ?? '',
    owner_name: v?.owner_name ?? '',
    email: v?.email ?? '',
    phone: v?.phone ?? '',
    gst_number: v?.gst_number ?? '',
    pan_number: v?.pan_number ?? '',
    fssai_number: v?.fssai_number ?? '',
  };
}

function ImageSlot({
  label,
  type,
  value,
  onChange,
  wide,
}: {
  label: string;
  type: ImageType;
  value: string | null;
  onChange: (url: string | null) => void;
  wide?: boolean;
}) {
  const [busy, setBusy] = useState(false);

  const pick = async (camera: boolean) => {
    const perm = camera ? await ImagePicker.requestCameraPermissionsAsync() : await ImagePicker.requestMediaLibraryPermissionsAsync();
    if (!perm.granted) {
      Alert.alert('Permission needed', `Allow access to choose a ${label.toLowerCase()}.`);
      return;
    }
    const opts: ImagePicker.ImagePickerOptions = {
      mediaTypes: ['images'],
      quality: 0.75,
      allowsEditing: true,
      aspect: wide ? [16, 9] : [1, 1],
    };
    const res = camera ? await ImagePicker.launchCameraAsync(opts) : await ImagePicker.launchImageLibraryAsync(opts);
    const asset = res.canceled ? null : res.assets?.[0];
    if (!asset) return;
    if (asset.fileSize && asset.fileSize > 4 * 1024 * 1024) {
      Alert.alert('Image too large', 'Choose an image under 4 MB.');
      return;
    }
    setBusy(true);
    try {
      const uploaded = await profileApi.uploadImage(type, asset.uri, asset.mimeType, asset.fileName);
      onChange(uploaded[type] ?? null);
    } catch (e) {
      Alert.alert('Upload failed', errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const choose = () =>
    Platform.OS === 'web'
      ? pick(false)
      : Alert.alert(label, undefined, [
          { text: 'Take photo', onPress: () => void pick(true) },
          { text: 'Choose from gallery', onPress: () => void pick(false) },
          { text: 'Cancel', style: 'cancel' },
        ]);

  const size = wide ? { width: '100%' as const, aspectRatio: 16 / 9 } : { width: 96, height: 96 };

  return (
    <View style={{ marginBottom: 14 }}>
      <Text style={styles.label}>{label}</Text>
      {value ? (
        <Image source={{ uri: value }} style={[size, { borderRadius: 12, backgroundColor: '#eee' }]} accessibilityLabel={label} />
      ) : (
        <View style={[size, { borderRadius: 12, backgroundColor: '#f1f0ee', alignItems: 'center', justifyContent: 'center' }]}>
          <Ionicons name="image-outline" size={24} color={colors.muted} />
        </View>
      )}
      <View style={{ flexDirection: 'row', gap: 10, marginTop: 8 }}>
        <Button title={value ? 'Replace' : 'Upload'} variant="secondary" onPress={choose} loading={busy} style={{ flex: 1 }} />
        {value ? (
          <Button
            title="Remove"
            variant="danger"
            disabled={busy}
            style={{ flex: 1 }}
            onPress={() =>
              Alert.alert(`Remove ${label.toLowerCase()}?`, 'It is deleted when you save.', [
                { text: 'Cancel', style: 'cancel' },
                { text: 'Remove', style: 'destructive', onPress: () => onChange(null) },
              ])
            }
          />
        ) : null}
      </View>
    </View>
  );
}

/** Owner-only: edit business information, business contact, tax IDs, logo and cover image. */
export default function ProfileScreen() {
  const user = useAuthStore((s) => s.user);
  const refreshProfile = useAuthStore((s) => s.refreshProfile);
  const vendor = user?.vendor as VendorProfileDetails | null | undefined;
  const staff = isDarkStoreStaff(user);

  const [form, setForm] = useState<Form>(() => fromVendor(vendor));
  const [logo, setLogo] = useState<string | null>(vendor?.logo ?? null);
  const [cover, setCover] = useState<string | null>(vendor?.cover_image ?? null);
  const [geography, setGeography] = useState<GeographyValue>(() => geographyFrom(vendor));
  const [errors, setErrors] = useState<Partial<Record<string, string>>>({});
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    void refreshProfile();
  }, [refreshProfile]);

  // Re-seed once the fresh profile arrives, unless the vendor already started typing.
  const [touched, setTouched] = useState(false);
  useEffect(() => {
    if (touched || !vendor) return;
    setForm(fromVendor(vendor));
    setLogo(vendor.logo ?? null);
    setCover(vendor.cover_image ?? null);
    setGeography(geographyFrom(vendor));
  }, [vendor, touched]);

  const set = (key: keyof Form) => (value: string) => {
    setTouched(true);
    setErrors((e) => ({ ...e, [key]: undefined }));
    setForm((f) => ({ ...f, [key]: key === 'phone' ? value.replace(/\D/g, '').slice(0, 15) : value }));
  };

  if (staff || !vendor) {
    return (
      <Screen title="Business profile" back>
        <View style={styles.center}>
          <Text style={styles.muted}>Only the store owner can edit the business profile.</Text>
        </View>
      </Screen>
    );
  }

  const isRestaurant = vendor.vendor_type === 'restaurant';
  // A live (or suspended, previously live) store's zone is moved by an admin
  // only (the API ignores a pick).
  const geographyLocked = vendor.status === 'approved' || vendor.status === 'suspended' || Boolean(vendor.approved_at);

  const validate = (): Partial<Record<string, string>> => {
    const next: Partial<Record<string, string>> = {};
    if (!form.business_name.trim()) next.business_name = 'Enter the business name.';
    if (form.email.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email.trim())) next.email = 'Enter a valid email address.';
    if (form.phone && (form.phone.length < 7 || form.phone.length > 15)) next.phone = 'Enter 7 to 15 digits.';
    // A changed FSSAI number is printed on the customer restaurant page.
    const fssai = form.fssai_number.replace(/\s+/g, '');
    if (fssai && form.fssai_number.trim() !== (vendor.fssai_number ?? '').trim() && !/^\d{14}$/.test(fssai)) {
      next.fssai_number = 'Enter the 14-digit FSSAI licence number.';
    }
    // Only checked once the owner touches the location: an older store with
    // no zone yet can still save its other details.
    const locationChanged = !geographyLocked && !sameGeography(geography, geographyFrom(vendor));
    const locationError = locationChanged ? geographyError(geography) : null;
    if (locationError) next.zone_id = locationError;
    return next;
  };

  const save = async () => {
    const found = validate();
    setErrors(found);
    if (Object.keys(found).length) return;
    setSaving(true);
    setError(null);
    const body: ProfileUpdate = {};
    // Blank optional fields are left as they are (the API rejects empty strings).
    FIELDS.forEach((k) => {
      const v = form[k].trim();
      if (v) body[k] = v;
    });
    if (logo !== (vendor.logo ?? null)) body.logo = logo;
    if (cover !== (vendor.cover_image ?? null)) body.cover_image = cover;
    if (!geographyLocked && !sameGeography(geography, geographyFrom(vendor))) Object.assign(body, geographyPayload(geography));
    try {
      await profileApi.update(body);
      await refreshProfile();
      setTouched(false);
      Alert.alert('Saved', 'Your business profile was updated.');
    } catch (e) {
      if (e instanceof ApiError && e.errors) {
        setErrors(Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]])));
      }
      setError(errorMessage(e));
    } finally {
      setSaving(false);
    }
  };

  const fieldError = (k: string) => (errors[k] ? <Text style={[styles.error, { marginTop: -8 }]}>{errors[k]}</Text> : null);

  return (
    <Screen title="Business profile" back>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
          {error ? <Text style={styles.error}>{error}</Text> : null}
          <Card>
            <Text style={styles.h2}>Business information</Text>
            <Field label="Business name" value={form.business_name} onChangeText={set('business_name')} />
            {fieldError('business_name')}
            <Field label="Owner name" value={form.owner_name} onChangeText={set('owner_name')} />
            {fieldError('owner_name')}
          </Card>

          <Card>
            <Text style={styles.h2}>Business contact</Text>
            <Text style={[styles.muted, { marginBottom: 10, fontSize: 12 }]}>
              Shown to customers and support. Your login phone and email do not change.
            </Text>
            <Field
              label="Contact phone"
              value={form.phone}
              onChangeText={set('phone')}
              keyboardType="phone-pad"
              placeholder="10-digit mobile or landline"
            />
            {fieldError('phone')}
            <Field
              label="Contact email"
              value={form.email}
              onChangeText={set('email')}
              keyboardType="email-address"
              autoCapitalize="none"
              autoCorrect={false}
            />
            {fieldError('email')}
          </Card>

          <Card>
            <Text style={styles.h2}>Logo & cover</Text>
            <ImageSlot label="Logo" type="logo" value={logo} onChange={(v) => { setTouched(true); setLogo(v); }} />
            <ImageSlot label="Cover image" type="cover_image" value={cover} onChange={(v) => { setTouched(true); setCover(v); }} wide />
          </Card>

          <Card>
            <Text style={styles.h2}>Service area</Text>
            <Text style={[styles.muted, { marginBottom: 10, fontSize: 12 }]}>
              {geographyLocked
                ? `Your ${isRestaurant ? 'restaurant' : 'store'} is live in this zone. To move it to another zone, contact Vooket support.`
                : `The state, district and zone your ${isRestaurant ? 'restaurant' : 'store'} delivers from.`}
            </Text>
            <GeographyPicker
              value={geography}
              disabled={geographyLocked}
              service={geoServiceFor(vendor.vendor_type)}
              error={errors.zone_id ?? errors.district_id ?? errors.state_id ?? null}
              onChange={(next) => {
                setTouched(true);
                setErrors((e) => ({ ...e, zone_id: undefined, district_id: undefined, state_id: undefined }));
                setGeography(next);
              }}
            />
          </Card>

          <Pressable onPress={() => router.push('/store-location')} accessibilityRole="button">
            <Card style={{ flexDirection: 'row', alignItems: 'center', gap: 12 }}>
              <Ionicons name="location-outline" size={22} color={colors.primary} />
              <View style={{ flex: 1 }}>
                <Text style={styles.bold}>Store address & map pin</Text>
                <Text style={styles.muted} numberOfLines={2}>
                  {vendor.address || 'Not set yet'}
                </Text>
              </View>
              <Ionicons name="chevron-forward" size={18} color={colors.muted} />
            </Card>
          </Pressable>

          <Pressable onPress={() => router.push('/voice-prompts')} accessibilityRole="button">
            <Card style={{ flexDirection: 'row', alignItems: 'center', gap: 12 }}>
              <Ionicons name="musical-notes-outline" size={22} color={colors.primary} />
              <View style={{ flex: 1 }}>
                <Text style={styles.bold}>Notification sounds</Text>
                <Text style={styles.muted} numberOfLines={2}>
                  Pick a voice clip for new orders & lifecycle pushes
                </Text>
              </View>
              <Ionicons name="chevron-forward" size={18} color={colors.muted} />
            </Card>
          </Pressable>

          <Pressable onPress={() => router.push('/onboarding-fee')} accessibilityRole="button">
            <Card style={{ flexDirection: 'row', alignItems: 'center', gap: 12 }}>
              <Ionicons name="receipt-outline" size={22} color={colors.primary} />
              <View style={{ flex: 1 }}>
                <Text style={styles.bold}>Listing fee</Text>
                <Text style={styles.muted} numberOfLines={2}>
                  Prepay status or EMI installments
                </Text>
              </View>
              <Ionicons name="chevron-forward" size={18} color={colors.muted} />
            </Card>
          </Pressable>

          <Card>
            <Text style={styles.h2}>Tax & licences</Text>
            <Field label="GST number" value={form.gst_number} onChangeText={set('gst_number')} autoCapitalize="characters" />
            {fieldError('gst_number')}
            <Field label="PAN number" value={form.pan_number} onChangeText={set('pan_number')} autoCapitalize="characters" />
            {fieldError('pan_number')}
            {isRestaurant ? (
              <>
                <Field label="FSSAI licence number" value={form.fssai_number} onChangeText={set('fssai_number')} keyboardType="number-pad" maxLength={20} placeholder="14 digits" />
                {fieldError('fssai_number')}
                <Text style={{ marginTop: -6, marginBottom: 10, fontSize: 12, color: colors.muted }}>Shown to customers on your restaurant page as “FSSAI Lic. No.”.</Text>
              </>
            ) : null}
          </Card>

          <Button title="Save changes" onPress={save} loading={saving} />
        </ScrollView>
      </KeyboardAvoidingView>
    </Screen>
  );
}
