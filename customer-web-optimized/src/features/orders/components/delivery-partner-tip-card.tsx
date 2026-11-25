import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Bike, KeyRound, Loader2, MessageCircle, Phone, RefreshCw, Star, UserCircle2 } from 'lucide-react';
import { repositories } from '@/shared/repositories';
import { Card } from '@/shared/components/ui/card';
import { toast } from '@/shared/components/ui/toast';
import { formatDistance, formatEta, hasLiveLocation } from '@/shared/utils/orderTracking';
import { cn, formatCurrency } from '@/shared/utils/utils';
import type { Order, OrderTracking, OrderTrackingPartner } from '@/shared/types/models';

type Tone = 'brand' | 'food' | 'grocery';

export const TIP_PRESETS = [10, 20, 30] as const;

function maskVehicle(value: string): string {
  const compact = value.replace(/\s+/g, '');
  if (compact.length <= 4) return value;
  return `${compact.slice(0, 2)}••••${compact.slice(-2)}`;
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

const toneText = (tone: Tone) => (tone === 'food' ? 'text-food-600' : tone === 'grocery' ? 'text-grocery-700' : 'text-brand-600');
const toneSoft = (tone: Tone) => (tone === 'food' ? 'bg-food-50' : tone === 'grocery' ? 'bg-grocery-100' : 'bg-brand-50');
const toneSelected = (tone: Tone) =>
  tone === 'food'
    ? 'border-food-600 bg-food-50 text-food-700'
    : tone === 'grocery'
      ? 'border-grocery-600 bg-grocery-100 text-grocery-800'
      : 'border-brand-600 bg-brand-50 text-brand-700';

interface DeliveryPartnerTipCardProps {
  order: Order;
  tracking: OrderTracking | null | undefined;
  tone: Tone;
  /** Delivery OTP is fetched only while the partner is heading to / at the door. */
  otpActive: boolean;
  /** In-app help when the partner has no shareable number. */
  onChat: () => void;
}

/**
 * Delivery-partner card on the tracking page: who is delivering (or that we
 * are still finding someone), how to reach them, the tip chips and the
 * delivery OTP as digit boxes. Restaurant numbers never appear here.
 */
export function DeliveryPartnerTipCard({ order, tracking, tone, otpActive, onChat }: DeliveryPartnerTipCardProps) {
  const partner: OrderTrackingPartner | null =
    tracking?.partner ?? ((order as { delivery_partner?: OrderTrackingPartner | null }).delivery_partner ?? null);
  const preAcceptance = ['PENDING', 'PLACED', 'SCHEDULED'].includes(String(order.status).toUpperCase());

  return (
    <Card className="space-y-4 p-4">
      {partner ? (
        <PartnerRow partner={partner} tracking={tracking} tone={tone} onChat={onChat} />
      ) : (
        <div className="flex items-center gap-3">
          <span className={cn('flex h-12 w-12 shrink-0 items-center justify-center rounded-full', toneSoft(tone), toneText(tone))}>
            <Bike className="h-6 w-6" />
          </span>
          <p className="text-[15px] font-bold text-neutral-900">
            {preAcceptance
              ? `We will assign a delivery partner once the ${order.order_type === 'grocery' ? 'store' : 'restaurant'} confirms`
              : 'Finding a delivery partner for you…'}
          </p>
        </div>
      )}

      <TipSection order={order} tone={tone} />

      {otpActive ? <OtpBoxes orderId={order.id} tone={tone} /> : null}
    </Card>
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
    <div className="flex items-center gap-3">
      <span className={cn('flex h-12 w-12 shrink-0 items-center justify-center overflow-hidden rounded-full', toneSoft(tone), toneText(tone))}>
        {partner.photo ? <img src={partner.photo} alt="" className="h-full w-full object-cover" /> : <UserCircle2 className="h-6 w-6" />}
      </span>
      <div className="min-w-0 flex-1">
        <p className="truncate text-[15px] font-extrabold text-neutral-900">{partner.name}</p>
        <div className="flex flex-wrap items-center gap-1.5 text-xs text-neutral-500">
          <span className="truncate">{vehicle}</span>
          {rating ? (
            <span className="inline-flex items-center gap-0.5 rounded-md bg-emerald-700 px-1.5 py-px text-[11px] font-bold text-white">
              <Star className="h-2.5 w-2.5 fill-white" /> {rating}
            </span>
          ) : null}
        </div>
        {tracking ? (
          <div className="flex flex-wrap items-center gap-1.5 text-xs text-neutral-500">
            {live && !stale ? (
              <span className="inline-flex items-center gap-1 font-extrabold text-success">
                <span className="h-1.5 w-1.5 rounded-full bg-success" /> Live
              </span>
            ) : (
              <span>{stale ? 'Location paused' : 'Location updating'}</span>
            )}
            {distance ? <span>· {distance} away</span> : null}
            {eta ? <span>· {eta}</span> : null}
          </div>
        ) : null}
      </div>
      {phone ? (
        <a
          href={`tel:${phone.replace(/[^+\d]/g, '')}`}
          aria-label={`Call ${partner.name}`}
          className={cn(
            'flex h-10 w-10 shrink-0 items-center justify-center rounded-full',
            tone === 'grocery' ? 'bg-grocery-500 text-ink-900' : tone === 'food' ? 'bg-food-600 text-white' : 'bg-brand-600 text-white'
          )}
        >
          <Phone className="h-4 w-4" />
        </a>
      ) : (
        <button
          type="button"
          onClick={onChat}
          aria-label="Message support about your delivery"
          className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-neutral-200 text-neutral-700"
        >
          <MessageCircle className="h-4 w-4" />
        </button>
      )}
    </div>
  );
}

function TipSection({ order, tone }: { order: Order; tone: Tone }) {
  const queryClient = useQueryClient();
  const currentTip = Math.round(parseFloat(order.tip_amount || '0') || 0);
  const allowed = canAddTip(order);
  const max = order.tip_max_amount ?? 500;
  const [otherOpen, setOtherOpen] = useState(false);
  const [otherValue, setOtherValue] = useState('');

  const tip = useMutation({
    mutationFn: (amount: number) => repositories.orders.setTip(order.id, amount),
    onSuccess: (updated, amount) => {
      queryClient.setQueryData(['order', order.id], (prev: Order | undefined) => (prev ? { ...prev, ...updated } : updated));
      setOtherOpen(false);
      setOtherValue('');
      toast(amount > 0 ? `Thanks! ${formatCurrency(amount)} tip added for your delivery partner` : 'Tip removed');
    },
    onError: (err) => toast(err instanceof Error && err.message ? err.message : 'Could not update the tip', 'error'),
  });

  if (!allowed) {
    if (currentTip <= 0) return null;
    return (
      <p className="rounded-xl bg-emerald-50 px-3 py-2.5 text-[13px] font-semibold text-emerald-700">
        You tipped {formatCurrency(currentTip)} · 100% goes to your delivery partner
      </p>
    );
  }

  const presetSelected = (TIP_PRESETS as readonly number[]).includes(currentTip);
  const otherSelected = currentTip > 0 && !presetSelected;
  const chip = 'flex h-10 flex-1 items-center justify-center rounded-xl border text-sm font-bold transition-colors disabled:opacity-60';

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
    <div className="space-y-2.5">
      <p className="text-[13px] leading-relaxed text-neutral-500">
        Make their day by leaving a tip. 100% of the amount will go to them after delivery.
        {order.payment_method === 'cash_on_delivery' ? ' It is added to your cash total.' : ''}
      </p>
      <div className="flex gap-2">
        {TIP_PRESETS.map((amount) => {
          const selected = currentTip === amount;
          return (
            <button
              key={amount}
              type="button"
              aria-pressed={selected}
              aria-label={selected ? `Remove ₹${amount} tip` : `Tip ₹${amount}`}
              disabled={tip.isPending}
              onClick={() => tip.mutate(selected ? 0 : amount)}
              className={cn(chip, selected ? toneSelected(tone) : 'border-neutral-200 bg-white text-neutral-900 hover:border-neutral-300')}
            >
              ₹{amount}
            </button>
          );
        })}
        <button
          type="button"
          aria-expanded={otherOpen}
          disabled={tip.isPending}
          onClick={() => setOtherOpen((v) => !v)}
          className={cn(chip, otherOpen || otherSelected ? toneSelected(tone) : 'border-neutral-200 bg-white text-neutral-900 hover:border-neutral-300')}
        >
          {otherSelected ? `₹${currentTip}` : 'Other'}
        </button>
      </div>
      {otherOpen ? (
        <form
          className="flex items-center gap-2"
          onSubmit={(e) => {
            e.preventDefault();
            submitOther();
          }}
        >
          <span className="text-base font-bold text-neutral-900">₹</span>
          <input
            inputMode="numeric"
            aria-label="Tip amount"
            placeholder="Enter amount"
            maxLength={4}
            value={otherValue}
            onChange={(e) => setOtherValue(e.target.value.replace(/[^\d]/g, ''))}
            className="h-10 min-w-0 flex-1 rounded-xl border border-neutral-200 px-3 text-sm font-semibold focus:border-neutral-400 focus:outline-none"
          />
          <button
            type="submit"
            disabled={tip.isPending}
            className={cn(
              'h-10 shrink-0 rounded-xl px-4 text-sm font-extrabold disabled:opacity-60',
              tone === 'grocery' ? 'bg-grocery-500 text-ink-900' : tone === 'food' ? 'bg-food-600 text-white' : 'bg-brand-600 text-white'
            )}
          >
            Add tip
          </button>
        </form>
      ) : null}
      {tip.isPending ? <Loader2 className={cn('mx-auto h-4 w-4 animate-spin', toneText(tone))} /> : null}
    </div>
  );
}

