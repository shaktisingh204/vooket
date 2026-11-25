/**
 * Bottom sheets of the restaurant page: restaurant info, the delivery-slot
 * picker ("Schedule for later"), the menu filters, the section index opened
 * by the floating Menu button and the overflow menu.
 */
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { Pressable, ScrollView, Text, View } from 'react-native';
import { CalendarClock, Clock, Copy, FileText, Info, Link, MapPin, MessageCircle, Phone, Share2, Star, Tag } from 'lucide-react-native';
import { BottomSheet } from '@/shared/components/ui/BottomSheet';
import { formatWallClock } from '@/shared/utils/deliveryEta';
import { copyToClipboard, restaurantShareUrl, shareOnWhatsApp, shareViaSystem } from '@/shared/utils/shareLinks';
import { toast } from '@/shared/stores/toastStore';
import { colors } from '@/modules/food/styles/theme';
import { ChilliIcon, NonVegIcon, VegIcon } from './glyphs';
import {
  EMPTY_FILTERS,
  offerCardText,
  restaurantFssai,
  type DetailRestaurant,
  type MenuFilters,
  type MenuSort,
  type RestaurantOfferInfo,
  type ScheduleSlot,
} from './model';
import { fg, themedStyles } from '@/shared/theme/adapt';

/* ------------------------------------------------------------------ */
/* Restaurant info                                                     */
/* ------------------------------------------------------------------ */

export function RestaurantInfoSheet({ restaurant: r, visible, onClose }: { restaurant: DetailRestaurant; visible: boolean; onClose: () => void }) {
  const opens = formatWallClock(r.opens_at);
  const closes = formatWallClock(r.closes_at);
  const hours = opens && closes ? `${opens} - ${closes}` : null;
  const fssai = restaurantFssai(r);
  return (
    <BottomSheet visible={visible} onClose={onClose} title={r.name} subtitle={r.cuisine_type ?? undefined} scrollable>
      {r.description ? <Text style={s.infoBody}>{r.description}</Text> : null}
      {r.address ? (
        <View style={s.infoRow}>
          <MapPin size={18} color={fg(colors.neutral[500])} />
          <View style={s.infoText}>
            <Text style={s.infoLabel}>Address</Text>
            <Text style={s.infoValue}>{r.address}</Text>
          </View>
        </View>
      ) : null}
      {hours ? (
        <View style={s.infoRow}>
          <Clock size={18} color={fg(colors.neutral[500])} />
          <View style={s.infoText}>
            <Text style={s.infoLabel}>Opening hours</Text>
            <Text style={s.infoValue}>{hours}</Text>
            {r.opens_at_label && r.is_open_now === false ? <Text style={s.infoHint}>{r.opens_at_label}</Text> : null}
          </View>
        </View>
      ) : null}
      {/* The API only ever sends a masked number (+9180xxxxxx78): customers
          cannot call the restaurant directly, so this is display-only. */}
      {r.phone ? (
        <View style={s.infoRow}>
          <Phone size={18} color={fg(colors.neutral[500])} />
          <View style={s.infoText}>
            <Text style={s.infoLabel}>Phone</Text>
            <Text style={s.infoValue} selectable={false} testID="restaurant-phone">{r.phone}</Text>
            <Text style={s.infoHint}>Hidden for privacy. For help with an order, use Help and support.</Text>
          </View>
        </View>
      ) : null}
      {fssai ? (
        <View style={s.infoRow}>
          <FileText size={18} color={fg(colors.neutral[500])} />
          <View style={s.infoText}>
            <Text style={s.infoLabel}>FSSAI licence</Text>
            <Text style={s.infoValue}>Lic. No. {fssai}</Text>
          </View>
        </View>
      ) : null}
    </BottomSheet>
  );
}

/* ------------------------------------------------------------------ */
/* Offers                                                              */
/* ------------------------------------------------------------------ */

/**
 * "Offers (n)": every coupon usable at this restaurant, each with its code
 * and a Copy code button. Codes are applied in the cart.
 */
