// Must be imported first so the background location task is defined at boot.
import '@/services/location';
import React, { useEffect } from 'react';
import { ActivityIndicator, View } from 'react-native';
import { Stack, router } from 'expo-router';
import { QueryClientProvider } from '@tanstack/react-query';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { StatusBar } from 'expo-status-bar';
import * as SplashScreen from 'expo-splash-screen';
import { onUnauthorized } from '@/api/client';
import { colors } from '@/components/ui';
import { queryClient } from '@/lib/queryClient';
import { stopLocationUpdates } from '@/services/location';
import { unregisterPush } from '@/services/push';
import { disconnect as disconnectRealtime } from '@/services/realtime';
import { onLogout, useAuthStore } from '@/store/auth';
import { registerVoicePromptHandler } from '@/notifications/voicePromptHandler';

SplashScreen.preventAutoHideAsync().catch(() => undefined);

// Teardown that must run on logout / role switch.
onLogout(async () => {
  await stopLocationUpdates();
  disconnectRealtime();
  await unregisterPush();
  queryClient.clear();
});

export default function RootLayout() {
  const initialized = useAuthStore((s) => s.initialized);

  useEffect(() => {
    void useAuthStore.getState().initialize();
    // R4-6: play the picked voice prompt when a lifecycle push lands.
    const unregisterVoice = registerVoicePromptHandler();
    // Refresh failed (C9): drop the session and return to login.
    const unregisterUnauth = onUnauthorized(() => {
      void useAuthStore
        .getState()
        .logout()
        .finally(() => router.replace('/login'));
    });
    return () => {
      unregisterVoice();
      unregisterUnauth();
    };
  }, []);

  useEffect(() => {
    if (initialized) SplashScreen.hideAsync().catch(() => undefined);
  }, [initialized]);

  if (!initialized) {
    return (
      <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.bg }}>
        <ActivityIndicator color={colors.brand} size="large" />
      </View>
    );
  }

  return (
    <QueryClientProvider client={queryClient}>
      <SafeAreaProvider>
        <StatusBar style="dark" />
        <Stack screenOptions={{ headerShown: false, contentStyle: { backgroundColor: colors.bg } }}>
          <Stack.Screen name="index" />
          <Stack.Screen name="(auth)/login" />
          <Stack.Screen name="(auth)/register" options={{ headerShown: true, title: 'Join as a partner' }} />
          <Stack.Screen name="status" />
          <Stack.Screen name="profile-edit" />
          <Stack.Screen name="(tabs)" />
          <Stack.Screen name="support/[id]" options={{ headerShown: true, title: 'Ticket' }} />
          <Stack.Screen name="wallet-topup" options={{ headerShown: true, title: 'Add money' }} />
          <Stack.Screen name="notifications" options={{ headerShown: true, title: 'Notifications' }} />
          <Stack.Screen name="referrals" options={{ headerShown: true, title: 'Refer a restaurant' }} />
          <Stack.Screen name="partner-referrals" options={{ headerShown: true, title: 'Refer a partner' }} />
        </Stack>
      </SafeAreaProvider>
    </QueryClientProvider>
  );
}
