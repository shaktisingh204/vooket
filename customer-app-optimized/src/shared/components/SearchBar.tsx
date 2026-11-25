import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { AccessibilityInfo, Animated, Easing, Pressable, Text, View, type StyleProp, type TextStyle } from 'react-native';
import { usePathname, useRouter } from 'expo-router';
import { Mic, Search } from 'lucide-react-native';
import { useAppStore } from '@/shared/stores/appStore';
import { HERO_THEMES, activeService, serviceTheme, colors } from '@/shared/theme';
import { useSearchHints } from '@/shared/hooks/useSearchHints';
import { bg, fg, themedStyles } from '@/shared/theme/adapt';

/** How long each word stays before the next one slides up. */
export const SEARCH_HINT_INTERVAL_MS = 2500;
const HINT_LINE_HEIGHT = 20;

/**
 * `Search "biryani"` → `Search "rasagola"` …: the quoted word slides up and the
 * next one slides in from below, one after another. With reduce-motion on the
 * words still change, just without the slide.
 */
function RotatingHint({ words, style }: { words: string[]; style: StyleProp<TextStyle> }) {
  const [index, setIndex] = useState(0);
  const progress = useRef(new Animated.Value(0)).current;
  const reduceMotion = useRef(false);

  useEffect(() => {
    AccessibilityInfo.isReduceMotionEnabled?.()
      .then((enabled) => {
        reduceMotion.current = enabled;
      })
      .catch(() => undefined);
  }, []);

  useEffect(() => {
    if (words.length < 2) return;
    const timer = setInterval(() => {
      if (reduceMotion.current) {
        setIndex((i) => (i + 1) % words.length);
        return;
      }
      Animated.timing(progress, {
        toValue: 1,
        duration: 380,
        easing: Easing.out(Easing.cubic),
        useNativeDriver: true,
      }).start(({ finished }) => {
        if (finished) setIndex((i) => (i + 1) % words.length);
      });
    }, SEARCH_HINT_INTERVAL_MS);
    return () => clearInterval(timer);
  }, [words.length, progress]);

  // Reset only after the new word is committed, so the old one never flashes back.
  useLayoutEffect(() => {
    progress.setValue(0);
  }, [index, progress]);

  const current = words[index % Math.max(words.length, 1)] ?? '';
  const next = words[(index + 1) % Math.max(words.length, 1)] ?? '';
  const outY = progress.interpolate({ inputRange: [0, 1], outputRange: [0, -HINT_LINE_HEIGHT] });
  const inY = progress.interpolate({ inputRange: [0, 1], outputRange: [HINT_LINE_HEIGHT, 0] });
  const outOpacity = progress.interpolate({ inputRange: [0, 1], outputRange: [1, 0] });

  return (
    <View style={hintStyles.row} pointerEvents="none">
      <Text style={[style, hintStyles.prefix]} numberOfLines={1}>
        Search{' '}
      </Text>
      <View style={hintStyles.window}>
        <Animated.Text
          style={[style, hintStyles.word, { opacity: outOpacity, transform: [{ translateY: outY }] }]}
          numberOfLines={1}
        >
          {`"${current}"`}
        </Animated.Text>
        {words.length > 1 ? (
          <Animated.Text
            style={[style, hintStyles.word, hintStyles.incoming, { opacity: progress, transform: [{ translateY: inY }] }]}
            numberOfLines={1}
            importantForAccessibility="no"
            accessibilityElementsHidden
          >
            {`"${next}"`}
          </Animated.Text>
        ) : null}
      </View>
    </View>
  );
}

const hintStyles = themedStyles({
  row: {
    flex: 1,
    minWidth: 0,
    flexDirection: 'row',
    alignItems: 'center',
  },
  window: {
    flex: 1,
    minWidth: 0,
    height: HINT_LINE_HEIGHT,
    overflow: 'hidden',
    justifyContent: 'center',
  },
  prefix: {
    flex: 0,
    flexShrink: 0,
    lineHeight: HINT_LINE_HEIGHT,
  },
  word: {
    flex: 0,
    lineHeight: HINT_LINE_HEIGHT,
  },
  incoming: {
    position: 'absolute',
    top: 0,
    left: 0,
    right: 0,
  },
});