export function OffersSheet({ visible, onClose, offers }: { visible: boolean; onClose: () => void; offers: RestaurantOfferInfo[] }) {
  const copy = (code: string) => {
    if (copyToClipboard(code)) toast(`Code ${code} copied`, 'success');
    else toast('Could not copy the code', 'error');
  };
  return (
    <BottomSheet
      visible={visible}
      onClose={onClose}
      title={`Offers (${offers.length})`}
      scrollable
      footer={<Text style={s.offerFoot}>{'Apply a code in your cart under "Apply a coupon".'}</Text>}
    >
      {offers.map((o, i) => {
        const text = offerCardText(o);
        return (
          <View key={`${o.code ?? o.title}-${i}`} style={s.offerCard} testID="offer-card">
            <View style={s.offerTop}>
              <View style={s.offerIcon}>
                <Tag size={18} color={fg(colors.food[600])} />
              </View>
              <View style={s.infoText}>
                <Text style={s.offerHeadline}>{text.headline}</Text>
                {text.subtitle ? <Text style={s.offerSubtitle}>{text.subtitle}</Text> : null}
                {text.terms ? <Text style={s.offerTerms}>{text.terms}</Text> : null}
              </View>
            </View>
            {o.code ? (
              <View style={s.offerBottom}>
                <View style={s.codeChip}>
                  <Text style={s.codeChipText} selectable>
                    {o.code}
                  </Text>
                </View>
                <Pressable onPress={() => copy(o.code as string)} style={s.copyBtn} accessibilityRole="button" accessibilityLabel={`Copy code ${o.code}`}>
                  <Copy size={15} color={fg('#fff')} />
                  <Text style={s.copyBtnText}>Copy code</Text>
                </Pressable>
              </View>
            ) : null}
          </View>
        );
      })}
    </BottomSheet>
  );
}

/* ------------------------------------------------------------------ */
/* Invite friends (share)                                              */
/* ------------------------------------------------------------------ */

export function InviteSheet({ restaurant: r, visible, onClose }: { restaurant: DetailRestaurant; visible: boolean; onClose: () => void }) {
  const url = restaurantShareUrl(r.id);
  const message = `Check out ${r.name} on Vooket: ${url}`;

  const whatsapp = async () => {
    onClose();
    if (!(await shareOnWhatsApp(message))) toast('WhatsApp is not available on this device', 'error');
  };
  const copyLink = () => {
    if (copyToClipboard(url)) toast('Link copied', 'success');
    else toast('Could not copy the link', 'error');
  };
  const more = () => {
    onClose();
    void shareViaSystem(message, url);
  };

  return (
    <BottomSheet visible={visible} onClose={onClose} title="Invite friends">
      <View style={s.linkBox}>
        <Text style={s.linkName} numberOfLines={1}>
          {r.name}
        </Text>
        <Text style={s.linkUrl} numberOfLines={1} selectable>
          {url}
        </Text>
      </View>
      <Pressable onPress={() => void whatsapp()} style={s.shareRow} accessibilityRole="button" accessibilityLabel="Share on WhatsApp">
        <View style={s.shareIcon}>
          <MessageCircle size={20} color={fg('#25a244')} />
        </View>
        <View style={s.infoText}>
          <Text style={s.shareTitle}>WhatsApp</Text>
          <Text style={s.shareHint}>Send to a friend or a group</Text>
        </View>
      </Pressable>
      <Pressable onPress={copyLink} style={s.shareRow} accessibilityRole="button" accessibilityLabel="Copy link">
        <View style={s.shareIcon}>
          <Link size={19} color={fg(colors.ink[800])} />
        </View>
        <View style={s.infoText}>
          <Text style={s.shareTitle}>Copy link</Text>
          <Text style={s.shareHint}>Paste it anywhere</Text>
        </View>
      </Pressable>
      <Pressable onPress={more} style={s.shareRow} accessibilityRole="button" accessibilityLabel="More sharing options">
        <View style={s.shareIcon}>
          <Share2 size={19} color={fg(colors.ink[800])} />
        </View>
        <View style={s.infoText}>
          <Text style={s.shareTitle}>More options</Text>
          <Text style={s.shareHint}>Share with any other app</Text>
        </View>
      </Pressable>
    </BottomSheet>
  );
}

/* ------------------------------------------------------------------ */
/* Schedule for later                                                  */
/* ------------------------------------------------------------------ */

