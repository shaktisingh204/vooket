import React, { useEffect, useState } from 'react';
import { ActivityIndicator, Text, View } from 'react-native';
import { Stack, router, useSegments } from 'expo-router';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { StatusBar } from 'expo-status-bar';
import * as SplashScreen from 'expo-splash-screen';
import { useAuthStore } from '@/store/authStore';
import { Button, colors } from '@/components/ui';
import { registerVoicePromptHandler } from '@/notifications/voicePromptHandler';

SplashScreen.preventAutoHideAsync().catch(() => undefined);

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      retry: (count, err) => {
        const status = (err as { status?: number }).status ?? 0;
        return status >= 500 || status === 0 ? count < 2 : false;
      },
      staleTime: 10_000,
    },
  },
});

const PUBLIC_ROUTES = ['login', 'register'];

export default function RootLayout() {
  const initialized = useAuthStore((s) => s.initialized);
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const user = useAuthStore((s) => s.user);
  const bootError = useAuthStore((s) => s.bootError);
  const segments = useSegments();
  const [retrying, setRetrying] = useState(false);

  const retryBoot = () => {
    setRetrying(true);
    useAuthStore
      .getState()
      .initialize()
      .finally(() => setRetrying(false));
  };

  // Server unreachable at startup: keep the session and retry on our own.
  useEffect(() => {
    if (!bootError) return;
    const id = setInterval(() => void useAuthStore.getState().initialize(), 15_000);
    return () => clearInterval(id);
  }, [bootError]);

  useEffect(() => {
    useAuthStore.getState().initialize();
    // R4-6: play the picked voice prompt when a lifecycle push lands. The
    // handler is a pure listener on expo-notifications, so it is safe to
    // register before the user has granted permission (it just never fires).
    return registerVoicePromptHandler();
  }, []);

  useEffect(() => {
    if (initialized) SplashScreen.hideAsync().catch(() => undefined);
  }, [initialized]);

  // Route guard: unauthenticated → login; not yet approved → application status.
  useEffect(() => {
    if (!initialized || bootError) return;
    const first = (segments[0] ?? '') as string;
    if (!isAuthenticated) {
      if (!PUBLIC_ROUTES.includes(first)) router.replace('/login');
      queryClient.clear();
      return;
    }
    const approved = user?.vendor?.status === 'approved';
    // Once approved, the vendor must commit to a listing-fee mode (prepay or
    // EMI) before entering the main tabs. EMI vendors proceed on commit, so
    // this redirect fires only while onboarding_fee_status === 'pending'.
    const feeStatus = user?.vendor?.onboarding_fee_status ?? null;
    const feePending = approved && (feeStatus === 'pending' || feeStatus === null);
    if (!approved && first !== 'application-status') router.replace('/application-status');
    else if (approved && feePending && first !== 'onboarding-fee') router.replace('/onboarding-fee');
    else if (approved && !feePending && (first === 'login' || first === 'register' || first === 'application-status' || first === 'onboarding-fee')) router.replace('/');
  }, [initialized, bootError, isAuthenticated, user?.vendor?.status, user?.vendor?.onboarding_fee_status, segments]);

  if (!initialized) {
    return (
      <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.bg }}>
        <ActivityIndicator color={colors.primary} size="large" />
      </View>
    );
  }

  if (bootError && !isAuthenticated) {
    return (
      <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', padding: 24, backgroundColor: colors.bg }}>
        <Text style={{ fontSize: 18, fontWeight: '700', color: colors.text, marginBottom: 8 }}>Can't reach the server</Text>
        <Text style={{ color: colors.muted, textAlign: 'center', marginBottom: 16 }}>
          {bootError} You are still signed in; we will keep retrying.
        </Text>
        <Button title="Retry now" onPress={retryBoot} loading={retrying} />
        <Button title="Sign in again" variant="ghost" onPress={() => useAuthStore.getState().clear()} style={{ marginTop: 8 }} />
      </View>
    );
  }

  return (
    <QueryClientProvider client={queryClient}>
      <SafeAreaProvider>
        <StatusBar style="dark" />
        <Stack screenOptions={{ headerShown: false, contentStyle: { backgroundColor: colors.bg } }} />
      </SafeAreaProvider>
    </QueryClientProvider>
  );
}
