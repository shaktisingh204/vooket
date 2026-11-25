import { useState } from 'react';
import { ActivityIndicator, Linking, Pressable, Text, TextInput, View } from 'react-native';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Bike, KeyRound, MessageCircle, Phone, RefreshCw, Star, UserCircle2 } from 'lucide-react-native';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { repositories } from '@/shared/repositories';
import { toast } from '@/shared/stores/toastStore';
import { colors, withAlpha } from '@/shared/theme';
import { formatDistance, formatEta, hasLiveLocation } from '@/shared/utils/orderTracking';
import { formatCurrency } from '@/shared/utils/utils';
import type { Order, OrderTracking, OrderTrackingPartner } from '@/shared/types/models';
import { bd, bg, fg, themedStyles } from '@/shared/theme/adapt';

type Tone = 'brand' | 'food' | 'grocery';

export const TIP_PRESETS = [10, 20, 30] as const;

/** Mask the middle of a vehicle registration (`DL01AB1234` -> `DL••••34`). */
function maskVehicle(value: string): string {
  const compact = value.replace(/\s+/g, '');
  if (compact.length <= 4) return value;
  return `${compact.slice(0, 2)}••••${compact.slice(-2)}`;
}

function accentFor(tone: Tone) {
  return tone === 'food' ? colors.food[600] : tone === 'grocery' ? colors.grocery[700] : colors.brand[600];
}

/**
 * Whether a tip can still be added. The backend says so on the order
 * (`tip_allowed`); older payloads fall back to the same rule: a live, unpaid
 * cash-on-delivery order whose cash has not been collected yet.
 */
export function canAddTip(order: Order): boolean {
  if (typeof order.tip_allowed === 'boolean') return order.tip_allowed;
  const closed = ['DELIVERED', 'COMPLETED', 'CANCELLED', 'REJECTED', 'FAILED', 'REFUNDED'];
  return (
    ['food', 'grocery'].includes(order.order_type) &&
    !closed.includes(String(order.status).toUpperCase()) &&
    order.payment_method === 'cash_on_delivery' &&
    order.payment_status !== 'paid' &&
    !order.delivery_payment_collected_at
  );
}

interface DeliveryPartnerTipCardProps {
  order: Order;
  tracking: OrderTracking | null | undefined;
  tone: Tone;
  /** Delivery OTP is fetched only while the partner is at / heading to the door. */
  otpActive: boolean;
  /** In-app help when the partner has no shareable number. */
  onChat: () => void;
}

/**
 * Delivery-partner card on the tracking screen: who is delivering (or that we
 * are still finding someone), how to reach them, the tip chips and the
 * delivery OTP as digit boxes.
 *
 * The partner phone is the contact-safe number the tracking API already
 * exposes for a live order; when it is absent the customer reaches the partner
 * through support instead. Restaurant numbers never appear here.
 */
export function DeliveryPartnerTipCard({ order, tracking, tone, otpActive, onChat }: DeliveryPartnerTipCardProps) {
  const accent = accentFor(tone);
  const partner: OrderTrackingPartner | null =
    tracking?.partner ?? ((order as { delivery_partner?: OrderTrackingPartner | null }).delivery_partner ?? null);
  const preAcceptance = ['PENDING', 'PLACED', 'SCHEDULED'].includes(String(order.status).toUpperCase());

  return (
    <View style={styles.card}>
      {partner ? (
        <PartnerRow partner={partner} tracking={tracking} tone={tone} onChat={onChat} />
      ) : (
        <View style={styles.findingRow}>
          <View style={[styles.findingIcon, { backgroundColor: bg(withAlpha(accent, 0.1)) }]}>
            <Bike size={22} color={fg(accent)} />
          </View>
          <Text style={styles.findingText}>
            {preAcceptance
              ? `We will assign a delivery partner once the ${order.order_type === 'grocery' ? 'store' : 'restaurant'} confirms`
              : 'Finding a delivery partner for you…'}
          </Text>
        </View>
      )}

      <TipSection order={order} tone={tone} />

      {otpActive ? <OtpBoxes orderId={order.id} tone={tone} /> : null}
    </View>
  );
}

