import React, { useState } from 'react';
import { Alert } from 'react-native';
import { router } from 'expo-router';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import { errorMessage } from '@/api/client';
import { Button, Card, Field, Label, Muted, Screen, Title } from '@/components/ui';
import { useAuthStore } from '@/store/auth';

type Errors = Record<string, string>;

function fieldErrors(err: unknown): Errors {
  const raw = (err as { errors?: Record<string, string[] | string> } | null)?.errors;
  if (!raw || typeof raw !== 'object') return {};
  return Object.fromEntries(Object.entries(raw).map(([k, v]) => [k, Array.isArray(v) ? v[0] : String(v)]));
}

/** Edit vehicle details and payout bank account for the active role. */
export default function ProfileEdit() {
  const { role, profile, refreshProfile } = useAuthStore();
  const isDriver = role === 'driver';
  const api = isDriver ? driverApi : partnerApi;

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

  const saveVehicle = async () => {
    setSavingVehicle(true);
    setVehicleErrors({});
    try {
      const body: Record<string, string> = {};
      if (vehicleNumber.trim()) body.vehicle_number = vehicleNumber.trim().toUpperCase();
      if (vehicleModel.trim()) body.vehicle_model = vehicleModel.trim();
      if (vehicleColor.trim()) body.vehicle_color = vehicleColor.trim();
      await api.update(body);
      await refreshProfile();
      Alert.alert('Saved', 'Your vehicle details were updated.');
    } catch (err) {
      setVehicleErrors(fieldErrors(err));
      Alert.alert('Could not save', errorMessage(err));
    } finally {
      setSavingVehicle(false);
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
        <Label>Vehicle</Label>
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
