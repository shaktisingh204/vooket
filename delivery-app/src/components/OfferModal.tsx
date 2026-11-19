import React, { useEffect, useRef, useState } from 'react';
import { Modal, StyleSheet, Text, View } from 'react-native';
import * as Haptics from 'expo-haptics';
import { errorMessage } from '@/api/client';
import type { Offer } from '@/hooks/useOffers';
import { money, secondsLeft } from '@/lib/format';
import { startOfferAlert, stopOfferAlert } from '@/services/sound';
import { Button, ErrorText, KV, Label, Muted, Row, colors } from './ui';

const DEFAULT_WINDOW_S = 30;

export function OfferModal({
  offer,
  onAccept,
  onReject,
  onExpire,
}: {
  offer: Offer | null;
  onAccept: (offer: Offer) => Promise<void>;
  onReject: (offer: Offer) => Promise<void>;
  onExpire: (offer: Offer) => void;
}) {
  const [left, setLeft] = useState(DEFAULT_WINDOW_S);
  const [busy, setBusy] = useState<'accept' | 'reject' | null>(null);
  const [error, setError] = useState<string | null>(null);
  const total = useRef(DEFAULT_WINDOW_S);
  const offerKey = offer ? `${offer.kind}-${offer.id}` : null;

  useEffect(() => {
    if (!offer) return;
    setError(null);
    const initial = secondsLeft(offer.expiresAt, DEFAULT_WINDOW_S, offer.receivedAt);
    total.current = Math.max(initial, 1);
    setLeft(initial);
    void startOfferAlert();
    Haptics.notificationAsync(Haptics.NotificationFeedbackType.Warning).catch(() => undefined);
    const t = setInterval(() => {
      const s = secondsLeft(offer.expiresAt, DEFAULT_WINDOW_S, offer.receivedAt);
      setLeft(s);
      if (s <= 0) {
        clearInterval(t);
        stopOfferAlert();
        onExpire(offer);
      }
    }, 1000);
    return () => {
      clearInterval(t);
      stopOfferAlert();
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [offerKey]);

  if (!offer) return null;

  const act = async (kind: 'accept' | 'reject') => {
    stopOfferAlert();
    setBusy(kind);
    setError(null);
    try {
      await (kind === 'accept' ? onAccept(offer) : onReject(offer));
    } catch (err) {
      setError(errorMessage(err, kind === 'accept' ? 'Could not accept — it may have been taken.' : 'Could not reject.'));
    } finally {
      setBusy(null);
    }
  };

  const pct = Math.max(0, Math.min(1, left / total.current));

  return (
    <Modal visible transparent animationType="slide" onRequestClose={() => undefined}>
      <View style={s.backdrop}>
        <View style={s.sheet}>
          <Row style={{ justifyContent: 'space-between' }}>
            <Label>{offer.kind === 'ride' ? 'New ride request' : 'New delivery'}</Label>
            <Text style={[s.timer, left <= 5 && { color: colors.danger }]}>{left}s</Text>
          </Row>
          <View style={s.track}>
            <View style={[s.bar, { width: `${pct * 100}%`, backgroundColor: left <= 5 ? colors.danger : colors.brand }]} />
          </View>
          <Text style={s.title}>{offer.title}</Text>
          {offer.earning != null ? <Text style={s.earning}>{money(offer.earning)}</Text> : null}
          <Muted>{offer.kind === 'ride' && offer.fare != null && offer.fare !== offer.earning ? `Your estimated earning · fare ${money(offer.fare)}` : 'Estimated earning'}</Muted>
          <View style={{ marginTop: 12 }}>
            <KV k="Pickup" v={offer.pickup} />
            <KV k="Drop" v={offer.drop} />
            {offer.distanceKm != null ? <KV k="Distance" v={`${offer.distanceKm.toFixed(1)} km`} /> : null}
            {offer.durationMin ? <KV k="Trip time" v={`~${Math.round(offer.durationMin)} min`} /> : null}
            {offer.cashToCollect ? <KV k="Cash to collect" v={money(offer.cashToCollect)} strong /> : null}
          </View>
          {offer.note ? <Muted style={{ marginTop: 8 }}>{offer.note}</Muted> : null}
          <ErrorText>{error}</ErrorText>
          <Row style={{ marginTop: 12 }}>
            <Button title="Reject" variant="ghost" style={{ flex: 1 }} loading={busy === 'reject'} disabled={!!busy} onPress={() => act('reject')} />
            <Button title="Accept" style={{ flex: 2 }} loading={busy === 'accept'} disabled={!!busy || left <= 0} onPress={() => act('accept')} />
          </Row>
        </View>
      </View>
    </Modal>
  );
}

const s = StyleSheet.create({
  backdrop: { flex: 1, backgroundColor: 'rgba(0,0,0,0.5)', justifyContent: 'flex-end' },
  sheet: { backgroundColor: '#fff', borderTopLeftRadius: 24, borderTopRightRadius: 24, padding: 20, paddingBottom: 36 },
  timer: { fontSize: 22, fontWeight: '800', color: colors.brandDark },
  track: { height: 6, borderRadius: 3, backgroundColor: colors.border, overflow: 'hidden', marginBottom: 12 },
  bar: { height: 6 },
  title: { fontSize: 18, fontWeight: '700', color: colors.ink },
  earning: { fontSize: 32, fontWeight: '900', color: colors.brandDark, marginTop: 8 },
});
