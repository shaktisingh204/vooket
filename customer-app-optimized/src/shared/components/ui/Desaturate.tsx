import { Platform, StyleSheet, View, type StyleProp, type ViewStyle } from 'react-native';
import { themedStyles } from '@/shared/theme/adapt';

/**
 * Renders its children (usually a photo) in greyscale while `active`.
 *
 * One technique does not work everywhere, so it is chosen per platform:
 *  - Android and web: `filter: grayscale(1)` on the content. On Android it is
 *    a colour-matrix layer paint, which works on every API level (unlike
 *    RenderEffect or blend modes);
 *  - iOS (where `filter` only supports brightness/opacity): a white layer with
 *    `mixBlendMode: 'saturation'` above the content. It is never used on
 *    Android, where blend modes are ignored below Android 10 and the opaque
 *    white layer would hide the photo completely;
 *  - everywhere: a light white wash, so the photo still reads as faded.
 * The wrapper is `isolation: 'isolate'`, so the blend only sees the photo.
 */
export function Desaturate({
  active,
  children,
  style,
}: {
  active: boolean;
  children: React.ReactNode;
  style?: StyleProp<ViewStyle>;
}) {
  if (!active) return <View style={style}>{children}</View>;
  return (
    <View style={[style, styles.isolate]}>
      <View style={[StyleSheet.absoluteFill, Platform.OS !== 'ios' && styles.filter]}>{children}</View>
      {Platform.OS === 'ios' ? (
        <View pointerEvents="none" style={[StyleSheet.absoluteFill, styles.saturation]} />
      ) : null}
      <View pointerEvents="none" style={[StyleSheet.absoluteFill, styles.wash]} />
    </View>
  );
}

const styles = themedStyles({
  isolate: {
    isolation: 'isolate',
    overflow: 'hidden',
  },
  // String form: native parses it, and react-native-web passes it to CSS as is.
  filter: {
    filter: 'grayscale(1)',
  },
  saturation: {
    backgroundColor: '#ffffff',
    mixBlendMode: 'saturation',
  },
  wash: {
    backgroundColor: 'rgba(255,255,255,0.22)',
  },
});
