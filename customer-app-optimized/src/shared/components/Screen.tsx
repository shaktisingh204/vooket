import React, { useState } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, View, type ScrollViewProps, type StyleProp, type ViewStyle } from 'react-native';
import { AppHeader } from '@/shared/components/AppHeader';
import { usePathname } from 'expo-router';
import { BottomNav, isHomeRoute } from '@/shared/components/BottomNav';
import { colors } from '@/shared/theme';
import { bg, themedStyles } from '@/shared/theme/adapt';

interface ScreenProps {
  /** 'auto' renders AppHeader (themed on top routes, dark elsewhere); a node is rendered as-is; null skips. */
  header?: React.ReactNode | 'auto' | null;
  children: React.ReactNode;
  bottomBar?: React.ReactNode;
  /**
   * Show the Food / Grocery / Rides switcher. It only ever renders on the three
   * home routes; inner screens never show it, whatever they pass here.
   */
  bottomNav?: boolean;
  scroll?: boolean;
  contentStyle?: StyleProp<ViewStyle>;
  scrollProps?: ScrollViewProps;
  padded?: boolean;
  /** Root background. Defaults to the warm ink-50 canvas; grocery screens use grocery-50. */
  background?: string;
  /**
   * Node pinned over the top of the scroll area, outside the ScrollView so it
   * does not scroll (Food's two-stage sticky header). The wrapper ignores
   * touches, so only the controls inside it capture them.
   */
  overlay?: React.ReactNode;
  /**
   * Node rendered between the header and the scroll body, in normal layout
   * flow, so it never scrolls away. Native alternative to web CSS
   * `position: sticky` (Grocery's pinned category strip). Because it is a
   * sibling of the ScrollView, scrolled content can never slide beneath it and
   * there is always exactly one instance on screen.
   */
  stickyHeader?: React.ReactNode;
}

/**
 * The shared page shell (native port of web AppShell + layout).
 * Header at top, scrollable content on ink-50, optional bottom bar and the
 * primary BottomNav. Keyboards are pushed up on iOS.
 */
export function Screen({
  header = 'auto',
  children,
  bottomBar,
  bottomNav = true,
  scroll = true,
  contentStyle,
  scrollProps,
  padded = true,
  background,
  overlay,
  stickyHeader,
}: ScreenProps) {
  const pathname = usePathname();
  const showNav = bottomNav && isHomeRoute(pathname);
  // Measured height of the dock (switcher + live order card + cart pill), so
  // the scroll content and bottom bar always clear it.
  const [navHeight, setNavHeight] = useState(90);
  const body = (
    <>
      {header !== null && (header === 'auto' ? <AppHeader /> : header)}
      {stickyHeader}
      {scroll ? (
        <ScrollView
          style={styles.scroll}
          contentContainerStyle={[
            padded && { paddingBottom: 24 + (bottomBar ? 88 : 0) + (showNav ? navHeight : 0) },
            contentStyle,
          ]}
          showsVerticalScrollIndicator={false}
          keyboardShouldPersistTaps="handled"
          keyboardDismissMode={Platform.OS === 'ios' ? 'interactive' : 'on-drag'}
          {...scrollProps}
        >
          {children}
        </ScrollView>
      ) : (
        <View style={[styles.fixed, contentStyle]}>{children}</View>
      )}
    </>
  );

  return (
    /* No root bottom padding for `bottomNav`: the dock is laid out in normal
       flow and already pads itself for the safe area, so reserving space here
       too would leave a coloured strip hanging below the dock instead of it
       running flush to the screen edge. */
    <KeyboardAvoidingView
      style={[styles.root, background ? { backgroundColor: bg(background) } : null]}
      behavior={Platform.OS === 'ios' ? 'padding' : undefined}
    >
      {body}
      {overlay ? (
        <View style={styles.overlay} pointerEvents="box-none">
          {overlay}
        </View>
      ) : null}
      {bottomBar ? (
        <View style={[styles.bottomBarWrap, showNav && { paddingBottom: 16 + navHeight }]}>
          {bottomBar}
        </View>
      ) : null}
      {showNav ? <BottomNav onHeightChange={setNavHeight} /> : null}
    </KeyboardAvoidingView>
  );
}

const styles = themedStyles({
  root: {
    flex: 1,
    backgroundColor: colors.ink[50],
  },
  scroll: {
    flex: 1,
  },
  fixed: {
    flex: 1,
    /* Let fixed-body screens own nested scroll regions without overflowing. */
    minHeight: 0,
  },
  overlay: {
    position: 'absolute',
    top: 0,
    left: 0,
    right: 0,
    zIndex: 20,
  },
  bottomBarWrap: {
    backgroundColor: colors.white,
    borderTopWidth: 1,
    borderTopColor: 'rgba(23,20,15,0.06)',
    paddingHorizontal: 16,
    paddingTop: 10,
    paddingBottom: 10,
  },
});