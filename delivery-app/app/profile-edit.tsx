import React, { useState } from 'react';
import { Alert, Image, View } from 'react-native';
import * as ImagePicker from 'expo-image-picker';
import { router } from 'expo-router';
import { useQuery } from '@tanstack/react-query';
import { catalogApi, driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import { errorMessage } from '@/api/client';
import { profilePhotoApi } from '@/api/auth';
import type { DeliveryPartner, Driver } from '@/api/types';
import { Button, Card, Field, Label, Muted, Screen, Segmented, Title, colors } from '@/components/ui';
import { isApproved, useAuthStore } from '@/store/auth';
import { isValidPincode } from '@/lib/format';

type Errors = Record<string, string>;

function fieldErrors(err: unknown): Errors {
  const raw = (err as { errors?: Record<string, string[] | string> } | null)?.errors;
  if (!raw || typeof raw !== 'object') return {};
  return Object.fromEntries(Object.entries(raw).map(([k, v]) => [k, Array.isArray(v) ? v[0] : String(v)]));
}

/** Edit personal details, vehicle and payout bank account for the active role. */
export default function ProfileEdit() {
  const { role, profile, refreshProfile, setOnline } = useAuthStore();
  const isDriver = role === 'driver';
  const api = isDriver ? driverApi : partnerApi;

  const [address, setAddress] = useState(String(profile?.address ?? ''));
  const [city, setCity] = useState(String(profile?.city ?? ''));
  const [addressState, setAddressState] = useState(String(profile?.state ?? ''));
  const [pincode, setPincode] = useState(String(profile?.pincode ?? ''));
  const [savingAddress, setSavingAddress] = useState(false);
  const [addressErrors, setAddressErrors] = useState<Errors>({});
  const [photoUri, setPhotoUri] = useState<string | null>(profile?.profile_photo_url ?? null);
  const [uploadingPhoto, setUploadingPhoto] = useState(false);

  const initialVehicleTypeId = isDriver ? ((profile as Driver | null)?.vehicle_type_id ?? null) : null;
  const initialPartnerVehicle = isDriver ? null : ((profile as DeliveryPartner | null)?.vehicle_type ?? null);
  const [vehicleTypeId, setVehicleTypeId] = useState<number | null>(initialVehicleTypeId);
  const [partnerVehicle, setPartnerVehicle] = useState<string>(initialPartnerVehicle ?? 'bike');
  const vehicleTypes = useQuery({ queryKey: ['vehicle-types'], queryFn: catalogApi.vehicleTypes, enabled: isDriver });
  const [vehicleNumber, setVehicleNumber] = useState(String(profile?.vehicle_number ?? ''));
  const [vehicleModel, setVehicleModel] = useState(String(profile?.vehicle_model ?? ''));
  const [vehicleColor, setVehicleColor] = useState(String(profile?.vehicle_color ?? ''));
  const [savingVehicle, setSavingVehicle] = useState(false);
  const [vehicleErrors, setVehicleErrors] = useState<Errors>({});

  const [accountName, setAccountName] = useState(String(profile?.bank_account_name ?? ''));
  const [accountNumber, setAccountNumber] = useState('');
  const [ifsc, setIfsc] = useState(String(profile?.bank_ifsc ?? ''));
  const [bankName, setBankName] = useState(String(profile?.bank_name ?? ''));
  const [savingBank, setSavingBank] = useState(false);
  const [bankErrors, setBankErrors] = useState<Errors>({});

  const vehicleTypeChanged = isDriver
    ? !!vehicleTypeId && vehicleTypeId !== initialVehicleTypeId
    : !!partnerVehicle && partnerVehicle !== initialPartnerVehicle;

  const saveVehicle = () => {
    if (!vehicleTypeChanged) {
      void submitVehicle();
      return;
    }
    // The server sends the profile back to review on a vehicle type change.
    Alert.alert(
      'Change vehicle type?',
      'Your profile goes back for verification and you will be offline until our team approves the new vehicle. Upload its RC and insurance on the Documents screen.',
      [
        { text: 'Cancel', style: 'cancel' },
        { text: 'Change and re-verify', style: 'destructive', onPress: () => void submitVehicle() },
      ],
    );
  };

  const submitVehicle = async () => {
    setSavingVehicle(true);
    setVehicleErrors({});
    try {
      const body: Record<string, string | number> = {};
      // Only send the vehicle type when it changed (a change is re-verified).
      if (isDriver && vehicleTypeChanged) body.vehicle_type_id = vehicleTypeId!;
      if (!isDriver && vehicleTypeChanged) body.vehicle_type = partnerVehicle;
      if (vehicleNumber.trim()) body.vehicle_number = vehicleNumber.trim().toUpperCase();
      if (vehicleModel.trim()) body.vehicle_model = vehicleModel.trim();
      if (vehicleColor.trim()) body.vehicle_color = vehicleColor.trim();
      await api.update(body);
      const updated = await refreshProfile();
      if (vehicleTypeChanged && updated && !isApproved(updated)) {
        setOnline(false);
        Alert.alert('Sent for verification', 'Your new vehicle is being reviewed. You can go online once it is approved.');
        router.replace('/status');
        return;
      }
      Alert.alert('Saved', 'Your vehicle details were updated.');
    } catch (err) {
      setVehicleErrors(fieldErrors(err));
      Alert.alert('Could not save', errorMessage(err));
    } finally {
      setSavingVehicle(false);
    }
  };

  const changePhoto = async () => {
    const perm = await ImagePicker.requestMediaLibraryPermissionsAsync();
    if (!perm.granted) {
      Alert.alert('Permission needed', 'Allow photo access to set your profile photo.');
      return;
    }
    const res = await ImagePicker.launchImageLibraryAsync({ quality: 0.5, mediaTypes: ['images'], allowsEditing: true, aspect: [1, 1] });
    const asset = res.assets?.[0];
    if (res.canceled || !asset) return;

    setUploadingPhoto(true);
    try {
      await profilePhotoApi.upload({ uri: asset.uri, name: asset.fileName ?? 'profile.jpg', type: asset.mimeType ?? 'image/jpeg' });
      const updated = await refreshProfile();
      setPhotoUri(updated?.profile_photo_url ?? asset.uri);
      Alert.alert('Saved', 'Your profile photo was updated.');
    } catch (err) {
      Alert.alert('Could not upload photo', errorMessage(err));
    } finally {
      setUploadingPhoto(false);
    }
  };

  const saveAddress = async () => {
    const errors: Errors = {};
    if (!address.trim()) errors.address = 'Enter your address';
    if (pincode.trim() && !isValidPincode(pincode)) errors.pincode = 'Enter a valid 6-digit PIN code';
    setAddressErrors(errors);
    if (Object.keys(errors).length > 0) return;

    setSavingAddress(true);
    try {
      await api.update({
        address: address.trim(),
        city: city.trim() || null,
        state: addressState.trim() || null,
        pincode: pincode.trim() || null,
      });
      await refreshProfile();
      Alert.alert('Saved', 'Your address was updated.');
    } catch (err) {
      setAddressErrors(fieldErrors(err));
      Alert.alert('Could not save', errorMessage(err));
    } finally {
      setSavingAddress(false);
    }
  };

  const saveBank = async () => {
    const errors: Errors = {};
    if (!accountName.trim()) errors.bank_account_name = 'Enter the account holder name';
    if (!/^\d{6,30}$/.test(accountNumber.trim())) errors.bank_account_number = 'Enter the full account number';
    if (!/^[A-Za-z]{4}0[A-Za-z0-9]{6}$/.test(ifsc.trim())) errors.bank_ifsc = 'Enter a valid 11-character IFSC';
    setBankErrors(errors);
    if (Object.keys(errors).length > 0) return;

    setSavingBank(true);
    try {
      await api.updateBank({
        bank_account_name: accountName.trim(),
        bank_account_number: accountNumber.trim(),
        bank_ifsc: ifsc.trim().toUpperCase(),
        ...(bankName.trim() ? { bank_name: bankName.trim() } : {}),
      });
      await refreshProfile();
      setAccountNumber('');
      Alert.alert('Saved', 'Your bank account was updated.');
    } catch (err) {
      setBankErrors(fieldErrors(err));
      Alert.alert('Could not save', errorMessage(err));
    } finally {
      setSavingBank(false);
    }
  };

  return (
    <Screen>
      <Title sub="Changes may be re-checked by our team">Edit profile</Title>
      <Card>
        <Label>Personal details</Label>
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 12, marginBottom: 12 }}>
          {photoUri ? (
            <Image source={{ uri: photoUri }} style={{ width: 64, height: 64, borderRadius: 32 }} accessibilityLabel="Profile photo" />
          ) : (
            <View style={{ width: 64, height: 64, borderRadius: 32, backgroundColor: colors.border }} accessibilityLabel="No profile photo" />
          )}
          <View style={{ flex: 1 }}>
            <Muted style={{ marginBottom: 6 }}>Shown to our team and on customer tracking.</Muted>
            <Button title={photoUri ? 'Change photo' : 'Add photo'} variant="ghost" loading={uploadingPhoto} onPress={() => void changePhoto()} />
          </View>
        </View>
        <Field label="Address" value={address} onChangeText={setAddress} multiline maxLength={500} error={addressErrors.address} />
        <Field label="City" value={city} onChangeText={setCity} maxLength={100} error={addressErrors.city} />
        <Field label="State" value={addressState} onChangeText={setAddressState} maxLength={100} error={addressErrors.state} />
        <Field label="PIN code" value={pincode} onChangeText={setPincode} keyboardType="number-pad" maxLength={6} error={addressErrors.pincode} />
        <Button title="Save address" loading={savingAddress} onPress={() => void saveAddress()} />
      </Card>
      <Card>
        <Label>Vehicle</Label>
        <Muted style={{ marginBottom: 6 }}>Vehicle type</Muted>
        {isDriver ? (
          (vehicleTypes.data ?? []).filter((v) => v.is_active !== false).length ? (
            <Segmented
              value={String(vehicleTypeId ?? '')}
              onChange={(v) => setVehicleTypeId(Number(v))}
              options={(vehicleTypes.data ?? [])
                .filter((v) => v.is_active !== false)
                .map((v) => ({ value: String(v.id), label: v.name }))}
            />
          ) : (
            <Muted style={{ marginBottom: 12 }}>{vehicleTypes.isLoading ? 'Loading vehicle types…' : 'Vehicle types are unavailable right now.'}</Muted>
          )
        ) : (
          <Segmented
            value={partnerVehicle}
            onChange={setPartnerVehicle}
            options={['bike', 'scooter', 'bicycle', 'car'].map((v) => ({ value: v, label: v[0].toUpperCase() + v.slice(1) }))}
          />
        )}
        {vehicleTypeChanged ? (
          <Muted style={{ color: colors.warn, marginBottom: 8 }}>
            Changing the vehicle type sends your profile back for verification. You will be offline until it is approved.
          </Muted>
        ) : null}
        {vehicleErrors.vehicle_type_id || vehicleErrors.vehicle_type ? (
          <Muted style={{ color: colors.danger, marginBottom: 8 }}>{vehicleErrors.vehicle_type_id ?? vehicleErrors.vehicle_type}</Muted>
        ) : null}
        <Field label="Vehicle number" value={vehicleNumber} onChangeText={setVehicleNumber} autoCapitalize="characters" error={vehicleErrors.vehicle_number} />
        <Field label="Model" value={vehicleModel} onChangeText={setVehicleModel} error={vehicleErrors.vehicle_model} />
        <Field label="Colour" value={vehicleColor} onChangeText={setVehicleColor} error={vehicleErrors.vehicle_color} />
        <Button title="Save vehicle" loading={savingVehicle} onPress={saveVehicle} />
      </Card>
      <Card>
        <Label>Bank account for payouts</Label>
        <Muted>
          {profile?.bank_account_number ? `Current account ends in ${String(profile.bank_account_number).slice(-4)}.` : 'No bank account added yet.'}
        </Muted>
        <Field label="Account holder name" value={accountName} onChangeText={setAccountName} error={bankErrors.bank_account_name} />
        <Field
          label="Account number"
          value={accountNumber}
          onChangeText={setAccountNumber}
          keyboardType="number-pad"
          secureTextEntry
          error={bankErrors.bank_account_number}
        />
        <Field label="IFSC" value={ifsc} onChangeText={setIfsc} autoCapitalize="characters" maxLength={11} error={bankErrors.bank_ifsc} />
        <Field label="Bank name (optional)" value={bankName} onChangeText={setBankName} error={bankErrors.bank_name} />
        <Button title="Save bank account" loading={savingBank} onPress={saveBank} />
      </Card>
      <Button title="Done" variant="ghost" onPress={() => router.back()} />
    </Screen>
  );
}
