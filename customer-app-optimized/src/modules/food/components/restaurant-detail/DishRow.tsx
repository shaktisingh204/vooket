/**
 * One dish on the restaurant menu: food mark (+ chilli), name, the "Highly
 * reordered" bar, price with the struck original and the blue "% OFF", a
 * three-line description that expands on "more", the coupon note and the
 * save / share circles; the photo sits on the right with the ADD pill
 * straddling its bottom edge (the pill turns into the quantity stepper once
 * the dish is in the cart). A dish without a photo keeps the same ADD pill.
 */
import { memo, useEffect, useState } from 'react';
import { Pressable, Share, StyleSheet, Text, View, type TextLayoutEventData, type NativeSyntheticEvent } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useRouter } from 'expo-router';
import { Bookmark, Forward, Star } from 'lucide-react-native';
import { AddToCartControl } from '@/shared/components/product/AddToCart';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { hasActiveOptionGroups } from '@/shared/utils/productOptions';
import { carryProduct } from '@/shared/utils/routeState';
import { getBranding } from '@/shared/utils/branding';
import { toast } from '@/shared/stores/toastStore';
import { colors } from '@/modules/food/styles/theme';
import { ChilliIcon, DashedLine, FoodMark } from './glyphs';
import {
  isBestseller,
  isHighlyReordered,
  isSpicy,
  productDiscountPercent,
  productOriginalPrice,
  rupees,
  type DetailProduct,
} from './model';

// Same device-local list the shared menu row and product screen use, so a dish
// saved here shows as saved everywhere (there is no server wishlist).
const SAVED_KEY = 'sb.saved-products';

async function readSaved(): Promise<number[]> {
  try {
    const raw = await AsyncStorage.getItem(SAVED_KEY);
    const parsed: unknown = raw ? JSON.parse(raw) : [];
    return Array.isArray(parsed) ? parsed.filter((n): n is number => typeof n === 'number') : [];
  } catch {
    return [];
  }
}

const DESC_LINES = 3;

function Description({ text }: { text: string }) {
  const [expanded, setExpanded] = useState(false);
  const [clipped, setClipped] = useState<string | null>(null);
  const [measured, setMeasured] = useState(false);

  const onMeasure = (e: NativeSyntheticEvent<TextLayoutEventData>) => {
    if (measured) return;
    const lines = e.nativeEvent.lines;
    setMeasured(true);
    if (lines.length <= DESC_LINES) return;
    const head = lines
      .slice(0, DESC_LINES)
      .map((l) => l.text)
      .join('');
    // Leave room for "...more" on the last line.
    setClipped(head.slice(0, Math.max(0, head.length - 8)).trimEnd());
  };

  return (
    <View style={styles.descWrap}>
      {/* Invisible full-length copy, measured once to find where line 3 ends. */}
      {!measured && (
        <Text style={[styles.desc, styles.measure]} onTextLayout={onMeasure} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
          {text}
        </Text>
      )}
      {expanded || !clipped ? (
        <Text style={styles.desc} numberOfLines={expanded || measured ? undefined : DESC_LINES}>
          {text}
        </Text>
      ) : (
        <Text style={styles.desc}>
          {clipped}
          <Text style={styles.more} onPress={() => setExpanded(true)} accessibilityRole="button">
            ...more
          </Text>
        </Text>
      )}
    </View>
  );
}

/**
 * The ADD control, or, while the restaurant cannot take this dish yet (closed
 * with no delivery slot chosen), the same-looking pill whose tap runs
 * `onBlocked` (the page opens the slot picker) instead of a doomed add.
 */
export function GuardedAdd({
  product,
  size,
  onBlocked,
}: {
  product: DetailProduct;
  size: 'outline' | 'add';
  onBlocked?: () => void;
}) {
  const control = <AddToCartControl productId={product.id} type="food" size={size} product={product} />;
  if (!onBlocked) return control;
  return (
    <View>
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" pointerEvents="none">
        {control}
      </View>
      <Pressable
        onPress={onBlocked}
        style={StyleSheet.absoluteFill}
        hitSlop={6}
        accessibilityRole="button"
        accessibilityLabel={`Add ${product.name} to cart`}
        testID={`guarded-add-${product.id}`}
      />
    </View>
  );
}

