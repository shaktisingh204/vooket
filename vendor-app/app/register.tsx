import React, { useState } from 'react';
import { Alert, KeyboardAvoidingView, Platform, ScrollView, Text, View, type TextInputProps } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import { Button, Card, Field, Screen, Segmented, colors, styles } from '@/components/ui';
import { ApiError, errorMessage } from '@/lib/api';
import {
  EMPTY_REGISTRATION,
  buildRegistrationPayload,
  digitsOnly,
  normaliseReferralCode,
  serverErrors,
  validateRegistration,
  type RegistrationErrors,
  type RegistrationForm,
  type VendorKind,
} from '@/lib/onboarding';
import { EMPTY_GEOGRAPHY, geoServiceFor, geographyError, geographyPayload, type GeographyValue } from '@/lib/geography';
import { GeographyPicker } from '@/components/GeographyPicker';
import { onboardingApi } from '@/repositories/onboarding';
import { useAuthStore } from '@/store/authStore';

/**
 * New store registration. A shared referral link (`…/register?ref=CODE`)
 * prefills the code. On success the owner is signed in and lands on the
 * application status screen, where KYC documents are uploaded.
 */
export default function RegisterScreen() {
  const params = useLocalSearchParams<{ ref?: string | string[] }>();
  const [form, setForm] = useState<RegistrationForm>(() => ({ ...EMPTY_REGISTRATION, referral_code: normaliseReferralCode(params.ref) }));
  const [errors, setErrors] = useState<RegistrationErrors>({});
  const [geography, setGeography] = useState<GeographyValue>(EMPTY_GEOGRAPHY);
  const [geoError, setGeoError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [otpBusy, setOtpBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [info, setInfo] = useState<string | null>(null);
  const loginEmail = useAuthStore((s) => s.loginEmail);

  const set = <K extends keyof RegistrationForm>(key: K, value: RegistrationForm[K]) => {
    setForm((f) => ({ ...f, [key]: value }));
    setErrors((e) => (e[key] ? { ...e, [key]: undefined } : e));
  };

  const restaurant = form.vendor_type === 'restaurant';

  const sendOtp = async () => {
    const phone = digitsOnly(form.phone);
    if (phone.length < 7) {
      setErrors((e) => ({ ...e, phone: 'Enter a valid mobile number.' }));
      return;
    }
    setOtpBusy(true);
    setFormError(null);
    try {
      const res = await onboardingApi.sendPhoneOtp(phone);
      setForm((f) => ({ ...f, otp_token: res.token, otp: '' }));
      setInfo(`OTP sent to ${phone}. It is valid for a few minutes.`);
    } catch (e) {
      setErrors((x) => ({ ...x, phone: errorMessage(e) }));
    } finally {
      setOtpBusy(false);
    }
  };

  const submit = async () => {
    const found = validateRegistration(form);
    const locationError = geographyError(geography);
    setErrors(found);
    setGeoError(locationError);
    setFormError(null);
    if (Object.keys(found).length > 0 || locationError) {
      setFormError('Please fix the highlighted fields.');
      return;
    }
    setBusy(true);
    try {
      await onboardingApi.register({ ...buildRegistrationPayload(form), ...geographyPayload(geography) });
    } catch (e) {
      const fieldErrors = e instanceof ApiError ? serverErrors(e.errors) : {};
      const locationField = e instanceof ApiError ? (e.errors?.zone_id ?? e.errors?.district_id ?? e.errors?.state_id)?.[0] : undefined;
      setErrors(fieldErrors);
      setGeoError(locationField ?? null);
      setFormError(errorMessage(e));
      setBusy(false);
      return;
    }
    // Account created: sign in so the owner can upload KYC documents straight away.
    try {
      await loginEmail(form.email.trim().toLowerCase(), form.password);
    } catch {
      setBusy(false);
      Alert.alert('Application submitted', 'Sign in with your email and password to upload your KYC documents.');
      router.replace('/login');
      return;
    }
    setBusy(false);
    router.replace('/application-status');
  };

  const field = (key: keyof RegistrationForm, label: string, props: TextInputProps = {}) => (
    <View>
      <Field label={label} value={String(form[key] ?? '')} onChangeText={(v) => set(key, v as never)} {...props} />
      {errors[key] ? <Text style={[styles.error, { marginTop: -8 }]}>{errors[key]}</Text> : null}
    </View>
  );

  return (
    <Screen title="Register your store" back>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
          <Text style={[styles.muted, { marginBottom: 12 }]}>
            List your restaurant or grocery store on Vooket. Our team reviews applications, usually within 24 hours.
          </Text>
          <Segmented<VendorKind>
            options={[
              { key: 'restaurant', label: 'Food restaurant' },
              { key: 'grocery', label: 'Grocery store' },
            ]}
            value={form.vendor_type}
            onChange={(t) => {
              if (t === form.vendor_type) return;
              set('vendor_type', t);
              // Zones are listed per service: a zone picked for the other
              // business type may not deliver this one, so pick it again.
              setGeography((g) => ({ ...g, zone_id: null }));
              setGeoError(null);
            }}
          />

          <Card style={{ marginTop: 12 }}>
            <Text style={[styles.h2, { marginBottom: 8 }]}>Business details</Text>
            {field('business_name', 'Business name', { placeholder: restaurant ? 'e.g. Spice Villa' : 'e.g. FreshMart' })}
            {field('owner_name', 'Owner / contact person', { placeholder: 'As per PAN / Aadhaar' })}
            {field('address', 'Business address', { placeholder: 'Street, area, city' })}
          </Card>

          <Card>
            <Text style={[styles.h2, { marginBottom: 4 }]}>Where is your business?</Text>
            <Text style={[styles.muted, { marginBottom: 8, fontSize: 12 }]}>
              Pick the state, district and service zone your {restaurant ? 'restaurant' : 'store'} delivers from.
            </Text>
            <GeographyPicker
              value={geography}
              service={geoServiceFor(form.vendor_type)}
              error={geoError}
              onChange={(next) => {
                setGeography(next);
                setGeoError(null);
              }}
            />
          </Card>

          {restaurant ? (
            <Card>
              <Text style={[styles.h2, { marginBottom: 4 }]}>Restaurant details</Text>
              <Text style={[styles.muted, { marginBottom: 8, fontSize: 12 }]}>
                Times use a 24-hour clock. For overnight service set a closing time earlier than the opening time (18:00 to 02:00).
              </Text>
              {field('avg_prep_time_min', 'Average preparation time (minutes)', { keyboardType: 'number-pad', maxLength: 3 })}
              {field('opens_at', 'Opening time (HH:MM)', { placeholder: '09:00', maxLength: 5, keyboardType: 'numbers-and-punctuation' })}
              {field('closes_at', 'Closing time (HH:MM)', { placeholder: '23:00', maxLength: 5, keyboardType: 'numbers-and-punctuation' })}
            </Card>
          ) : null}

          <Card>
            <Text style={[styles.h2, { marginBottom: 8 }]}>Account</Text>
            {field('email', 'Email', { autoCapitalize: 'none', keyboardType: 'email-address', autoComplete: 'email' })}
            {field('phone', 'Mobile number', { keyboardType: 'phone-pad', maxLength: 15, placeholder: '10-digit number', editable: !form.otp_token })}
            {form.otp_token ? (
              <>
                {field('otp', 'OTP', { keyboardType: 'number-pad', maxLength: 6, autoComplete: 'one-time-code' })}
                {info ? <Text style={[styles.muted, { marginBottom: 8 }]}>{info}</Text> : null}
                <Button
                  title="Change number"
                  variant="ghost"
                  onPress={() => {
                    setForm((f) => ({ ...f, otp_token: null, otp: '' }));
                    setInfo(null);
                  }}
                />
              </>
            ) : (
              <>
                <Button title="Send OTP" variant="secondary" loading={otpBusy} onPress={() => void sendOtp()} />
                {errors.otp ? <Text style={[styles.error, { marginTop: 6 }]}>{errors.otp}</Text> : null}
              </>
            )}
            <View style={{ marginTop: 12 }}>{field('password', 'Password', { secureTextEntry: true, placeholder: 'Minimum 8 characters' })}</View>
          </Card>

          <Card>
            <Text style={[styles.h2, { marginBottom: 4 }]}>Registration & KYC</Text>
            <Text style={[styles.muted, { marginBottom: 8, fontSize: 12 }]}>
              {restaurant
                ? 'FSSAI number is required for food businesses. You will upload the licence and other documents after submitting.'
                : 'GST and PAN help us process payouts faster. You will upload documents after submitting.'}
            </Text>
            {restaurant ? field('fssai_number', 'FSSAI number', { placeholder: '14-digit FSSAI licence', keyboardType: 'number-pad', maxLength: 50 }) : null}
            {field('gst_number', 'GST number (optional)', { autoCapitalize: 'characters', maxLength: 50 })}
            {field('pan_number', 'PAN number (optional)', { autoCapitalize: 'characters', maxLength: 50 })}
          </Card>

          <Card>
            <Text style={[styles.h2, { marginBottom: 4 }]}>Payout bank details</Text>
            <Text style={[styles.muted, { marginBottom: 8, fontSize: 12 }]}>Optional now; you can add these later from Bank details.</Text>
            {field('bank_account_name', 'Account holder name')}
            {field('bank_name', 'Bank name')}
            {field('bank_account_number', 'Account number', { keyboardType: 'number-pad', maxLength: 30 })}
            {field('bank_ifsc', 'IFSC', { autoCapitalize: 'characters', maxLength: 11, placeholder: 'HDFC0000123' })}
          </Card>

          <Card>
            <Text style={[styles.h2, { marginBottom: 4 }]}>Referred by someone?</Text>
            <Text style={[styles.muted, { marginBottom: 8, fontSize: 12 }]}>
              Code of the restaurant, delivery partner or rider who invited you. Optional.
            </Text>
            {field('referral_code', 'Referral code', { autoCapitalize: 'characters', autoCorrect: false, maxLength: 20, placeholder: 'e.g. AB12CD' })}
          </Card>

          {formError ? <Text style={styles.error}>{formError}</Text> : null}
          <Button title="Submit application" loading={busy} onPress={() => void submit()} />
          <Button title="Already registered? Sign in" variant="ghost" onPress={() => router.replace('/login')} style={{ marginTop: 8 }} />
          <Text style={[styles.muted, { marginTop: 8, fontSize: 12, color: colors.muted }]}>
            By submitting you confirm the details are correct and belong to your business.
          </Text>
        </ScrollView>
      </KeyboardAvoidingView>
    </Screen>
  );
}