export function ScheduleSheet({
  visible,
  onClose,
  slots,
  selected,
  canDeliverNow,
  onConfirm,
  onClear,
}: {
  visible: boolean;
  onClose: () => void;
  slots: ScheduleSlot[];
  selected: string | null;
  canDeliverNow: boolean;
  onConfirm: (slot: ScheduleSlot) => void;
  onClear: () => void;
}) {
  const days = useMemo(() => {
    const out: { key: string; label: string; slots: ScheduleSlot[] }[] = [];
    for (const slot of slots) {
      const day = out.find((d) => d.key === slot.dayKey);
      if (day) day.slots.push(slot);
      else out.push({ key: slot.dayKey, label: slot.dayLabel, slots: [slot] });
    }
    return out;
  }, [slots]);

  const [day, setDay] = useState<string | null>(null);
  const [choice, setChoice] = useState<string | null>(selected);
  useEffect(() => {
    if (!visible) return;
    setChoice(selected);
    const selectedDay = slots.find((sl) => sl.value === selected)?.dayKey;
    setDay(selectedDay ?? days[0]?.key ?? null);
  }, [visible, selected, slots, days]);

  const current = days.find((d) => d.key === day) ?? days[0];
  const chosen = slots.find((sl) => sl.value === choice) ?? null;

  return (
    <BottomSheet
      visible={visible}
      onClose={onClose}
      title="Schedule your order"
      subtitle="Pick a delivery slot. You can cancel for free until the restaurant starts preparing it."
      footer={
        slots.length > 0 ? (
          <View style={s.footerRow}>
            {(selected || canDeliverNow) && (
              <Pressable onPress={onClear} style={s.footerGhost} accessibilityRole="button">
                <Text style={s.footerGhostText}>{canDeliverNow ? 'Deliver now' : 'Clear'}</Text>
              </Pressable>
            )}
            <Pressable
              onPress={() => chosen && onConfirm(chosen)}
              disabled={!chosen}
              style={[s.footerPrimary, !chosen && { opacity: 0.45 }]}
              accessibilityRole="button"
              accessibilityState={{ disabled: !chosen }}
            >
              <Text style={s.footerPrimaryText}>{chosen ? `Schedule for ${chosen.label}` : 'Choose a slot'}</Text>
            </Pressable>
          </View>
        ) : undefined
      }
    >
      {slots.length === 0 ? (
        <View style={s.emptySlots}>
          <CalendarClock size={28} color={fg(colors.neutral[400])} />
          <Text style={s.emptySlotsText}>No delivery slots are open in the next 2 days.</Text>
        </View>
      ) : (
        <>
          <View style={s.dayTabs}>
            {days.map((d) => {
              const on = d.key === current?.key;
              return (
                <Pressable key={d.key} onPress={() => setDay(d.key)} style={[s.dayTab, on && s.dayTabOn]} accessibilityRole="tab" accessibilityState={{ selected: on }}>
                  <Text style={[s.dayTabText, on && s.dayTabTextOn]}>{d.label}</Text>
                </Pressable>
              );
            })}
          </View>
          <ScrollView style={s.slotList} showsVerticalScrollIndicator={false}>
            {current?.slots.map((slot) => {
              const on = slot.value === choice;
              return (
                <Pressable key={slot.value} onPress={() => setChoice(slot.value)} style={s.slotRow} accessibilityRole="radio" accessibilityState={{ checked: on }} accessibilityLabel={`${slot.dayLabel} ${slot.timeLabel}`}>
                  <Text style={[s.slotText, on && s.slotTextOn]}>{slot.timeLabel}</Text>
                  <View style={[s.radio, on && s.radioOn]}>{on && <View style={s.radioDot} />}</View>
                </Pressable>
              );
            })}
          </ScrollView>
        </>
      )}
    </BottomSheet>
  );
}

/* ------------------------------------------------------------------ */
/* Filters                                                             */
/* ------------------------------------------------------------------ */

const SORTS: { key: MenuSort; label: string }[] = [
  { key: 'relevance', label: 'Relevance' },
  { key: 'price_asc', label: 'Price: low to high' },
  { key: 'price_desc', label: 'Price: high to low' },
];

