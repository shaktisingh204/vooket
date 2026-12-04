import React, { useEffect, useState } from 'react';
import { Pressable, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { router } from 'expo-router';
import { useQuery } from '@tanstack/react-query';
import { authApi, type PartnerRegistrationPayload } from '@/api/auth';
import { api, ApiError, errorMessage } from '@/api/client';
import { catalogApi } from '@/api/driver';
import type { OtpSendResult, PartnerRole } from '@/api/types';
import { Button, Card, ErrorText, Field, Label, Muted, Screen, colors } from '@/components/ui';
import { useAuthStore } from '@/store/auth';

function Chips<T extends string | number>({
  options,
  value,
  onChange,
}: {
  options: { value: T; label: string }[];
  value: T | null;
  onChange: (v: T) => void;
}) {
  return (
    <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginBottom: 12 }}>
      {options.map((o) => (
        <Pressable
          key={String(o.value)}
          onPress={() => onChange(o.value)}
          style={{
            paddingHorizontal: 12,
            paddingVertical: 8,
            borderRadius: 999,
            borderWidth: 1,
            borderColor: value === o.value ? colors.brand : colors.border,
            backgroundColor: value === o.value ? colors.brandSoft : colors.card,
          }}
        >
          <Text style={{ color: value === o.value ? colors.brandDark : colors.ink, fontWeight: '600' }}>{o.label}</Text>
        </Pressable>
      ))}
    </View>
  );
}

/**
 * Big Zomato/Rapido-style choice card used on step 1: a vendor applicant must
 * explicitly pick one of two partner types before entering the KYC form. The
 * two types stay separate downstream (DeliveryPartner vs Driver model), so
 * this picker is the single moment where that split is set.
 */
function TypeCard({
  active,
  title,
  blurb,
  pay,
  icon,
  onPress,
}: {
  active: boolean;
  title: string;
  blurb: string;
  pay: string;
  icon: keyof typeof Ionicons.glyphMap;
  onPress: () => void;
}) {
  return (
    <Pressable onPress={onPress}>
      <Card
        style={{
          borderWidth: 2,
          borderColor: active ? colors.brand : colors.border,
          backgroundColor: active ? colors.brandSoft : colors.card,
          gap: 10,
        }}
      >
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 12 }}>
          <View
            style={{
              width: 56,
              height: 56,
              borderRadius: 999,
              backgroundColor: active ? colors.brand : colors.brandSoft,
              alignItems: 'center',
              justifyContent: 'center',
            }}
          >
            <Ionicons name={icon} size={28} color={active ? '#fff' : colors.brandDark} />
          </View>
          <View style={{ flex: 1 }}>
            <Text style={{ fontSize: 17, fontWeight: '800', color: colors.ink }}>{title}</Text>
            <Text style={{ color: colors.brandDark, fontSize: 12, fontWeight: '700', marginTop: 2 }}>{pay}</Text>
          </View>
          <View
            style={{
              width: 22,
              height: 22,
              borderRadius: 999,
              borderWidth: 2,
              borderColor: active ? colors.brand : colors.border,
              alignItems: 'center',
              justifyContent: 'center',
            }}
          >
            {active ? <View style={{ width: 10, height: 10, borderRadius: 999, backgroundColor: colors.brand }} /> : null}
          </View>
        </View>
        <Text style={{ color: colors.ink, fontSize: 13, lineHeight: 18 }}>{blurb}</Text>
      </Card>
    </Pressable>
  );
}

