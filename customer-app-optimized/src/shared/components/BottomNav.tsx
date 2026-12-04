import { Platform, View } from 'react-native';
import { usePathname } from 'expo-router';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { BlurView } from 'expo-blur';
import { ServiceModuleSwitcher } from '@/shared/components/ServiceModuleSwitcher';
import { HomeDock } from '@/shared/components/home/HomeDock';
import { themedStyles } from '@/shared/theme/adapt';
import { useColorScheme } from '@/shared/theme/appearance';

/**
 * The only routes that show the Food / Grocery / Rides switcher. Every inner
 * screen (restaurant, cart, orders, profile, search…) hides it.
 */
export const HOME_ROUTES = ['/food', '/grocery', '/rides'] as const;

export function isHomeRoute(pathname: string | null | undefined): boolean {
  return (HOME_ROUTES as readonly string[]).includes(pathname ?? '');
}

export function BottomNav({ onHeightChange }: { onHeightChange?: (height: number) => void }) {
  const insets = useSafeAreaInsets();
  const pathname = usePathname();
  const service = pathname === '/grocery' ? 'grocery' : pathname === '/rides' ? 'rides' : 'food';
  const scheme = useColorScheme();
  const darkPlate =
    scheme === 'dark'
      ? { backgroundColor: 'rgba(24,26,31,0.72)', borderColor: 'rgba(255,255,255,0.08)' }
      : null;

  return (
    <View
      style={[styles.wrapper, { paddingBottom: Math.max(insets.bottom, 12) }]}
      pointerEvents="box-none"
      onLayout={(e) => onHeightChange?.(Math.round(e.nativeEvent.layout.height))}
    >
      {/* Live order card + "View cart" pill float above the switcher. */}
      <View style={styles.dock} pointerEvents="box-none">
        <HomeDock service={service} />
      </View>
      {Platform.OS === 'web' ? (
        <View style={[styles.glassFallback, darkPlate]}>
          <ServiceModuleSwitcher />
        </View>
      ) : (
        <BlurView intensity={40} tint={scheme === 'dark' ? 'dark' : 'light'} style={styles.blurContainer}>
          <View style={[styles.overlay, darkPlate]}>
            <ServiceModuleSwitcher />
          </View>
        </BlurView>
      )}
    </View>
  );
}

const styles = themedStyles(
  {
    dock: {
      marginBottom: 8,
    },
    wrapper: {
      position: 'absolute',
      left: 0,
      right: 0,
      bottom: 0,
      paddingHorizontal: 16,
      paddingTop: 8,
    },
    blurContainer: {
      borderRadius: 999,
      overflow: 'hidden',
      shadowColor: '#000000',
      shadowOpacity: 0.18,
      shadowRadius: 20,
      shadowOffset: { width: 0, height: 8 },
      elevation: 10,
    },
    /* White glass: the light blur carries the frost, a translucent white plate
       over it keeps the pill readable on any content, and the hairline white
       border is what reads as the glass edge. Dark mode flips plate + border
       to a near-black scheme-aware pair inline in the render. */
    overlay: {
      backgroundColor: 'rgba(255, 255, 255, 0.72)',
      borderWidth: 1,
      borderColor: 'rgba(255, 255, 255, 0.95)',
      borderRadius: 999,
    },
    glassFallback: {
      backgroundColor: 'rgba(255, 255, 255, 0.85)',
      borderWidth: 1,
      borderColor: 'rgba(255, 255, 255, 0.95)',
      borderRadius: 999,
      overflow: 'hidden',
      shadowColor: '#000000',
      shadowOpacity: 0.14,
      shadowRadius: 20,
      shadowOffset: { width: 0, height: 8 },
      elevation: 10,
    },
  },
  { keep: ['overlay', 'glassFallback'] },
);