export function FiltersSheet({
  visible,
  onClose,
  value,
  onApply,
  available,
  pureVeg = false,
}: {
  visible: boolean;
  onClose: () => void;
  value: MenuFilters;
  onApply: (f: MenuFilters) => void;
  available: { reordered: boolean; spicy: boolean; bestseller: boolean; discounted: boolean };
  /** A pure-veg kitchen has nothing to filter out: only the Veg option shows. */
  pureVeg?: boolean;
}) {
  const [draft, setDraft] = useState<MenuFilters>(value);
  useEffect(() => {
    if (visible) setDraft(value);
  }, [visible, value]);

  const toggle = (key: keyof Omit<MenuFilters, 'sort'>) => setDraft((d) => ({ ...d, [key]: !d[key] }));

  const Check = ({ label, on, onPress, icon }: { label: string; on: boolean; onPress: () => void; icon?: ReactNode }) => (
    <Pressable onPress={onPress} style={s.optRow} accessibilityRole="checkbox" accessibilityState={{ checked: on }} accessibilityLabel={label}>
      <View style={s.optLabel}>
        {icon}
        <Text style={s.optText}>{label}</Text>
      </View>
      <View style={[s.box, on && s.boxOn]}>{on && <Text style={s.boxTick}>✓</Text>}</View>
    </Pressable>
  );

  return (
    <BottomSheet
      visible={visible}
      onClose={onClose}
      title="Filters and sorting"
      scrollable
      footer={
        <View style={s.footerRow}>
          <Pressable onPress={() => setDraft(EMPTY_FILTERS)} style={s.footerGhost} accessibilityRole="button">
            <Text style={s.footerGhostText}>Clear all</Text>
          </Pressable>
          <Pressable onPress={() => onApply(draft)} style={s.footerPrimary} accessibilityRole="button">
            <Text style={s.footerPrimaryText}>Apply</Text>
          </Pressable>
        </View>
      }
    >
      <Text style={s.groupTitle}>Sort by</Text>
      {SORTS.map((o) => {
        const on = draft.sort === o.key;
        return (
          <Pressable key={o.key} onPress={() => setDraft((d) => ({ ...d, sort: o.key }))} style={s.optRow} accessibilityRole="radio" accessibilityState={{ checked: on }}>
            <Text style={s.optText}>{o.label}</Text>
            <View style={[s.radio, on && s.radioOn]}>{on && <View style={s.radioDot} />}</View>
          </Pressable>
        );
      })}
      <Text style={s.groupTitle}>Veg preference</Text>
      <Check label="Veg" on={draft.veg} onPress={() => toggle('veg')} icon={<VegIcon size={16} />} />
      {!pureVeg && <Check label="Non-veg" on={draft.nonveg} onPress={() => toggle('nonveg')} icon={<NonVegIcon size={16} />} />}
      {(available.reordered || available.spicy || available.bestseller || available.discounted) && <Text style={s.groupTitle}>Top picks</Text>}
      {available.reordered && <Check label="Highly reordered" on={draft.reordered} onPress={() => toggle('reordered')} />}
      {available.spicy && <Check label="Spicy" on={draft.spicy} onPress={() => toggle('spicy')} icon={<ChilliIcon size={16} />} />}
      {available.bestseller && <Check label="Bestseller" on={draft.bestseller} onPress={() => toggle('bestseller')} icon={<Star size={14} color={fg('#b45309')} fill="#f59e0b" strokeWidth={0} />} />}
      {available.discounted && <Check label="Items on offer" on={draft.discounted} onPress={() => toggle('discounted')} />}
    </BottomSheet>
  );
}

/* ------------------------------------------------------------------ */
/* Menu index                                                          */
/* ------------------------------------------------------------------ */

export function MenuIndexSheet({
  visible,
  onClose,
  sections,
  onPick,
}: {
  visible: boolean;
  onClose: () => void;
  sections: { key: string; title: string; count: number }[];
  onPick: (key: string) => void;
}) {
  return (
    <BottomSheet visible={visible} onClose={onClose} title="Menu" scrollable maxHeight="70%">
      {sections.map((sec) => (
        <Pressable key={sec.key} onPress={() => onPick(sec.key)} style={s.indexRow} accessibilityRole="button" accessibilityLabel={`${sec.title}, ${sec.count} items`}>
          <Text style={s.indexTitle} numberOfLines={1}>
            {sec.title}
          </Text>
          <Text style={s.indexCount}>{sec.count}</Text>
        </Pressable>
      ))}
    </BottomSheet>
  );
}

