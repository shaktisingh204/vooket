import React, { useCallback, useEffect, useRef, useState } from 'react';
import {
  Animated,
  Easing,
  KeyboardAvoidingView,
  Modal,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
  type LayoutChangeEvent,
  type ModalProps,
  type ViewStyle,
} from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { BlurView } from 'expo-blur';
import { X } from 'lucide-react-native';
import { colors } from '@/shared/theme';
import { useColorScheme } from '@/shared/theme/appearance';
import { bg, fg, themedStyles, themeTokens } from '@/shared/theme/adapt';

interface BottomSheetProps {
  visible: boolean;
  onClose: () => void;
  title?: string;
  subtitle?: string;
  showHandle?: boolean;
  showClose?: boolean;
  /** Optional node rendered in the header, left of the close button. */
  headerRight?: React.ReactNode;
  maxHeight?: ViewStyle['maxHeight'];
  /** When true, the body scrolls within the sheet's max height. */
  scrollable?: boolean;
  /** Optional fixed footer rendered below the (scrollable) body. */
  footer?: React.ReactNode;
  children: React.ReactNode;
  presentationStyle?: ModalProps['presentationStyle'];
  /** Lift the sheet above the keyboard (iOS) so inputs/footers stay reachable. */
  keyboardAware?: boolean;
}

const SHEET_EASING = Easing.bezier(0.32, 0.72, 0, 1);

/**
 * A lightweight Modal-based bottom sheet — the native stand-in for the web
 * app's dialog sheets. Mounted per screen; slides up from the bottom with a
 * tappable backdrop.
 */
export function BottomSheet({
  visible,
  onClose,
  title,
  subtitle,
  showHandle = true,
  showClose = true,
  headerRight,
  maxHeight = '88%',
  scrollable = false,
  footer,
  children,
  presentationStyle,
  keyboardAware = false,
}: BottomSheetProps) {
  const insets = useSafeAreaInsets();
  const scheme = useColorScheme();
  const translateY = useRef(new Animated.Value(0)).current;
  const backdropOpacity = useRef(new Animated.Value(0)).current;
  const [sheetHeight, setSheetHeight] = useState(0);
  const sheetHeightRef = useRef(0);

  useEffect(() => {
    if (visible) {
      // Fall back to a generous offset until the first onLayout fires.
      const start = sheetHeightRef.current > 0 ? sheetHeightRef.current : 600;
      translateY.setValue(start);
      backdropOpacity.setValue(0);
      Animated.parallel([
        Animated.timing(translateY, {
          toValue: 0,
          duration: 420,
          easing: SHEET_EASING,
          useNativeDriver: true,
        }),
        Animated.timing(backdropOpacity, {
          toValue: 1,
          duration: 420,
          easing: SHEET_EASING,
          useNativeDriver: true,
        }),
      ]).start();
    }
  }, [visible, translateY, backdropOpacity]);

  const close = useCallback(() => {
    const end = sheetHeightRef.current > 0 ? sheetHeightRef.current : 620;
    Animated.parallel([
      Animated.timing(translateY, {
        toValue: end,
        duration: 220,
        easing: SHEET_EASING,
        useNativeDriver: true,
      }),
      Animated.timing(backdropOpacity, {
        toValue: 0,
        duration: 220,
        easing: SHEET_EASING,
        useNativeDriver: true,
      }),
    ]).start(() => onClose());
  }, [onClose, translateY, backdropOpacity]);

  const onSheetLayout = useCallback((event: LayoutChangeEvent) => {
    const h = event.nativeEvent.layout.height;
    if (h > 0 && h !== sheetHeightRef.current) {
      sheetHeightRef.current = h;
      setSheetHeight(h);
    }
  }, []);

  const handleColor = scheme === 'dark' ? '#51504a' : colors.neutral[300];

  const sheet = (
    <Animated.View
      onLayout={onSheetLayout}
      style={[
        styles.sheet,
        { maxHeight, paddingBottom: Math.max(insets.bottom, 12), transform: [{ translateY }] },
      ]}
    >
      {showHandle && <View style={[styles.handle, { backgroundColor: handleColor }]} />}
      {(title || showClose) && (
        <View style={styles.header}>
          <View style={styles.titleWrap}>
            {title ? <Text style={styles.title}>{title}</Text> : null}
            {subtitle ? <Text style={styles.subtitle}>{subtitle}</Text> : null}
          </View>
          {headerRight}
          {showClose && (
            <Pressable onPress={close} hitSlop={10} style={styles.closeBtn} accessibilityLabel="Close sheet">
              <X size={20} color={fg(colors.neutral[500])} />
            </Pressable>
          )}
        </View>
      )}
      {scrollable ? (
        <ScrollView
          style={styles.scroll}
          contentContainerStyle={styles.scrollContent}
          showsVerticalScrollIndicator={false}
          keyboardShouldPersistTaps="handled"
        >
          {children}
        </ScrollView>
      ) : (
        <View style={styles.body}>{children}</View>
      )}
      {footer ? <View style={styles.footer}>{footer}</View> : null}
    </Animated.View>
  );

  // Silence unused-state lint: sheetHeight is kept only to trigger re-renders
  // (the animation reads from the ref).
  void sheetHeight;

  return (
    <Modal
      visible={visible}
      transparent
      animationType="none"
      onRequestClose={close}
      statusBarTranslucent
      presentationStyle={presentationStyle}
    >
      <View style={styles.root}>
        <Animated.View style={[StyleSheet.absoluteFill, { opacity: backdropOpacity }]}>
          {Platform.OS === 'ios' ? (
            <BlurView
              intensity={20}
              tint={scheme === 'dark' ? 'dark' : 'light'}
              style={StyleSheet.absoluteFill}
            />
          ) : null}
          <View style={[StyleSheet.absoluteFill, styles.backdrop]}>
            <Pressable style={StyleSheet.absoluteFill} onPress={close} accessibilityLabel="Close" />
          </View>
        </Animated.View>
        {keyboardAware ? (
          <KeyboardAvoidingView
            style={styles.keyboardAware}
            behavior={Platform.OS === 'ios' ? 'padding' : undefined}
          >
            {sheet}
          </KeyboardAvoidingView>
        ) : (
          sheet
        )}
      </View>
    </Modal>
  );
}