interface SearchBarProps {
  /**
   * 'dark' translucent-on-dark, 'brand' solid light on the themed band,
   * 'light' neutral pill, 'food' flat white rounded rectangle with the Food
   * accent outlined icons and a divider before the mic (Food home row).
   */
  variant?: 'dark' | 'brand' | 'light' | 'food';
  onMic?: () => void;
}

export function SearchBar({ variant = 'dark', onMic }: SearchBarProps) {
  const router = useRouter();
  const pathname = usePathname();
  const storedService = useAppStore((s) => s.service);

  // Search stays service-specific per route, falling back to the stored service on `/`.
  const service = activeService(pathname) ?? storedService;
  const theme = serviceTheme(service);
  const light = variant === 'light';
  const brand = variant === 'brand';
  const food = variant === 'food';
  const hero = HERO_THEMES[activeService(pathname) ?? 'neutral'];
  const accent = colors.food[600];
  const hints = useSearchHints(service === 'food' || service === 'grocery' ? service : 'rides');

  const goSearch = () => router.push(`/search?type=${service}` as never);
  // The mic opens search already listening (voice search, §7.1).
  const goVoiceSearch = () => router.push(`/search?type=${service}&voice=1` as never);

  return (
    <Pressable
      accessibilityLabel={theme.searchPlaceholder}
      onPress={goSearch}
      style={[
        styles.field,
        food ? styles.fieldFood : light ? styles.fieldLight : brand ? styles.fieldBrand : styles.fieldDark,
      ]}
    >
      <Search size={20} color={fg(food ? accent : colors.neutral[400])} style={styles.searchIcon} />
      {hints.length > 0 ? (
        <RotatingHint words={hints} style={[styles.placeholder, food && styles.placeholderFood]} />
      ) : (
        <Text style={[styles.placeholder, food && styles.placeholderFood]} numberOfLines={1}>
          {theme.searchPlaceholder}
        </Text>
      )}
      {food ? <View style={styles.divider} /> : null}
      <Pressable
        onPress={(e) => {
          e.stopPropagation();
          if (onMic) onMic();
          else goVoiceSearch();
        }}
        style={[
          styles.mic,
          food
            ? styles.micFood
            : brand
              ? { backgroundColor: bg(hero.searchAccent) }
              : light
                ? styles.micLight
                : { backgroundColor: bg(theme.solid) },
        ]}
        hitSlop={6}
        accessibilityLabel="Voice search"
      >
        <Mic
          size={food ? 20 : 18}
          color={fg(food ? accent : brand ? hero.activeContrast : light ? colors.neutral[500] : theme.activeText)}
        />
      </Pressable>
    </Pressable>
  );
}

const styles = themedStyles({
  field: {
    flexDirection: 'row',
    alignItems: 'center',
    height: 48,
    paddingLeft: 16,
    paddingRight: 6,
    gap: 10,
  },
  fieldFood: {
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    backgroundColor: '#fff',
    paddingLeft: 14,
    paddingRight: 6,
    gap: 8,
  },
  fieldLight: {
    borderRadius: 999,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    backgroundColor: colors.ink[50],
  },
  fieldBrand: {
    borderRadius: 16,
    backgroundColor: '#fff',
    shadowColor: '#000',
    shadowOpacity: 0.35,
    shadowRadius: 18,
    shadowOffset: { width: 0, height: 8 },
    elevation: 4,
  },
  fieldDark: {
    borderRadius: 16,
    backgroundColor: 'rgba(255,255,255,0.1)',
    borderWidth: 1,
    borderColor: 'rgba(255,255,255,0.2)',
  },
  searchIcon: {},  placeholder: {
    flex: 1,
    minWidth: 0,
    fontSize: 13.5,
    color: colors.neutral[500],
  },
  placeholderFood: {
    fontFamily: 'Outfit_400Regular',
    fontSize: 14,
    color: colors.neutral[500],
  },
  divider: {
    width: 1,
    height: 22,
    backgroundColor: colors.neutral[200],
    marginHorizontal: 2,
  },
  mic: {
    width: 36,
    height: 36,
    borderRadius: 12,
    alignItems: 'center',
    justifyContent: 'center',
  },
  micLight: {
    borderRadius: 999,
  },
  micFood: {
    backgroundColor: 'transparent',
  },
});