function DishRowImpl({
  product,
  last = false,
  onAddBlocked,
}: {
  product: DetailProduct;
  last?: boolean;
  /** Set while the dish cannot be added yet (closed restaurant, no slot). */
  onAddBlocked?: () => void;
}) {
  const router = useRouter();
  const off = productDiscountPercent(product);
  const original = productOriginalPrice(product);
  const customisable = product.product_type === 'variable' || hasActiveOptionGroups(product);
  const reorderRatio = Math.min(1, Math.max(0.15, Number(product.reorder_ratio ?? 0.6)));
  const hasImage = !!product.image;

  const [saved, setSaved] = useState(false);
  useEffect(() => {
    let alive = true;
    void readSaved().then((ids) => alive && setSaved(ids.includes(product.id)));
    return () => {
      alive = false;
    };
  }, [product.id]);

  const open = () => {
    carryProduct(product, 'food');
    router.push(`/product/${product.id}?service=food` as never);
  };

  const toggleSaved = async () => {
    const ids = await readSaved();
    const next = ids.includes(product.id) ? ids.filter((id) => id !== product.id) : [...ids, product.id];
    try {
      await AsyncStorage.setItem(SAVED_KEY, JSON.stringify(next));
    } catch {
      /* Storage may be unavailable; the state below still reflects the tap. */
    }
    const now = next.includes(product.id);
    setSaved(now);
    toast(now ? 'Saved for later' : 'Removed from saved items');
  };

  const share = () => {
    void Share.share({ message: `${product.name} on ${getBranding().name}` }).catch(() => undefined);
  };

  const add = <GuardedAdd product={product} size="outline" onBlocked={onAddBlocked} />;

  return (
    <View>
      <Pressable onPress={open} style={({ pressed }) => [styles.row, pressed && { opacity: 0.95 }]} accessibilityLabel={product.name}>
        <View style={styles.info}>
          <View style={styles.marks}>
            <FoodMark isVeg={product.is_veg} size={18} />
            {isSpicy(product) && <ChilliIcon size={18} />}
            {isBestseller(product) && (
              <View style={styles.bestBadge}>
                <Star size={10} color="#b45309" fill="#f59e0b" strokeWidth={0} />
                <Text style={styles.bestText}>Bestseller</Text>
              </View>
            )}
          </View>

          <Text style={styles.name}>{product.name}</Text>

          {isHighlyReordered(product) && (
            <View style={styles.reorderRow}>
              <View style={styles.reorderTrack}>
                <View style={[styles.reorderFill, { width: `${Math.round(reorderRatio * 100)}%` }]} />
              </View>
              <Text style={styles.reorderText}>Highly reordered</Text>
            </View>
          )}

          <View style={styles.priceRow}>
            <Text style={styles.price}>{rupees(product.price)}</Text>
            {original !== null && <Text style={styles.original}>{rupees(original)}</Text>}
          </View>
          {off !== null && product.is_available && <Text style={styles.off}>{off}% OFF</Text>}

          {product.description ? <Description text={product.description} /> : null}

          {product.coupon_eligible === false && <Text style={styles.noCoupon}>NOT ELIGIBLE FOR COUPONS</Text>}
          {!product.is_available && <Text style={styles.soldOut}>Currently unavailable</Text>}

          <View style={styles.actions}>
            <Pressable
              onPress={() => void toggleSaved()}
              style={[styles.circle, saved && styles.circleOn]}
              hitSlop={6}
              accessibilityRole="button"
              accessibilityState={{ selected: saved }}
              accessibilityLabel={saved ? `Remove ${product.name} from saved items` : `Save ${product.name} for later`}
            >
              <Bookmark size={16} color={saved ? colors.food[600] : colors.neutral[500]} fill={saved ? colors.food[600] : 'transparent'} strokeWidth={1.8} />
            </Pressable>
            <Pressable onPress={share} style={styles.circle} hitSlop={6} accessibilityRole="button" accessibilityLabel={`Share ${product.name}`}>
              <Forward size={17} color={colors.neutral[500]} strokeWidth={1.8} />
            </Pressable>
          </View>
        </View>

        {hasImage ? (
          <View style={styles.media}>
            <View style={styles.photo}>
              <ProductImage src={product.image} style={styles.photoImg} rounded={false} />
              {!product.is_available && <View style={styles.photoShade} />}
            </View>
            <View style={styles.addOnPhoto}>{add}</View>
            {customisable ? <Text style={styles.customisable}>customisable</Text> : <View style={styles.addSpacer} />}
          </View>
        ) : (
          <View style={styles.mediaBare}>
            {add}
            {customisable ? <Text style={[styles.customisable, { marginTop: 6 }]}>customisable</Text> : null}
          </View>
        )}
      </Pressable>
      {!last && <DashedLine color={colors.neutral[200]} style={styles.sep} />}
    </View>
  );
}