const styles = themedStyles({
  root: {
    flex: 1,
    justifyContent: 'flex-end',
  },
  keyboardAware: {
    width: '100%',
  },
  backdrop: {
    backgroundColor: bg(themeTokens().overlay),
  },
  sheet: {
    flexDirection: 'column',
    backgroundColor: colors.white,
    borderTopLeftRadius: 24,
    borderTopRightRadius: 24,
    paddingHorizontal: 20,
    paddingTop: 8,
    shadowColor: '#000',
    shadowOpacity: 0.25,
    shadowRadius: 24,
    shadowOffset: { width: 0, height: -6 },
    elevation: 16,
  },
  handle: {
    alignSelf: 'center',
    width: 36,
    height: 5,
    borderRadius: 2.5,
    marginBottom: 10,
  },
  header: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: 12,
    paddingBottom: 12,
  },
  titleWrap: {
    flex: 1,
  },
  title: {
    fontSize: 18,
    fontWeight: '800',
    color: colors.ink[900],
  },
  subtitle: {
    marginTop: 2,
    fontSize: 13,
    color: colors.neutral[500],
  },
  closeBtn: {
    width: 32,
    height: 32,
    borderRadius: 16,
    backgroundColor: colors.ink[50],
    alignItems: 'center',
    justifyContent: 'center',
  },
  body: {
    paddingBottom: 8,
  },
  scroll: {
    flexShrink: 1,
  },
  scrollContent: {
    paddingBottom: 8,
  },
  footer: {
    borderTopWidth: 1,
    borderTopColor: colors.ink[50],
    paddingTop: 12,
  },
});