export default function Register() {
  const startSession = useAuthStore((s) => s.startSession);
  // Null until the applicant picks on step 1. Nullable value lets the picker
  // read as "nothing chosen yet" instead of silently defaulting someone into
  // the delivery-partner track.
  const [role, setRole] = useState<PartnerRole | null>(null);
  const [step, setStep] = useState<'type' | 'form'>('type');
  const [f, setF] = useState({
    name: '',
    email: '',
    phone: '',
    password: '',
    vehicle_number: '',
    vehicle_model: '',
    vehicle_color: '',
    license_number: '',
    license_expiry: '',
    aadhar_number: '',
    pan_number: '',
    referral_code: '',
  });
  const [serviceType, setServiceType] = useState<'food' | 'grocery'>('food');
  const [vehicleType, setVehicleType] = useState<string>('bike');
  const [vehicleTypeId, setVehicleTypeId] = useState<number | null>(null);
  const [zoneId, setZoneId] = useState<number | null>(null);
  const [otp, setOtp] = useState('');
  const [otpToken, setOtpToken] = useState<string | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const zones = useQuery({ queryKey: ['zones'], queryFn: catalogApi.zones });
  const vehicles = useQuery({ queryKey: ['vehicle-types'], queryFn: catalogApi.vehicleTypes, enabled: role === 'driver' });

  useEffect(() => {
    if (!zoneId && zones.data?.length) setZoneId(zones.data[0].id);
  }, [zones.data, zoneId]);

  const set = (k: keyof typeof f) => (v: string) => setF((p) => ({ ...p, [k]: v }));

  const sendPhoneOtp = async () => {
    setError(null);
    try {
      const res = await api<OtpSendResult>('/auth/otp/send', {
        method: 'POST',
        body: { phone: f.phone, purpose: 'verify', country_code: '+91' },
        noRefresh: true,
      });
      setOtpToken(res.token);
    } catch (err) {
      setError(errorMessage(err, 'Could not send OTP'));
    }
  };

  const submit = async () => {
    if (!role) return;
    setBusy(true);
    setError(null);
    setErrors({});
    const { referral_code: referralCode, ...fields } = f;
    const body: PartnerRegistrationPayload & { otp?: string; otp_token?: string } = {
      role,
      ...fields,
      ...(referralCode.trim() ? { referral_code: referralCode.trim().toUpperCase() } : {}),
      country_code: '+91',
      ...(role === 'delivery_partner'
        ? { service_type: serviceType, vehicle_type: vehicleType, zone_id: zoneId }
        : { vehicle_type_id: vehicleTypeId ?? undefined, zone_id: zoneId }),
      ...(otpToken ? { otp, otp_token: otpToken } : {}),
    };
    try {
      await authApi.register(body);
      // Sign straight in so documents can be uploaded while the application is pending.
      const session = await authApi.loginWithEmail(f.email.trim(), f.password);
      await startSession(session, role);
      router.replace('/status');
    } catch (err) {
      if (err instanceof ApiError && err.errors) {
        setErrors(Object.fromEntries(Object.entries(err.errors).map(([k, v]) => [k, v[0]])));
      }
      setError(errorMessage(err, 'Registration failed'));
    } finally {
      setBusy(false);
    }
  };

  if (step === 'type') {
    return (
      <Screen>
        <View style={{ paddingVertical: 8 }}>
          <Text style={{ fontSize: 22, fontWeight: '800', color: colors.ink }}>How do you want to earn?</Text>
          <Text style={{ color: colors.muted, marginTop: 4 }}>
            Pick one. You can't switch between partner types later — this choice decides your KYC, payouts and the orders you receive.
          </Text>
        </View>

        <TypeCard
          active={role === 'delivery_partner'}
          title="Delivery partner"
          pay="Food & grocery orders · paid per delivery"
          blurb="Pick up from restaurants and dark stores, drop at the customer. Choose Food or Grocery as your primary service."
          icon="bicycle-outline"
          onPress={() => setRole('delivery_partner')}
        />

        <TypeCard
          active={role === 'driver'}
          title="Ride driver"
          pay="Bike, auto or cab rides · paid per trip"
          blurb="Drive passengers between pickup and drop. Vehicle verification and licence required."
          icon="car-outline"
          onPress={() => setRole('driver')}
        />

        <Button title="Continue" disabled={!role} onPress={() => setStep('form')} />
      </Screen>
    );
  }

  return (
    <Screen>
      <Card style={{ flexDirection: 'row', alignItems: 'center', gap: 10 }}>
        <Ionicons
          name={role === 'driver' ? 'car-outline' : 'bicycle-outline'}
          size={22}
          color={colors.brandDark}
        />
        <View style={{ flex: 1 }}>
          <Text style={{ color: colors.ink, fontWeight: '700' }}>
            {role === 'driver' ? 'Ride driver application' : 'Delivery partner application'}
          </Text>
          <Text style={{ color: colors.muted, fontSize: 12 }}>
            Applying as {role === 'driver' ? 'Ride driver' : 'Delivery partner'}
          </Text>
        </View>
        <Pressable onPress={() => setStep('type')} hitSlop={10}>
          <Text style={{ color: colors.brandDark, fontWeight: '700' }}>Change</Text>
        </Pressable>
      </Card>

      <Card>
        <Label>Personal</Label>
        <Field label="Full name" value={f.name} onChangeText={set('name')} error={errors.name} />
        <Field label="Email" value={f.email} onChangeText={set('email')} autoCapitalize="none" keyboardType="email-address" error={errors.email} />
        <Field label="Mobile" value={f.phone} onChangeText={(t) => set('phone')(t.replace(/\D/g, ''))} keyboardType="phone-pad" error={errors.phone} />
        {otpToken ? (
          <Field label="Phone OTP" value={otp} onChangeText={(t) => setOtp(t.replace(/\D/g, '').slice(0, 6))} keyboardType="number-pad" error={errors.otp} />
        ) : (
          <Button title="Verify mobile with OTP" variant="ghost" disabled={f.phone.length < 7} onPress={sendPhoneOtp} />
        )}
        <Field label="Password (min 8)" value={f.password} onChangeText={set('password')} secureTextEntry error={errors.password} />
      </Card>

      <Card>
        <Label>Work</Label>
        {role === 'delivery_partner' ? (
          <>
            <Muted>Service</Muted>
            <Chips
              value={serviceType}
              onChange={setServiceType}
              options={[
                { value: 'food', label: 'Food' },
                { value: 'grocery', label: 'Grocery' },
              ]}
            />
            <Muted>Vehicle</Muted>
            <Chips
              value={vehicleType}
              onChange={setVehicleType}
              options={['bike', 'scooter', 'bicycle', 'car'].map((v) => ({ value: v, label: v[0].toUpperCase() + v.slice(1) }))}
            />
          </>
        ) : (
          <>
            <Muted>Vehicle type</Muted>
            <Chips
              value={vehicleTypeId}
              onChange={setVehicleTypeId}
              options={(vehicles.data ?? []).map((v) => ({ value: v.id, label: v.name }))}
            />
            {errors.vehicle_type_id ? <ErrorText>{errors.vehicle_type_id}</ErrorText> : null}
          </>
        )}
        <Muted>Zone</Muted>
        <Chips value={zoneId} onChange={setZoneId} options={(zones.data ?? []).map((z) => ({ value: z.id, label: z.name }))} />
        <Field label="Vehicle number" value={f.vehicle_number} onChangeText={set('vehicle_number')} autoCapitalize="characters" error={errors.vehicle_number} />
        <Field label="Vehicle model" value={f.vehicle_model} onChangeText={set('vehicle_model')} />
        <Field label="Vehicle colour" value={f.vehicle_color} onChangeText={set('vehicle_color')} />
      </Card>

      <Card>
        <Label>KYC</Label>
        <Field label="Driving licence number" value={f.license_number} onChangeText={set('license_number')} autoCapitalize="characters" error={errors.license_number} />
        <Field label="Licence expiry (YYYY-MM-DD)" value={f.license_expiry} onChangeText={set('license_expiry')} placeholder="2030-12-31" error={errors.license_expiry} />
        <Field label="Aadhaar number" value={f.aadhar_number} onChangeText={set('aadhar_number')} keyboardType="number-pad" error={errors.aadhar_number} />
        <Field label="PAN (optional)" value={f.pan_number} onChangeText={set('pan_number')} autoCapitalize="characters" />
        <Muted>You can upload licence, RC, insurance and Aadhaar photos on the next screen.</Muted>
      </Card>

      <Card>
        <Label>Referred by a partner?</Label>
        <Field
          label="Referral code (optional)"
          value={f.referral_code}
          onChangeText={(t) => set('referral_code')(t.replace(/\s/g, '').toUpperCase().slice(0, 20))}
          autoCapitalize="characters"
          error={errors.referral_code}
        />
      </Card>

      <ErrorText>{error}</ErrorText>
      <Button title="Submit application" loading={busy} onPress={submit} />
    </Screen>
  );
}