export const DishRow = memo(DishRowImpl);

const PHOTO = 148;

const styles = StyleSheet.create({
  row: {
    flexDirection: 'row',
    paddingHorizontal: 16,
    paddingVertical: 20,
    backgroundColor: '#fff',
  },
  info: {
    flex: 1,
    minWidth: 0,
    paddingRight: 14,
  },
  marks: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
  },
  bestBadge: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 3,
    backgroundColor: '#fff4e5',
    borderRadius: 4,
    paddingHorizontal: 6,
    paddingVertical: 2,
  },
  bestText: {
    fontFamily: 'Outfit_600SemiBold',
    fontSize: 11,
    color: '#b45309',
  },
  name: {
    marginTop: 8,
    fontFamily: 'Outfit_600SemiBold',
    fontSize: 16,
    lineHeight: 21,
    color: colors.ink[900],
  },
  reorderRow: {
    marginTop: 6,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
  },
  reorderTrack: {
    width: 44,
    height: 7,
    borderRadius: 4,
    backgroundColor: colors.ink[100],
    overflow: 'hidden',
  },
  reorderFill: {
    height: '100%',
    borderRadius: 4,
    backgroundColor: colors.zGreen,
  },
  reorderText: {
    fontFamily: 'Outfit_500Medium',
    fontSize: 13,
    color: colors.neutral[500],
  },
  priceRow: {
    marginTop: 8,
    flexDirection: 'row',
    alignItems: 'baseline',
    gap: 6,
  },
  price: {
    fontFamily: 'Outfit_600SemiBold',
    fontSize: 15,
    color: colors.ink[900],
  },
  original: {
    fontFamily: 'Outfit_500Medium',
    fontSize: 14,
    color: colors.neutral[500],
    textDecorationLine: 'line-through',
  },
  off: {
    marginTop: 2,
    fontFamily: 'Outfit_700Bold',
    fontSize: 14,
    color: colors.zInfo,
  },
  descWrap: {
    marginTop: 8,
  },
  desc: {
    fontFamily: 'Outfit_400Regular',
    fontSize: 14,
    lineHeight: 20,
    color: colors.neutral[500],
  },
  measure: {
    position: 'absolute',
    left: 0,
    right: 0,
    opacity: 0,
  },
  more: {
    fontFamily: 'Outfit_600SemiBold',
    color: colors.ink[700],
  },
  noCoupon: {
    marginTop: 10,
    fontFamily: 'Outfit_600SemiBold',
    fontSize: 12,
    letterSpacing: 0.3,
    color: colors.neutral[400],
  },
  soldOut: {
    marginTop: 8,
    fontFamily: 'Outfit_600SemiBold',
    fontSize: 12,
    color: colors.danger,
  },
  actions: {
    marginTop: 14,
    flexDirection: 'row',
    gap: 12,
  },
  circle: {
    width: 34,
    height: 34,
    borderRadius: 17,
    borderWidth: 1,
    borderColor: colors.ink[100],
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: '#fff',
  },
  circleOn: {
    borderColor: colors.food[200],
    backgroundColor: colors.food[50],
  },
  media: {
    width: PHOTO,
    alignItems: 'center',
  },
  photo: {
    width: PHOTO,
    height: PHOTO,
    borderRadius: 16,
    overflow: 'hidden',
    backgroundColor: colors.ink[100],
  },
  photoImg: {
    width: '100%',
    height: '100%',
  },
  photoShade: {
    ...StyleSheet.absoluteFillObject,
    backgroundColor: 'rgba(255,255,255,0.55)',
  },
  addOnPhoto: {
    marginTop: -24,
    alignItems: 'center',
  },
  addSpacer: {
    height: 4,
  },
  customisable: {
    marginTop: 4,
    fontFamily: 'Outfit_500Medium',
    fontSize: 11,
    color: colors.neutral[400],
    textAlign: 'center',
  },
  mediaBare: {
    width: PHOTO,
    alignItems: 'center',
    paddingTop: 22,
  },
  sep: {
    marginHorizontal: 16,
  },
});
