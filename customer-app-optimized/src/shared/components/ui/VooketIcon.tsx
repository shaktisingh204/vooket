/**
 * VooketIcon — the single wrapper every in-app lucide icon goes through.
 *
 * Centralising the icon surface gives us one place to apply the themed stroke
 * colour, keep stroke weights consistent with the rest of the UI, and (when a
 * `tint` is set) drop the icon into a soft, rounded tile that respects the
 * module palette — the same red/gold feel the Food and Grocery modules use.
 *
 * The pill backdrop goes through `themedStyles` so the dark adapter remaps the
 * tint (deep food red / dimmed amber) correctly.
 */
import React from 'react';
import { View, type StyleProp, type ViewStyle } from 'react-native';
import * as LucideIcons from 'lucide-react-native';
import { colors, withAlpha } from '@/shared/theme';
import { themedStyles, themeTokens } from '@/shared/theme/adapt';

export type VooketIconName = keyof typeof LucideIcons;

export type VooketIconSize = 'sm' | 'md' | 'lg' | 'xl';

export type VooketIconTint = 'food' | 'grocery' | 'neutral';

export interface VooketIconProps {
  name: VooketIconName;
  size?: VooketIconSize | number;
  color?: string;
  tint?: VooketIconTint | null;
  strokeWidth?: number;
  style?: StyleProp<ViewStyle>;
}

const SIZE_SCALE: Record<VooketIconSize, number> = {
  sm: 16,
  md: 22,
  lg: 28,
  xl: 40,
};

const PILL_SIZE: Record<VooketIconSize, number> = {
  sm: 40,
  md: 56,
  lg: 72,
  xl: 96,
};

function resolveIconSize(size: VooketIconProps['size']): number {
  if (typeof size === 'number') return size;
  return SIZE_SCALE[size ?? 'md'];
}

function resolvePillSize(size: VooketIconProps['size']): number {
  if (typeof size === 'number') return Math.round(size * 2.4);
  return PILL_SIZE[size ?? 'md'];
}

const pillStyles = themedStyles({
  food: {
    backgroundColor: withAlpha(colors.food[500], 0.12),
  },
  grocery: {
    backgroundColor: withAlpha(colors.grocery[500], 0.16),
  },
  neutral: {
    backgroundColor: colors.ink[50],
  },
});

const TINT_STROKE: Record<VooketIconTint, string> = {
  food: colors.food[600],
  grocery: colors.grocery[700],
  neutral: colors.ink[900],
};

export function VooketIcon({
  name,
  size = 'md',
  color,
  tint = null,
  strokeWidth = 1.8,
  style,
}: VooketIconProps) {
  const LucideComponent = LucideIcons[name] as React.ComponentType<{
    size?: number;
    color?: string;
    strokeWidth?: number;
  }>;

  if (!LucideComponent) {
    if (__DEV__) {
      // eslint-disable-next-line no-console
      console.warn(`[VooketIcon] Unknown lucide icon: "${String(name)}"`);
    }
    return null;
  }

  const iconSize = resolveIconSize(size);
  const strokeColor = color ?? (tint ? TINT_STROKE[tint] : themeTokens().text);

  const iconNode = <LucideComponent size={iconSize} color={strokeColor} strokeWidth={strokeWidth} />;

  if (!tint) {
    return <View style={style}>{iconNode}</View>;
  }

  const pillSize = resolvePillSize(size);
  return (
    <View
      style={[
        {
          width: pillSize,
          height: pillSize,
          borderRadius: 999,
          alignItems: 'center',
          justifyContent: 'center',
        },
        pillStyles[tint],
        style,
      ]}
    >
      {iconNode}
    </View>
  );
}

export default VooketIcon;

// Usage:
// <VooketIcon name="ShoppingBasket" size="md" tint="grocery" />
