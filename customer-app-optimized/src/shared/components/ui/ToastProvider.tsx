import React, { useEffect, useRef, useState } from 'react';
import { Animated, Easing, PanResponder, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { Check, Info, X } from 'lucide-react-native';
import { useToastStore, type Toast, type ToastType } from '@/shared/stores/toastStore';
import { colors } from '@/shared/theme';
import { bg, themedStyles } from '@/shared/theme/adapt';

type IconComponent = React.ComponentType<{ size?: number; color?: string; strokeWidth?: number }>;

const TYPE_STYLES: Record<ToastType, { bg: string; Icon: IconComponent | null }> = {
  success: { bg: colors.success, Icon: Check },
  error: { bg: colors.danger, Icon: X },
  info: { bg: colors.brand[700], Icon: Info },
  default: { bg: colors.ink[900], Icon: null },
};

export function ToastProvider() {
  const insets = useSafeAreaInsets();
  const toasts = useToastStore((s) => s.toasts);
  const dismissToast = useToastStore((s) => s.dismissToast);

  // Keep locally-rendered toasts alive for the exit animation after the store
  // removes them. `exiting` carries toasts no longer in the store but still
  // animating out.
  const [exiting, setExiting] = useState<Toast[]>([]);
  const prevRef = useRef<Toast[]>([]);
  useEffect(() => {
    const prev = prevRef.current;
    const nextIds = new Set(toasts.map((t) => t.id));
    const removed = prev.filter((t) => !nextIds.has(t.id));
    if (removed.length) {
      setExiting((cur) => {
        const seen = new Set(cur.map((t) => t.id));
        const add = removed.filter((t) => !seen.has(t.id));
        return add.length ? [...cur, ...add] : cur;
      });
    }
    prevRef.current = toasts;
  }, [toasts]);

  const liveIds = new Set(toasts.map((t) => t.id));
  const list: { toast: Toast; isExiting: boolean; index: number }[] = [
    ...toasts.map((t, index) => ({ toast: t, isExiting: false, index })),
    ...exiting
      .filter((t) => !liveIds.has(t.id))
      .map((t) => ({ toast: t, isExiting: true, index: 0 })),
  ];

  const onExited = (id: number) => {
    setExiting((cur) => cur.filter((t) => t.id !== id));
  };

  return (
    <View pointerEvents="box-none" style={[styles.container, { top: insets.top + 8 }]}>
      {list.map(({ toast, isExiting, index }) => (
        <ToastItem
          key={toast.id}
          toast={toast}
          index={index}
          isExiting={isExiting}
          onPress={() => dismissToast(toast.id)}
          onExited={() => onExited(toast.id)}
        />
      ))}
    </View>
  );
}

interface ToastItemProps {
  toast: Toast;
  index: number;
  isExiting: boolean;
  onPress: () => void;
  onExited: () => void;
}

function ToastItem({ toast, index, isExiting, onPress, onExited }: ToastItemProps) {
  const style = TYPE_STYLES[toast.type];
  const translateY = useRef(new Animated.Value(-24)).current;
  const opacity = useRef(new Animated.Value(0)).current;
  const dismissedRef = useRef(false);

  const runExit = React.useCallback(
    (final: () => void) => {
      if (dismissedRef.current) return;
      dismissedRef.current = true;
      Animated.parallel([
        Animated.timing(translateY, {
          toValue: -16,
          duration: 160,
          easing: Easing.out(Easing.cubic),
          useNativeDriver: true,
        }),
        Animated.timing(opacity, {
          toValue: 0,
          duration: 160,
          easing: Easing.out(Easing.cubic),
          useNativeDriver: true,
        }),
      ]).start(() => final());
    },
    [opacity, translateY],
  );

  // Mount animation — staggered 40ms per stacked index.
  useEffect(() => {
    const delay = index * 40;
    const anim = Animated.parallel([
      Animated.spring(translateY, {
        toValue: 0,
        damping: 22,
        stiffness: 260,
        useNativeDriver: true,
        delay,
      }),
      Animated.timing(opacity, {
        toValue: 1,
        duration: 220,
        easing: Easing.out(Easing.cubic),
        useNativeDriver: true,
        delay,
      }),
    ]);
    anim.start();
    return () => anim.stop();
    // Only run on mount; index reflects initial stacking order.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // When the store removes this toast, run the exit animation then unmount.
  useEffect(() => {
    if (isExiting) {
      runExit(onExited);
    }
  }, [isExiting, runExit, onExited]);

  const pan = useRef(
    PanResponder.create({
      onMoveShouldSetPanResponder: (_, g) => g.dy < -4 || g.vy < -0.05,
      onPanResponderMove: (_, g) => {
        if (g.dy < 0) translateY.setValue(g.dy);
      },
      onPanResponderRelease: (_, g) => {
        const velocity = -g.vy; // upward positive
        if (velocity > 0.11 || g.dy < -32) {
          runExit(onPress);
        } else {
          Animated.spring(translateY, {
            toValue: 0,
            damping: 22,
            stiffness: 260,
            useNativeDriver: true,
          }).start();
        }
      },
    }),
  ).current;

  const Icon = style.Icon;

  return (
    <Animated.View
      {...pan.panHandlers}
      style={[
        styles.toast,
        { backgroundColor: bg(style.bg), opacity, transform: [{ translateY }] },
      ]}
    >
      <Animated.View
        // Nested pressable surface via onStartShouldSetResponder keeps swipe
        // handling on the parent; a quick tap triggers dismiss.
        onStartShouldSetResponder={() => true}
        onResponderRelease={() => onPress()}
        style={styles.row}
      >
        {Icon ? (
          <View style={styles.iconWrap}>
            <Icon size={12} color="#fff" strokeWidth={2.4} />
          </View>
        ) : null}
        <Text style={styles.message}>{toast.message}</Text>
      </Animated.View>
    </Animated.View>
  );
}

const styles = themedStyles({
  container: {
    position: 'absolute',
    left: 16,
    right: 16,
    zIndex: 1000,
    gap: 8,
  },
  toast: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    paddingVertical: 12,
    paddingHorizontal: 14,
    borderRadius: 12,
    shadowColor: '#000',
    shadowOpacity: 0.2,
    shadowRadius: 16,
    shadowOffset: { width: 0, height: 6 },
    elevation: 6,
  },
  row: {
    flex: 1,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
  },
  iconWrap: {
    width: 18,
    height: 18,
    borderRadius: 5,
    backgroundColor: 'rgba(255,255,255,0.22)',
    alignItems: 'center',
    justifyContent: 'center',
  },
  message: {
    color: '#fff',
    fontSize: 14,
    fontWeight: '600',
    flex: 1,
  },
});
