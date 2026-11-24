import React from 'react';
import { Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useQuery } from '@tanstack/react-query';
import { colors } from '@/components/ui';
import { zoneClosureApi } from '@/repositories/zoneClosure';

/**
 * "Temporarily closed by Vooket" banner, shown while an admin has paused the
 * vendor's service in its zone (riot, festival, bad weather...). Polls so it
 * appears and clears without a restart.
 */
export function ZoneClosureBanner() {
  const { data } = useQuery({
    queryKey: ['vendor-zone-closure'],
    queryFn: zoneClosureApi.get,
    refetchInterval: 60_000,
    staleTime: 30_000,
  });

  const closure = data?.closure;
  if (!closure) return null;

  return (
    <View
      accessibilityRole="alert"
      style={{
        flexDirection: 'row',
        gap: 10,
        alignItems: 'flex-start',
        backgroundColor: '#fffbeb',
        borderColor: '#fcd34d',
        borderWidth: 1,
        borderRadius: 12,
        padding: 12,
        marginBottom: 12,
      }}
    >
      <Ionicons name="thunderstorm-outline" size={20} color={colors.warn} />
      <View style={{ flex: 1 }}>
        <Text style={{ color: '#78350f', fontWeight: '700', fontSize: 14 }}>{closure.vendor_message}</Text>
        <Text style={{ color: '#92400e', fontSize: 12, marginTop: 2 }}>
          Customers in your area cannot place new orders until then.
          {closure.message && closure.reason_code !== 'other' ? ` Note from Vooket: ${closure.message}` : ''}
        </Text>
      </View>
    </View>
  );
}