/* ------------------------------------------------------------------ */
/* Overflow menu                                                       */
/* ------------------------------------------------------------------ */

export function MoreSheet({
  visible,
  onClose,
  onInfo,
  onShare,
  onReviews,
}: {
  visible: boolean;
  onClose: () => void;
  onInfo: () => void;
  onShare: () => void;
  onReviews: () => void;
}) {
  const items = [
    { label: 'Restaurant info', icon: <Info size={18} color={fg(colors.ink[800])} />, onPress: onInfo },
    { label: 'Ratings and reviews', icon: <Star size={18} color={fg(colors.ink[800])} />, onPress: onReviews },
    { label: 'Share restaurant', icon: <Share2 size={18} color={fg(colors.ink[800])} />, onPress: onShare },
  ];
  return (
    <BottomSheet visible={visible} onClose={onClose} showClose={false}>
      {items.map((it) => (
        <Pressable key={it.label} onPress={it.onPress} style={s.moreRow} accessibilityRole="button">
          {it.icon}
          <Text style={s.moreText}>{it.label}</Text>
        </Pressable>
      ))}
    </BottomSheet>
  );
}

const s = themedStyles({
  infoBody: { fontFamily: 'Outfit_400Regular', fontSize: 14, lineHeight: 20, color: colors.neutral[500], marginBottom: 8 },
  infoRow: { flexDirection: 'row', gap: 12, paddingVertical: 12, borderBottomWidth: 1, borderBottomColor: colors.ink[50] },
  infoText: { flex: 1 },
  infoLabel: { fontFamily: 'Outfit_500Medium', fontSize: 12, color: colors.neutral[500] },
  infoValue: { marginTop: 2, fontFamily: 'Outfit_600SemiBold', fontSize: 14, color: colors.ink[900] },
  infoHint: { marginTop: 2, fontFamily: 'Outfit_500Medium', fontSize: 13, color: colors.food[600] },

  footerRow: { flexDirection: 'row', gap: 12, alignItems: 'center' },
  footerGhost: { paddingHorizontal: 16, height: 50, alignItems: 'center', justifyContent: 'center' },
  footerGhostText: { fontFamily: 'Outfit_700Bold', fontSize: 15, color: colors.food[600] },
  footerPrimary: { flex: 1, height: 50, borderRadius: 14, backgroundColor: colors.food[600], alignItems: 'center', justifyContent: 'center', paddingHorizontal: 12 },
  footerPrimaryText: { fontFamily: 'Outfit_700Bold', fontSize: 15, color: '#fff' },

  emptySlots: { alignItems: 'center', gap: 10, paddingVertical: 28 },
  emptySlotsText: { fontFamily: 'Outfit_500Medium', fontSize: 14, color: colors.neutral[500], textAlign: 'center' },
  dayTabs: { flexDirection: 'row', gap: 10, marginBottom: 8 },
  dayTab: { paddingHorizontal: 16, height: 38, borderRadius: 12, borderWidth: 1, borderColor: colors.ink[100], alignItems: 'center', justifyContent: 'center' },
  dayTabOn: { borderColor: colors.food[600], backgroundColor: colors.food[50] },
  dayTabText: { fontFamily: 'Outfit_600SemiBold', fontSize: 14, color: colors.ink[700] },
  dayTabTextOn: { color: colors.food[700] },
  slotList: { maxHeight: 320 },
  slotRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingVertical: 14, borderBottomWidth: 1, borderBottomColor: colors.ink[50] },
  slotText: { fontFamily: 'Outfit_500Medium', fontSize: 15, color: colors.ink[800] },
  slotTextOn: { fontFamily: 'Outfit_700Bold', color: colors.ink[900] },
  radio: { width: 20, height: 20, borderRadius: 10, borderWidth: 1.6, borderColor: colors.neutral[300], alignItems: 'center', justifyContent: 'center' },
  radioOn: { borderColor: colors.food[600] },
  radioDot: { width: 10, height: 10, borderRadius: 5, backgroundColor: colors.food[600] },

  groupTitle: { marginTop: 14, marginBottom: 2, fontFamily: 'Outfit_700Bold', fontSize: 13, letterSpacing: 0.4, textTransform: 'uppercase', color: colors.neutral[500] },
  optRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingVertical: 12 },
  optLabel: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  optText: { fontFamily: 'Outfit_500Medium', fontSize: 15, color: colors.ink[900] },
  box: { width: 20, height: 20, borderRadius: 5, borderWidth: 1.6, borderColor: colors.neutral[300], alignItems: 'center', justifyContent: 'center' },
  boxOn: { borderColor: colors.food[600], backgroundColor: colors.food[600] },
  boxTick: { color: '#fff', fontSize: 12, fontWeight: '800', lineHeight: 14 },

  indexRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingVertical: 13, gap: 12 },
  indexTitle: { flex: 1, fontFamily: 'Outfit_600SemiBold', fontSize: 16, color: colors.ink[900] },
  indexCount: { fontFamily: 'Outfit_600SemiBold', fontSize: 15, color: colors.neutral[500] },

  offerCard: {
    marginBottom: 12,
    borderRadius: 16,
    borderWidth: 1,
    borderStyle: 'dashed',
    borderColor: colors.food[200],
    backgroundColor: colors.food[50],
    overflow: 'hidden',
  },
  offerTop: { flexDirection: 'row', gap: 12, padding: 14 },
  offerIcon: { width: 34, height: 34, borderRadius: 10, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center' },
  offerHeadline: { fontFamily: 'Outfit_700Bold', fontSize: 16, color: colors.ink[900] },
  offerSubtitle: { marginTop: 2, fontFamily: 'Outfit_500Medium', fontSize: 13, color: colors.neutral[700] },
  offerTerms: { marginTop: 4, fontFamily: 'Outfit_400Regular', fontSize: 12.5, color: colors.neutral[500] },
  offerBottom: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    paddingHorizontal: 14,
    paddingVertical: 12,
    borderTopWidth: 1,
    borderTopColor: colors.food[100],
  },
  codeChip: { paddingHorizontal: 12, paddingVertical: 6, borderRadius: 8, borderWidth: 1, borderColor: colors.ink[100], backgroundColor: '#fff' },
  codeChipText: { fontFamily: 'Outfit_700Bold', fontSize: 14, letterSpacing: 0.4, color: colors.ink[900] },
  copyBtn: { flexDirection: 'row', alignItems: 'center', gap: 6, paddingHorizontal: 16, height: 40, borderRadius: 10, backgroundColor: colors.food[600] },
  copyBtnText: { fontFamily: 'Outfit_700Bold', fontSize: 14, color: '#fff' },
  offerFoot: { textAlign: 'center', fontFamily: 'Outfit_500Medium', fontSize: 13, color: colors.neutral[500] },

  linkBox: { padding: 14, borderRadius: 14, backgroundColor: colors.ink[50], marginBottom: 6 },
  linkName: { fontFamily: 'Outfit_700Bold', fontSize: 15, color: colors.ink[900] },
  linkUrl: { marginTop: 2, fontFamily: 'Outfit_400Regular', fontSize: 13, color: colors.neutral[500] },
  shareRow: { flexDirection: 'row', alignItems: 'center', gap: 14, paddingVertical: 12 },
  shareIcon: { width: 44, height: 44, borderRadius: 12, backgroundColor: colors.ink[50], alignItems: 'center', justifyContent: 'center' },
  shareTitle: { fontFamily: 'Outfit_600SemiBold', fontSize: 16, color: colors.ink[900] },
  shareHint: { marginTop: 1, fontFamily: 'Outfit_400Regular', fontSize: 13, color: colors.neutral[500] },

  moreRow: { flexDirection: 'row', alignItems: 'center', gap: 14, paddingVertical: 15 },
  moreText: { fontFamily: 'Outfit_600SemiBold', fontSize: 16, color: colors.ink[900] },
});
