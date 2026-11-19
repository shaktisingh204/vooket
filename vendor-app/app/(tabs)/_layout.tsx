import React from 'react';
import { View } from 'react-native';
import { Tabs } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { colors } from '@/components/ui';
import { NewOrderBanner } from '@/components/NewOrderBanner';
import { useNewOrderAlerts } from '@/hooks/useNewOrderAlerts';
import { usePenaltyNotificationTaps } from '@/hooks/usePenaltyNotificationTaps';
import { isDarkStoreStaff, useAuthStore, usesPickPackFlow } from '@/store/authStore';

type IconName = React.ComponentProps<typeof Ionicons>['name'];
const icon = (name: IconName) =>
  function TabIcon({ color, size }: { color: string; size: number }) {
    return <Ionicons name={name} color={color} size={size} />;
  };

export default function TabsLayout() {
  const user = useAuthStore((s) => s.user);
  useNewOrderAlerts(user?.vendor?.status === 'approved' ? user.vendor.id : undefined);
  const grocery = usesPickPackFlow(user);
  // Earnings, settlements and payouts are owner-only (the API answers 403 for staff).
  const staff = isDarkStoreStaff(user);
  usePenaltyNotificationTaps(!staff && user?.vendor?.status === 'approved');

  return (
    <View style={{ flex: 1 }}>
      <Tabs
        screenOptions={{
          headerShown: false,
          tabBarActiveTintColor: colors.primary,
          tabBarInactiveTintColor: colors.muted,
        }}
      >
        <Tabs.Screen name="index" options={{ title: 'Home', tabBarIcon: icon('home-outline') }} />
        <Tabs.Screen name="orders" options={{ title: 'Orders', tabBarIcon: icon('receipt-outline') }} />
        <Tabs.Screen name="products" options={{ title: grocery ? 'Products' : 'Menu', tabBarIcon: icon('fast-food-outline') }} />
        <Tabs.Screen name="earnings" options={{ title: 'Earnings', tabBarIcon: icon('wallet-outline'), href: staff ? null : undefined }} />
        <Tabs.Screen name="more" options={{ title: 'Account', tabBarIcon: icon('person-circle-outline') }} />
      </Tabs>
      <NewOrderBanner />
    </View>
  );
}
