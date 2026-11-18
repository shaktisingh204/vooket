import React, { useState } from 'react';
import { Pressable, Text, View } from 'react-native';
import { router } from 'expo-router';
import { authApi } from '@/api/auth';
import { ApiError, errorMessage } from '@/api/client';
import type { PartnerRole } from '@/api/types';
import { Button, Card, ErrorText, Field, Muted, Screen, Segmented, Title, colors } from '@/components/ui';
import { isApproved, useAuthStore } from '@/store/auth';

type Mode = 'otp' | 'email';

export default function Login() {
  const startSession = useAuthStore((s) => s.startSession);
  const [role, setRole] = useState<PartnerRole>('delivery_partner');
  const [mode, setMode] = useState<Mode>('otp');
  const [phone, setPhone] = useState('');
  const [otp, setOtp] = useState('');
  const [otpToken, setOtpToken] = useState<string | null>(null);
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const finish = async (session: Awaited<ReturnType<typeof authApi.loginWithEmail>>) => {
    await startSession(session, role);
    const profile = useAuthStore.getState().profile;
    router.replace(isApproved(profile) ? '/home' : '/status');
  };

  const run = async (fn: () => Promise<void>) => {
    setBusy(true);
    setError(null);
    try {
      await fn();
    } catch (err) {
      if (err instanceof ApiError && err.status === 404) {
        setError(`No ${role === 'driver' ? 'driver' : 'delivery partner'} account for this number. Register first.`);
      } else setError(errorMessage(err, 'Login failed'));
    } finally {
      setBusy(false);
    }
  };

  const sendOtp = () =>
    run(async () => {
      const res = await authApi.sendOtp(phone.trim(), role);
      setOtpToken(res.token);
    });

  const verifyOtp = () =>
    run(async () => {
      if (!otpToken) return;
      await finish(await authApi.verifyOtp(phone.trim(), otp.trim(), otpToken, role));
    });

  const emailLogin = () => run(async () => finish(await authApi.loginWithEmail(email.trim(), password)));

  return (
    <Screen>
      <View style={{ marginTop: 32 }} />
      <Title sub="Deliver orders or drive rides — one app.">SuperBasket Partner</Title>
      <Segmented
        value={role}
        onChange={(r) => {
          setRole(r);
          setOtpToken(null);
          setOtp('');
        }}
        options={[
          { value: 'delivery_partner', label: 'Delivery partner' },
          { value: 'driver', label: 'Ride driver' },
        ]}
      />
      <Card>
        {mode === 'otp' ? (
          <>
            <Field
              label="Mobile number"
              value={phone}
              onChangeText={(t) => setPhone(t.replace(/\D/g, '').slice(0, 15))}
              keyboardType="phone-pad"
              placeholder="10-digit mobile"
              editable={!otpToken}
            />
            {otpToken ? (
              <>
                <Field
                  label="OTP"
                  value={otp}
                  onChangeText={(t) => setOtp(t.replace(/\D/g, '').slice(0, 6))}
                  keyboardType="number-pad"
                  placeholder="6-digit code"
                  maxLength={6}
                  autoFocus
                />
                <ErrorText>{error}</ErrorText>
                <Button title="Verify & log in" loading={busy} disabled={otp.length !== 6} onPress={verifyOtp} />
                <Button
                  title="Change number"
                  variant="ghost"
                  onPress={() => {
                    setOtpToken(null);
                    setOtp('');
                  }}
                />
              </>
            ) : (
              <>
                <ErrorText>{error}</ErrorText>
                <Button title="Send OTP" loading={busy} disabled={phone.length < 7} onPress={sendOtp} />
              </>
            )}
          </>
        ) : (
          <>
            <Field label="Email" value={email} onChangeText={setEmail} autoCapitalize="none" keyboardType="email-address" />
            <Field label="Password" value={password} onChangeText={setPassword} secureTextEntry />
            <ErrorText>{error}</ErrorText>
            <Button title="Log in" loading={busy} disabled={!email || !password} onPress={emailLogin} />
          </>
        )}
      </Card>
      <Pressable
        onPress={() => {
          setMode(mode === 'otp' ? 'email' : 'otp');
          setError(null);
        }}
        style={{ padding: 12, alignItems: 'center' }}
      >
        <Text style={{ color: colors.brandDark, fontWeight: '600' }}>
          {mode === 'otp' ? 'Use email & password instead' : 'Use mobile OTP instead'}
        </Text>
      </Pressable>
      <View style={{ alignItems: 'center', marginTop: 8 }}>
        <Muted>New here?</Muted>
        <Button title="Register as a partner" variant="secondary" style={{ alignSelf: 'stretch' }} onPress={() => router.push('/register')} />
      </View>
    </Screen>
  );
}
