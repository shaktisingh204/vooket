import { Pressable, Text, View } from 'react-native';
import { useRouter } from 'expo-router';
import { ArrowLeftRight, Store as StoreIcon } from 'lucide-react-native';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { formatDistanceKm } from '@/shared/utils/geo';
import { serverEtaDistanceKm, serverEtaLabel } from '@/shared/utils/deliveryEta';
import { colors, withAlpha } from '@/modules/grocery/styles/theme';
import type { Store } from '@/shared/types/catalog';
import { fg, themedStyles } from '@/shared/theme/adapt';

/**
 * "Shopping from" strip on the Grocery home. Shows the active store (nearest,
 * or the customer's own pick) and opens the store list, where the customer can
 * browse every store that delivers to the address and switch to another one.
 */
export function GroceryStoreSwitcher({
  store,
  distanceKm,
  isPreferred,
  storeCount,
}: {
  store: Store;
  distanceKm: number | null;
  /** The active store was chosen by the customer instead of auto-selected. */
  isPreferred: boolean;
  /** Stores that deliver to this address, including the active one. */
  storeCount: number;
}) {
  const router = useRouter();
  // Server distance/ETA quote for the selected location (GET /grocery/stores).
  const eta = serverEtaLabel(store.delivery_eta);
  const distance = formatDistanceKm(serverEtaDistanceKm(store.delivery_eta) ?? distanceKm);
  const meta = [isPreferred ? 'Your choice' : 'Nearest store', distance, eta]
    .filter(Boolean)
    .join(' · ');
  const others = Math.max(0, storeCount - 1);

  return (
    <View style={styles.card}>
      <Pressable
        style={styles.storeInfo}
        onPress={() => router.push(`/store/${store.id}` as never)}
        accessibilityRole="link"
        accessibilityLabel={`Open ${store.name}`}
      >
        <View style={styles.logo}>
          {store.logo ? (
            <ProductImage src={store.logo} style={styles.logoImg} rounded={false} />
          ) : (
            <StoreIcon size={18} color={fg(colors.grocery[800])} />
          )}
        </View>
        <View style={styles.text}>
          <Text style={styles.label}>Shopping from</Text>
          <Text style={styles.name} numberOfLines={1}>
            {store.name}
          </Text>
          {meta ? (
            <Text style={styles.meta} numberOfLines={1}>
              {meta}
            </Text>
          ) : null}
        </View>
      </Pressable>
      <Pressable
        onPress={() => router.push({ pathname: '/stores', params: { select: '1' } } as never)}
        style={({ pressed }) => [styles.switchBtn, pressed && { opacity: 0.8 }]}
        accessibilityRole="button"
        accessibilityLabel="Switch store"
      >
        <ArrowLeftRight size={14} color={fg(colors.grocery[900])} />
        <Text style={styles.switchText}>{others > 0 ? `Switch (${others})` : 'All stores'}</Text>
      </Pressable>
    </View>
  );
}

const styles = themedStyles({
  card: {
    marginHorizontal: 16,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    padding: 12,
    borderRadius: 16,
    backgroundColor: '#fff',
    borderWidth: 1,
    borderColor: withAlpha(colors.grocery[700], 0.18),
  },
  storeInfo: {
    flex: 1,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
  },
  logo: {
    width: 40,
    height: 40,
    borderRadius: 12,
    overflow: 'hidden',
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.grocery[100],
  },
  logoImg: {
    width: '100%',
    height: '100%',
  },
  text: {
    flex: 1,
  },
  label: {
    fontSize: 11,
    fontWeight: '600',
    color: colors.neutral[500],
  },
  name: {
    fontSize: 15,
    fontWeight: '800',
    color: colors.ink[900],
  },
  meta: {
    marginTop: 1,
    fontSize: 12,
    color: colors.grocery[800],
  },
  switchBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    paddingHorizontal: 12,
    height: 36,
    borderRadius: 999,
    backgroundColor: colors.grocery[400],
  },
  switchText: {
    fontSize: 13,
    fontWeight: '800',
    color: colors.grocery[900],
  },
});