function OtpBoxes({ orderId, tone }: { orderId: number; tone: Tone }) {
  const { data, isPending, isError, error, refetch, isFetching } = useQuery({
    queryKey: ['order', orderId, 'delivery-otp'],
    queryFn: () => repositories.orders.getDeliveryOtp(orderId),
    retry: false,
    refetchInterval: 15_000,
  });

  if (isError && error instanceof Error) {
    const waiting = error.message.includes('Ask your delivery partner');
    return (
      <div className={cn('rounded-2xl p-3.5 text-sm', waiting ? 'bg-neutral-50 text-neutral-600' : 'bg-amber-50 text-amber-700')}>
        <p className="flex items-center gap-2 font-semibold">
          <KeyRound className="h-4 w-4" />
          {waiting ? 'Delivery OTP not ready yet' : 'Delivery code unavailable'}
        </p>
        <p className="mt-1 text-xs">{waiting ? 'Your delivery partner will request your code when they arrive.' : error.message}</p>
        {!waiting ? (
          <button
            type="button"
            onClick={() => refetch()}
            disabled={isFetching}
            className="mt-2 inline-flex items-center gap-1.5 rounded-full border border-neutral-200 px-3 py-1.5 text-xs font-bold text-neutral-600"
          >
            <RefreshCw className={cn('h-3.5 w-3.5', isFetching && 'animate-spin')} /> Try again
          </button>
        ) : null}
      </div>
    );
  }

  if (isPending || !data) {
    return <div className="h-[70px] animate-pulse rounded-2xl bg-neutral-100" />;
  }

  const expiresAt = new Date(data.expires_at);
  const expired = !Number.isNaN(expiresAt.getTime()) && expiresAt.getTime() <= Date.now();

  return (
    <div className="rounded-2xl bg-neutral-50 p-3.5">
      <div className="flex items-center justify-between gap-3">
        <span className="text-sm font-medium text-neutral-500">Delivery OTP</span>
        <div className="flex gap-1.5" role="img" aria-label={`Delivery OTP ${data.otp}`}>
          {String(data.otp)
            .split('')
            .map((d, i) => (
              <span
                key={i}
                className={cn(
                  'flex h-10 w-8 items-center justify-center rounded-lg border border-neutral-200 bg-white text-lg font-bold',
                  expired ? 'text-neutral-400' : 'text-neutral-900'
                )}
              >
                {d}
              </span>
            ))}
        </div>
      </div>
      <p className={cn('mt-2 text-xs', expired ? toneText(tone) : 'text-neutral-500')}>
        {expired
          ? 'This code has expired — ask your partner to request a new one.'
          : 'Share this code with your delivery partner only at your door.'}
      </p>
    </div>
  );
}
