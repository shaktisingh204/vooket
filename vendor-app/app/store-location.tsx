import React, { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Alert, KeyboardAvoidingView, Platform, Pressable, ScrollView, Text, TextInput, View } from 'react-native';
import { router } from 'expo-router';
import * as Location from 'expo-location';
import MapView, { Marker, PROVIDER_DEFAULT, PROVIDER_GOOGLE, type Region } from 'react-native-maps';
import { Ionicons } from '@expo/vector-icons';
import { Badge, Button, Card, Field, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { nativeMapAvailable } from '@/lib/config';
import type { PlaceResult, Serviceability, VendorProfileDetails } from '@/lib/accountTypes';
import { geoApi, profileApi } from '@/repositories/account';
import { isDarkStoreStaff, useAuthStore } from '@/store/authStore';

type Point = { latitude: number; longitude: number };

const DEFAULT_CENTER: Point = { latitude: 28.6139, longitude: 77.209 };
const DELTA = { latitudeDelta: 0.01, longitudeDelta: 0.01 };

const toPoint = (lat: unknown, lng: unknown): Point | null => {
  const latitude = Number(lat);
  const longitude = Number(lng);
  if (lat === null || lat === undefined || lat === '' || lng === null || lng === undefined || lng === '') return null;
  return Number.isFinite(latitude) && Number.isFinite(longitude) ? { latitude, longitude } : null;
};

const REASONS: Record<string, string> = {
  NO_ZONE_DEFINED: 'No delivery zones are set up yet. Admin will assign one.',
  OUTSIDE_ZONE: 'This pin is outside every delivery zone. Customers may not see your store.',
  SERVICE_DISABLED: 'This service is switched off in this zone.',
};

/**
 * Owner-only: set the store address and its map pin. Search an address,
 * use the device location, or tap/drag the pin on the map. The pin is what
 * dispatch and delivery-radius checks use; the address is shown to partners.
 */
export default function StoreLocationScreen() {
  const user = useAuthStore((s) => s.user);
  const refreshProfile = useAuthStore((s) => s.refreshProfile);
  const vendor = user?.vendor as VendorProfileDetails | null | undefined;
  const staff = isDarkStoreStaff(user);
  const service: 'food' | 'grocery' = vendor?.vendor_type === 'grocery' ? 'grocery' : 'food';
  const showMap = nativeMapAvailable();

  const [address, setAddress] = useState(vendor?.address ?? '');
  const [pin, setPin] = useState<Point | null>(toPoint(vendor?.latitude, vendor?.longitude));
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<PlaceResult[]>([]);
  const [searching, setSearching] = useState(false);
  const [searchError, setSearchError] = useState<string | null>(null);
  const [locating, setLocating] = useState(false);
  const [resolving, setResolving] = useState(false);
  const [zone, setZone] = useState<Serviceability | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const mapRef = useRef<MapView | null>(null);

  // Debounced address search through the backend geocoder.
  useEffect(() => {
    const term = query.trim();
    if (term.length < 3) {
      setResults([]);
      setSearchError(null);
      return;
    }
    let cancelled = false;
    const id = setTimeout(async () => {
      setSearching(true);
      try {
        const res = await geoApi.search(term);
        if (!cancelled) {
          setResults(res.results ?? []);
          setSearchError((res.results ?? []).length ? null : 'No matching addresses.');
        }
      } catch (e) {
        if (!cancelled) setSearchError(errorMessage(e));
      } finally {
        if (!cancelled) setSearching(false);
      }
    }, 400);
    return () => {
      cancelled = true;
      clearTimeout(id);
    };
  }, [query]);

  // Zone check for the current pin.
  useEffect(() => {
    if (!pin) {
      setZone(null);
      return;
    }
    let cancelled = false;
    geoApi
      .serviceability(pin.latitude, pin.longitude, service)
      .then((z) => !cancelled && setZone(z))
      .catch(() => !cancelled && setZone(null));
    return () => {
      cancelled = true;
    };
  }, [pin, service]);

  const movePin = (next: Point) => {
    setPin(next);
    mapRef.current?.animateToRegion({ ...next, ...DELTA }, 400);
  };

  /** Fill the address from the pin (the vendor can still edit it). */
  const reverse = async (point: Point) => {
    setResolving(true);
    try {
      const place = await geoApi.reverse(point.latitude, point.longitude);
      const text = place.formatted_address || place.address;
      if (text) setAddress(text);
    } catch {
      // keep whatever the vendor typed; the pin is what matters for dispatch
    } finally {
      setResolving(false);
    }
  };

  const choose = async (place: PlaceResult) => {
    setResults([]);
    setQuery('');
    let resolved = place;
    if ((resolved.latitude === null || resolved.longitude === null) && resolved.place_id) {
      try {
        resolved = await geoApi.details(resolved.place_id);
      } catch (e) {
        setSearchError(errorMessage(e));
        return;
      }
    }
    const point = toPoint(resolved.latitude, resolved.longitude);
    if (!point) {
      setSearchError('That place has no map position. Try another result or drop the pin.');
      return;
    }
    setAddress(resolved.formatted_address || resolved.address || resolved.text || resolved.main);
    movePin(point);
  };

  const useMyLocation = async () => {
    setLocating(true);
    setError(null);
    try {
      const perm = await Location.requestForegroundPermissionsAsync();
      if (!perm.granted) {
        Alert.alert('Location permission needed', 'Allow location access, or search the address instead.');
        return;
      }
      const pos = await Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.High });
      const point = { latitude: pos.coords.latitude, longitude: pos.coords.longitude };
      movePin(point);
      await reverse(point);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setLocating(false);
    }
  };

  const onMapPin = (point: Point) => {
    setPin(point);
    void reverse(point);
  };

  const save = async () => {
    if (!address.trim()) {
      setError('Enter the store address.');
      return;
    }
    if (!pin) {
      setError('Set the map pin: search an address, use your location or tap the map.');
      return;
    }
    setSaving(true);
    setError(null);
    try {
      await profileApi.update({
        address: address.trim(),
        latitude: Number(pin.latitude.toFixed(7)),
        longitude: Number(pin.longitude.toFixed(7)),
      });
      await refreshProfile();
      router.back();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setSaving(false);
    }
  };

  if (staff || !vendor) {
    return (
      <Screen title="Store location" back>
        <View style={styles.center}>
          <Text style={styles.muted}>Only the store owner can change the store location.</Text>
        </View>
      </Screen>
    );
  }

  const initialRegion: Region = { ...(pin ?? DEFAULT_CENTER), ...(pin ? DELTA : { latitudeDelta: 0.2, longitudeDelta: 0.2 }) };

  return (
    <Screen title="Store location" back>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
          {error ? <Text style={styles.error}>{error}</Text> : null}

          <View style={{ marginBottom: 8 }}>
            <Text style={styles.label}>Search address</Text>
            <View style={{ flexDirection: 'row', alignItems: 'center' }}>
              <TextInput
                value={query}
                onChangeText={setQuery}
                placeholder="Building, street or area"
                placeholderTextColor="#9ca3af"
                style={[styles.input, { flex: 1 }]}
                autoCorrect={false}
                returnKeyType="search"
                accessibilityLabel="Search address"
              />
              {searching ? <ActivityIndicator color={colors.primary} style={{ marginLeft: 8 }} /> : null}
            </View>
          </View>
          {searchError ? <Text style={[styles.muted, { marginBottom: 8 }]}>{searchError}</Text> : null}
          {results.length ? (
            <Card style={{ paddingVertical: 4 }}>
              {results.slice(0, 6).map((r) => (
                <Pressable
                  key={r.id}
                  onPress={() => void choose(r)}
                  accessibilityRole="button"
                  style={{ paddingVertical: 10, flexDirection: 'row', gap: 10, alignItems: 'center' }}
                >
                  <Ionicons name="location-outline" size={18} color={colors.muted} />
                  <View style={{ flex: 1 }}>
                    <Text style={styles.bold} numberOfLines={1}>
                      {r.main}
                    </Text>
                    {r.secondary ? (
                      <Text style={[styles.muted, { fontSize: 12 }]} numberOfLines={1}>
                        {r.secondary}
                      </Text>
                    ) : null}
                  </View>
                </Pressable>
              ))}
            </Card>
          ) : null}

          <Button title="Use my current location" variant="secondary" onPress={useMyLocation} loading={locating} style={{ marginBottom: 12 }} />

          {showMap ? (
            <View style={{ height: 280, borderRadius: 12, overflow: 'hidden', marginBottom: 8, borderWidth: 1, borderColor: colors.border }}>
              <MapView
                ref={mapRef}
                style={{ flex: 1 }}
                provider={Platform.OS === 'android' ? PROVIDER_GOOGLE : PROVIDER_DEFAULT}
                initialRegion={initialRegion}
                onPress={(e) => onMapPin(e.nativeEvent.coordinate)}
                onLongPress={(e) => onMapPin(e.nativeEvent.coordinate)}
              >
                {pin ? (
                  <Marker coordinate={pin} draggable pinColor={colors.primary} onDragEnd={(e) => onMapPin(e.nativeEvent.coordinate)} />
                ) : null}
              </MapView>
            </View>
          ) : (
            <Card>
              <Text style={styles.muted}>
                The map is not available on this device. Search the address or use your current location to place the pin.
              </Text>
            </Card>
          )}
          {showMap ? <Text style={[styles.muted, { fontSize: 12, marginBottom: 12 }]}>Tap the map or drag the pin to your store's entrance.</Text> : null}

          <Card>
            <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
              <Text style={styles.bold}>Pin</Text>
              {pin ? (
                <Text style={[styles.text, { fontVariant: ['tabular-nums'] }]}>
                  {pin.latitude.toFixed(5)}, {pin.longitude.toFixed(5)}
                </Text>
              ) : (
                <Text style={styles.muted}>Not set</Text>
              )}
            </View>
            {zone ? (
              <View style={{ marginTop: 8 }}>
                {zone.serviceable && zone.zone ? (
                  <Badge text={`Delivery zone: ${zone.zone.name}`} color={colors.success} />
                ) : (
                  <Text style={[styles.muted, { color: colors.warn }]}>{REASONS[zone.reason ?? ''] ?? 'Outside the delivery area.'}</Text>
                )}
              </View>
            ) : null}
          </Card>

          <Field
            label={resolving ? 'Store address (finding address…)' : 'Store address'}
            value={address}
            onChangeText={setAddress}
            multiline
            style={{ minHeight: 70, textAlignVertical: 'top' }}
            placeholder="Shop number, building, street, area, city"
          />

          <Button title="Save location" onPress={save} loading={saving} />
        </ScrollView>
      </KeyboardAvoidingView>
    </Screen>
  );
}
