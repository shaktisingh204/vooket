import React, { useEffect, useState } from 'react';
import { ActivityIndicator, View } from 'react-native';
import { Stack } from 'expo-router';
import { QueryClientProvider } from '@tanstack/react-query';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { StatusBar } from 'expo-status-bar';
import * as SplashScreen from 'expo-splash-screen';
import * as SystemUI from 'expo-system-ui';
import {
  useFonts,
  Outfit_400Regular,
  Outfit_500Medium,
  Outfit_600SemiBold,
  Outfit_700Bold,
  Outfit_800ExtraBold,
  Outfit_900Black,
} from '@expo-google-fonts/outfit';
import { ToastProvider } from '@/shared/components/ui/ToastProvider';
import { CartConflictDialog } from '@/features/cart/components/CartConflictDialog';
import { PushNotificationsBridge } from '@/shared/components/PushNotificationsBridge';
import { ReferralLinkCapture } from '@/features/referral/components/ReferralLinkCapture';
import { useAuthStore } from '@/features/auth/store/authStore';
import { queryClient } from '@/shared/query/queryClient';
import { ThemeBoundary } from '@/shared/components/ThemeBoundary';
import { useBootstrapLocation } from '@/shared/hooks/useBootstrapLocation';
import {
  darkTokens,
  hydrateAppearance,
  isAppearanceHydrated,
  lightTokens,
  readInitialScheme,
  themedStyles,
  themeTokens,
  useColorScheme,
} from '@/shared/theme';

/** Every screen re-mounts its contents when the appearance flips (see ThemeBoundary). */
const screenLayout = ({ children }: { children: React.ReactElement }) => <ThemeBoundary>{children}</ThemeBoundary>;

SplashScreen.preventAutoHideAsync().catch(() => undefined);

export default function RootLayout() {
  const [fontsLoaded] = useFonts({
    // food-reference's typeface. The food-module styles reference these faces by name
    // (`fontFamily: 'Outfit'`); everything else keeps the system default.
    Outfit_400Regular,
    Outfit_500Medium,
    Outfit_600SemiBold,
    Outfit_700Bold,
    Outfit_800ExtraBold,
    Outfit_900Black,
  });

  const initialized = useAuthStore((s) => s.initialized);
  const scheme = useColorScheme();
  const tokens = themeTokens(scheme);
  const [appearanceReady, setAppearanceReady] = useState(isAppearanceHydrated());

  useEffect(() => {
    useAuthStore.getState().initialize();
    // The stored Light / Dark / device choice is read before the first screen
    // renders, so a dark-mode user never sees a white flash.
    hydrateAppearance().finally(() => setAppearanceReady(true));
  }, []);

  useEffect(() => {
    // Root view colour shows behind screen transitions and the keyboard.
    SystemUI.setBackgroundColorAsync(tokens.background).catch(() => undefined);
  }, [tokens.background]);

  const ready = fontsLoaded && initialized && appearanceReady;

  // Ask the device for its GPS fix once the auth/appearance bootstrap has
  // settled, so the first screen renders with the user's real area already
  // seeded instead of the Soro default.
  useBootstrapLocation(ready);

  useEffect(() => {
    if (ready) SplashScreen.hideAsync().catch(() => undefined);
  }, [ready]);

  if (!ready) {
    // Boot splash must honour the OS scheme synchronously — hooks that depend
    // on hydration aren't ready yet, so read the system scheme directly.
    const bootScheme = appearanceReady ? scheme : readInitialScheme();
    const bootBackground = bootScheme === 'dark' ? darkTokens.background : lightTokens.background;
    const bootSpinner = bootScheme === 'dark' ? '#ff5a4a' : '#1b66f5';
    return (
      <View style={[styles.boot, { backgroundColor: bootBackground }]}>
        <ActivityIndicator color={bootSpinner} size="large" />
      </View>
    );
  }

  return (
    <QueryClientProvider client={queryClient}>
      <SafeAreaProvider>
        <StatusBar style={scheme === 'dark' ? 'light' : 'dark'} />
        <Stack
          screenLayout={screenLayout}
          screenOptions={{ headerShown: false, contentStyle: { backgroundColor: tokens.background } }}
        >
          <Stack.Screen name="index" />
          <Stack.Screen name="food/index" />
          <Stack.Screen name="grocery/index" />
          <Stack.Screen name="rides/index" />
          <Stack.Screen name="rides/destination" />
          <Stack.Screen name="rides/confirm-pickup" />
          <Stack.Screen name="restaurants/index" />
          <Stack.Screen name="restaurant/[id]" />
          <Stack.Screen name="stores/index" />
          <Stack.Screen name="store/[id]" />
          <Stack.Screen name="product/[id]" />
          <Stack.Screen name="search" />
          <Stack.Screen name="cart" />
          <Stack.Screen name="checkout" />
          <Stack.Screen name="order-confirmation/[id]" />
          <Stack.Screen name="orders" />
          <Stack.Screen name="order/[id]" />
          <Stack.Screen name="ride/[id]" />
          <Stack.Screen name="ride/receipt/[id]" />
          <Stack.Screen name="wallet" />
          <Stack.Screen name="membership" />
          <Stack.Screen name="refer" />
          <Stack.Screen name="profile/index" />
          <Stack.Screen name="profile/edit" />
          <Stack.Screen name="profile/payments" />
          <Stack.Screen name="profile/ticket/[id]" />
          <Stack.Screen name="profile/addresses" />
          <Stack.Screen name="food/profile/addresses" />
          <Stack.Screen name="grocery/profile/addresses" />
          <Stack.Screen name="map-picker" />
          <Stack.Screen name="auth/login" />
          <Stack.Screen name="auth/register" />
          <Stack.Screen name="auth/forgot" />
          <Stack.Screen name="auth/otp" />
          <Stack.Screen name="auth/reset" />
        </Stack>
        <ThemeBoundary>
          <ToastProvider />
          <CartConflictDialog />
        </ThemeBoundary>
        <PushNotificationsBridge />
        <ReferralLinkCapture />
      </SafeAreaProvider>
    </QueryClientProvider>
  );
}

const styles = themedStyles({
  boot: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
});