function PartnerRow({
  partner,
  tracking,
  tone,
  onChat,
}: {
  partner: OrderTrackingPartner;
  tracking: OrderTracking | null | undefined;
  tone: Tone;
  onChat: () => void;
}) {
  const accent = accentFor(tone);
  const solidText = tone === 'grocery' ? colors.ink[900] : '#fff';
  const solid = tone === 'grocery' ? colors.grocery[500] : accent;
  const phone = partner.phone?.trim() || null;
  const live = hasLiveLocation(tracking);
  const stale = tracking?.tracking?.location_stale === true;
  const distance = formatDistance(tracking?.route?.distance_km ?? null);
  const eta = formatEta(tracking?.eta ?? null);
  const vehicle = partner.vehicle_number
    ? `${partner.vehicle_type ? `${partner.vehicle_type} · ` : ''}${maskVehicle(partner.vehicle_number)}`
    : partner.vehicle_type ?? 'Delivery partner';
  const rating = typeof partner.rating === 'number' && partner.rating > 0 ? partner.rating.toFixed(1) : null;

  return (
    <View style={styles.partnerRow}>
      <View style={[styles.avatar, { backgroundColor: bg(withAlpha(accent, 0.1)) }]}>
        {partner.photo ? <ProductImage src={partner.photo} style={styles.avatarImg} /> : <UserCircle2 size={24} color={fg(accent)} />}
      </View>
      <View style={styles.partnerInfo}>
        <Text style={styles.partnerName} numberOfLines={1}>
          {partner.name}
        </Text>
        <View style={styles.metaRow}>
          <Text style={styles.metaText} numberOfLines={1}>
            {vehicle}
          </Text>
          {rating ? (
            <View style={styles.ratingPill}>
              <Star size={10} color={fg('#fff')} fill="#fff" />
              <Text style={styles.ratingText}>{rating}</Text>
            </View>
          ) : null}
        </View>
        {tracking ? (
          <View style={styles.metaRow}>
            {live && !stale ? (
              <View style={styles.liveBadge}>
                <View style={styles.liveDot} />
                <Text style={styles.liveText}>Live</Text>
              </View>
            ) : (
              <Text style={styles.metaText}>{stale ? 'Location paused' : 'Location updating'}</Text>
            )}
            {distance ? <Text style={styles.metaText}>· {distance} away</Text> : null}
            {eta ? <Text style={styles.metaText}>· {eta}</Text> : null}
          </View>
        ) : null}
      </View>
      {phone ? (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={`Call ${partner.name}`}
          onPress={() => void Linking.openURL(`tel:${phone.replace(/[^+\d]/g, '')}`)}
          hitSlop={8}
          style={[styles.roundBtn, { backgroundColor: bg(solid) }]}
        >
          <Phone size={16} color={fg(solidText)} />
        </Pressable>
      ) : (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="Message support about your delivery"
          onPress={onChat}
          hitSlop={8}
          style={[styles.roundBtn, styles.roundOutline]}
        >
          <MessageCircle size={16} color={fg(colors.ink[800])} />
        </Pressable>
      )}
    </View>
  );
}

