import React, { useState } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, Text, View } from 'react-native';
import { router } from 'expo-router';
import { Button, Field, Screen, Segmented, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { authApi } from '@/repositories/vendor';
import { useAuthStore } from '@/store/authStore';

type Mode = 'email' | 'otp';

export default function LoginScreen() {
  const [mode, setMode] = useState<Mode>('email');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [phone, setPhone] = useState('');
  const [otp, setOtp] = useState('');
  const [otpToken, setOtpToken] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [info, setInfo] = useState<string | null>(null);
  const loginEmail = useAuthStore((s) => s.loginEmail);
  const loginOtp = useAuthStore((s) => s.loginOtp);

  const run = async (fn: () => Promise<void>) => {
    setBusy(true);
    setError(null);
    try {
      await fn();
    } catch (e) {
      const status = (e as { status?: number }).status;
      setError(status === 404 ? 'No store account found for this number.' : errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const digits = phone.replace(/\D/g, '');

  return (
    <Screen>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={[styles.content, { paddingTop: 48 }]} keyboardShouldPersistTaps="handled">
          <Text style={[styles.h1, { color: colors.primary }]}>Vooket</Text>
          <Text style={[styles.h1, { marginBottom: 4 }]}>Store Partner</Text>
          <Text style={[styles.muted, { marginBottom: 20 }]}>
            Sign in to manage orders, menu and earnings for your restaurant, grocery or dark store.
          </Text>
          <Segmented<Mode>
            options={[
              { key: 'email', label: 'Email' },
              { key: 'otp', label: 'Phone OTP' },
            ]}
            value={mode}
            onChange={(m) => {
              setMode(m);
              setError(null);
            }}
          />
          <View style={{ marginTop: 12 }}>
            {error ? <Text style={styles.error}>{error}</Text> : null}
            {info ? <Text style={[styles.muted, { marginBottom: 10 }]}>{info}</Text> : null}
            {mode === 'email' ? (
              <>
                <Field label="Email" value={email} onChangeText={setEmail} autoCapitalize="none" keyboardType="email-address" autoComplete="email" />
                <Field label="Password" value={password} onChangeText={setPassword} secureTextEntry autoComplete="password" />
                <Button
                  title="Sign in"
                  loading={busy}
                  disabled={!email || !password}
                  onPress={() => run(() => loginEmail(email, password))}
                />
              </>
            ) : (
              <>
                <Field
                  label="Mobile number"
                  value={phone}
                  onChangeText={setPhone}
                  keyboardType="phone-pad"
                  maxLength={15}
                  editable={!otpToken}
                  placeholder="10-digit number"
                />
                {otpToken ? (
                  <>
                    <Field label="OTP" value={otp} onChangeText={setOtp} keyboardType="number-pad" maxLength={6} autoComplete="one-time-code" />
                    <Button
                      title="Verify & sign in"
                      loading={busy}
                      disabled={otp.length !== 6}
                      onPress={() => run(() => loginOtp(digits, otp, otpToken))}
                    />
                    <Button
                      title="Change number"
                      variant="ghost"
                      onPress={() => {
                        setOtpToken(null);
                        setOtp('');
                        setInfo(null);
                      }}
                      style={{ marginTop: 8 }}
                    />
                  </>
                ) : (
                  <Button
                    title="Send OTP"
                    loading={busy}
                    disabled={digits.length < 7}
                    onPress={() =>
                      run(async () => {
                        const res = await authApi.sendOtp(digits);
                        setOtpToken(res.token);
                        setInfo('OTP sent. It is valid for a few minutes.');
                      })
                    }
                  />
                )}
              </>
            )}
          </View>
          <View style={{ marginTop: 28, borderTopWidth: 1, borderTopColor: colors.border, paddingTop: 16 }}>
            <Text style={[styles.muted, { marginBottom: 10 }]}>
              New store? Register your restaurant or grocery store with Vooket and upload your KYC documents here. You can take orders
              once our team approves it.
            </Text>
            <Button title="Register your store" variant="secondary" onPress={() => router.push('/register')} />
          </View>
        </ScrollView>
      </KeyboardAvoidingView>
    </Screen>
  );
}