function TipSection({ order, tone }: { order: Order; tone: Tone }) {
  const queryClient = useQueryClient();
  const accent = accentFor(tone);
  const currentTip = Math.round(parseFloat(order.tip_amount || '0') || 0);
  const allowed = canAddTip(order);
  const max = order.tip_max_amount ?? 500;
  const [otherOpen, setOtherOpen] = useState(false);
  const [otherValue, setOtherValue] = useState('');

  const tip = useMutation({
    mutationFn: (amount: number) => repositories.orders.setTip(order.id, amount),
    onSuccess: (updated, amount) => {
      // The response is the updated order; the realtime poll picks it up next.
      queryClient.setQueryData(['order', order.id], (prev: Order | undefined) => (prev ? { ...prev, ...updated } : updated));
      setOtherOpen(false);
      setOtherValue('');
      toast(amount > 0 ? `Thanks! ${formatCurrency(amount)} tip added for your delivery partner` : 'Tip removed', 'success');
    },
    onError: (err) => toast(err instanceof Error && err.message ? err.message : 'Could not update the tip', 'error'),
  });

  if (!allowed) {
    if (currentTip <= 0) return null;
    return (
      <View style={styles.tipThanks}>
        <Text style={styles.tipThanksText}>You tipped {formatCurrency(currentTip)} · 100% goes to your delivery partner</Text>
      </View>
    );
  }

  const presetSelected = (TIP_PRESETS as readonly number[]).includes(currentTip);
  const otherSelected = currentTip > 0 && !presetSelected;

  const submitOther = () => {
    const amount = Math.round(Number(otherValue));
    if (!Number.isFinite(amount) || amount <= 0) {
      toast('Enter a tip amount', 'error');
      return;
    }
    if (amount > max) {
      toast(`Tip can be up to ${formatCurrency(max)}`, 'error');
      return;
    }
    tip.mutate(amount);
  };

  return (
    <View style={styles.tipWrap}>
      <Text style={styles.tipLead}>
        Make their day by leaving a tip. 100% of the amount will go to them after delivery.
        {order.payment_method === 'cash_on_delivery' ? ' It is added to your cash total.' : ''}
      </Text>
      <View style={styles.tipRow}>
        {TIP_PRESETS.map((amount) => {
          const selected = currentTip === amount;
          return (
            <Pressable
              key={amount}
              accessibilityRole="button"
              accessibilityState={{ selected, disabled: tip.isPending }}
              accessibilityLabel={selected ? `Remove ₹${amount} tip` : `Tip ₹${amount}`}
              disabled={tip.isPending}
              onPress={() => tip.mutate(selected ? 0 : amount)}
              style={[styles.tipChip, selected && { borderColor: bd(accent), backgroundColor: bg(withAlpha(accent, 0.08)) }]}
            >
              <Text style={[styles.tipChipText, selected && { color: fg(accent) }]}>₹{amount}</Text>
            </Pressable>
          );
        })}
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="Other tip amount"
          disabled={tip.isPending}
          onPress={() => setOtherOpen((v) => !v)}
          style={[styles.tipChip, (otherOpen || otherSelected) && { borderColor: bd(accent), backgroundColor: bg(withAlpha(accent, 0.08)) }]}
        >
          <Text style={[styles.tipChipText, (otherOpen || otherSelected) && { color: fg(accent) }]}>
            {otherSelected ? `₹${currentTip}` : 'Other'}
          </Text>
        </Pressable>
      </View>
      {otherOpen ? (
        <View style={styles.otherRow}>
          <Text style={styles.rupee}>₹</Text>
          <TextInput
            value={otherValue}
            onChangeText={(v) => setOtherValue(v.replace(/[^\d]/g, ''))}
            placeholder="Enter amount"
            placeholderTextColor={fg(colors.neutral[400])}
            keyboardType="number-pad"
            maxLength={4}
            style={styles.otherInput}
            accessibilityLabel="Tip amount"
          />
          <Pressable
            accessibilityRole="button"
            onPress={submitOther}
            disabled={tip.isPending}
            style={[styles.otherBtn, { backgroundColor: bg(tone === 'grocery' ? colors.grocery[500] : accent) }, tip.isPending && { opacity: 0.6 }]}
          >
            <Text style={[styles.otherBtnText, tone === 'grocery' && { color: fg(colors.ink[900]) }]}>Add tip</Text>
          </Pressable>
        </View>
      ) : null}
      {tip.isPending ? <ActivityIndicator size="small" color={fg(accent)} /> : null}
    </View>
  );
}

function OtpBoxes({ orderId, tone }: { orderId: number; tone: Tone }) {
  const accent = accentFor(tone);
  const { data, isPending, isError, error, refetch, isFetching } = useQuery({
    queryKey: ['order', orderId, 'delivery-otp'],
    queryFn: () => repositories.orders.getDeliveryOtp(orderId),
    retry: false,
    refetchInterval: 15_000,
  });

  if (isError && error instanceof Error) {
    const waiting = error.message.includes('Ask your delivery partner');
    return (
      <View style={styles.otpWrap}>
        <View style={styles.otpNoticeHead}>
          <KeyRound size={16} color={fg(waiting ? colors.neutral[500] : '#b45309')} />
          <Text style={[styles.otpNoticeTitle, { color: fg(waiting ? colors.neutral[500] : '#b45309') }]}>
            {waiting ? 'Delivery OTP not ready yet' : 'Delivery code unavailable'}
          </Text>
        </View>
        <Text style={styles.otpHint}>{waiting ? 'Your delivery partner will request your code when they arrive.' : error.message}</Text>
        {!waiting ? (
          <Pressable style={styles.otpRetry} onPress={() => void refetch()} disabled={isFetching}>
            <RefreshCw size={14} color={fg(colors.neutral[500])} />
            <Text style={styles.otpRetryText}>Try again</Text>
          </Pressable>
        ) : null}
      </View>
    );
  }

  if (isPending || !data) {
    return (
      <View style={styles.otpWrap}>
        <View style={styles.otpSkeleton} />
      </View>
    );
  }

  const expiresAt = new Date(data.expires_at);
  const expired = !Number.isNaN(expiresAt.getTime()) && expiresAt.getTime() <= Date.now();
  const digits = String(data.otp).split('');

  return (
    <View style={styles.otpWrap}>
      <View style={styles.otpRow}>
        <Text style={styles.otpLabel}>Delivery OTP</Text>
        <View style={styles.digits} accessible accessibilityLabel={`Delivery OTP ${data.otp}`}>
          {digits.map((d, i) => (
            <View key={i} style={styles.digitBox}>
              <Text style={[styles.digit, { color: fg(expired ? colors.neutral[400] : colors.ink[900]) }]}>{d}</Text>
            </View>
          ))}
        </View>
      </View>
      <Text style={[styles.otpHint, expired && { color: fg(accent) }]}>
        {expired
          ? 'This code has expired — ask your partner to request a new one.'
          : 'Share this code with your delivery partner only at your door.'}
      </Text>
    </View>
  );
}

const styles = themedStyles({
  card: {
    backgroundColor: '#fff',
    borderRadius: 20,
    borderWidth: 1,
    borderColor: colors.neutral[100],
    padding: 16,
    gap: 14,
  },
  findingRow: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  findingIcon: { width: 48, height: 48, borderRadius: 24, alignItems: 'center', justifyContent: 'center' },
  findingText: { flex: 1, fontFamily: 'Outfit_700Bold', fontSize: 15, color: colors.ink[900] },
  partnerRow: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  avatar: { width: 48, height: 48, borderRadius: 24, alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
  avatarImg: { width: 48, height: 48, borderRadius: 24 },
  partnerInfo: { flex: 1, minWidth: 0, gap: 2 },
  partnerName: { fontFamily: 'Outfit_800ExtraBold', fontSize: 15, color: colors.ink[900] },
  metaRow: { flexDirection: 'row', alignItems: 'center', flexWrap: 'wrap', gap: 6 },
  metaText: { fontFamily: 'Outfit_500Medium', fontSize: 12, color: colors.neutral[500] },
  ratingPill: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 3,
    borderRadius: 6,
    backgroundColor: colors.zGreen,
    paddingHorizontal: 5,
    paddingVertical: 1,
  },
  ratingText: { fontFamily: 'Outfit_700Bold', fontSize: 11, color: '#fff' },
  liveBadge: { flexDirection: 'row', alignItems: 'center', gap: 4 },
  liveDot: { width: 7, height: 7, borderRadius: 4, backgroundColor: colors.success },
  liveText: { fontFamily: 'Outfit_800ExtraBold', fontSize: 12, color: colors.success },
  roundBtn: { width: 42, height: 42, borderRadius: 21, alignItems: 'center', justifyContent: 'center' },
  roundOutline: { borderWidth: 1, borderColor: colors.neutral[200], backgroundColor: '#fff' },
  tipWrap: { gap: 10 },
  tipLead: { fontFamily: 'Outfit_400Regular', fontSize: 13, lineHeight: 19, color: colors.neutral[500] },
  tipRow: { flexDirection: 'row', gap: 8 },
  tipChip: {
    flex: 1,
    height: 42,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: '#fff',
  },
  tipChipText: { fontFamily: 'Outfit_700Bold', fontSize: 14, color: colors.ink[900] },
  otherRow: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  rupee: { fontFamily: 'Outfit_700Bold', fontSize: 16, color: colors.ink[900] },
  otherInput: {
    flex: 1,
    height: 42,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    paddingHorizontal: 12,
    fontFamily: 'Outfit_600SemiBold',
    fontSize: 15,
    color: colors.ink[900],
  },
  otherBtn: { height: 42, borderRadius: 12, paddingHorizontal: 16, alignItems: 'center', justifyContent: 'center' },
  otherBtnText: { fontFamily: 'Outfit_800ExtraBold', fontSize: 14, color: '#fff' },
  tipThanks: { borderRadius: 12, backgroundColor: colors.zGreenSoft, paddingHorizontal: 12, paddingVertical: 10 },
  tipThanksText: { fontFamily: 'Outfit_600SemiBold', fontSize: 13, color: colors.zGreen },
  otpWrap: {
    borderRadius: 16,
    backgroundColor: colors.ink[50],
    padding: 14,
    gap: 8,
  },
  otpRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 10 },
  otpLabel: { fontFamily: 'Outfit_500Medium', fontSize: 14, color: colors.neutral[500] },
  digits: { flexDirection: 'row', gap: 6 },
  digitBox: {
    width: 34,
    height: 42,
    borderRadius: 10,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    backgroundColor: '#fff',
    alignItems: 'center',
    justifyContent: 'center',
  },
  digit: { fontFamily: 'Outfit_700Bold', fontSize: 20 },
  otpHint: { fontFamily: 'Outfit_400Regular', fontSize: 12, color: colors.neutral[500] },
  otpNoticeHead: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  otpNoticeTitle: { fontFamily: 'Outfit_700Bold', fontSize: 14 },
  otpRetry: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    alignSelf: 'flex-start',
    borderRadius: 999,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    paddingHorizontal: 12,
    paddingVertical: 7,
  },
  otpRetryText: { fontFamily: 'Outfit_700Bold', fontSize: 12, color: colors.neutral[500] },
  otpSkeleton: { height: 42, borderRadius: 10, backgroundColor: colors.neutral[100] },
});
