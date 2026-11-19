import React, { useState } from 'react';
import { View } from 'react-native';
import { useLocalSearchParams } from 'expo-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { isFromSupport, supportApi } from '@/api/support';
import { Badge, Body, Button, Card, ErrorText, Field, Label, Loading, Muted, Row, Screen, colors } from '@/components/ui';
import { formatDate, titleCase } from '@/lib/format';
import { useAuthStore } from '@/store/auth';

export default function TicketDetail() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const ticketId = Number(id);
  const role = useAuthStore((s) => s.role)!;
  const qc = useQueryClient();
  const q = useQuery({
    queryKey: ['support', role, 'ticket', ticketId],
    queryFn: () => supportApi.show(role, ticketId),
    enabled: !!ticketId && !!role,
  });
  const [msg, setMsg] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const send = async () => {
    setBusy(true);
    setError(null);
    try {
      await supportApi.reply(role, ticketId, msg.trim());
      setMsg('');
      void q.refetch();
      void qc.invalidateQueries({ queryKey: ['support', role] });
    } catch (err) {
      setError(errorMessage(err, 'Could not send'));
    } finally {
      setBusy(false);
    }
  };

  const t = q.data;
  return (
    <Screen refreshing={q.isRefetching} onRefresh={() => void q.refetch()}>
      {q.isLoading ? <Loading /> : null}
      <ErrorText>{q.error ? errorMessage(q.error) : null}</ErrorText>
      {t ? (
        <>
          <Card>
            <Row style={{ justifyContent: 'space-between' }}>
              <Label>{t.ticket_number ?? `#${t.id}`}</Label>
              <Badge text={titleCase(t.status)} />
            </Row>
            <Body style={{ fontWeight: '700' }}>{t.subject}</Body>
            <Body>{t.description}</Body>
            <Muted>
              {t.category ? `${titleCase(t.category)} · ` : ''}
              {formatDate(t.created_at)}
            </Muted>
          </Card>
          {(t.messages ?? []).map((m) => {
            const fromSupport = isFromSupport(m);
            return (
              <View key={m.id} style={{ alignItems: fromSupport ? 'flex-start' : 'flex-end' }}>
                <Card style={{ maxWidth: '85%', backgroundColor: fromSupport ? colors.card : colors.brandSoft }}>
                  <Muted style={{ fontWeight: '700', marginBottom: 2 }}>{fromSupport ? 'Support team' : 'You'}</Muted>
                  <Body>{m.message}</Body>
                  <Muted>{formatDate(m.created_at)}</Muted>
                </Card>
              </View>
            );
          })}
          {!['closed', 'resolved', 'rejected'].includes(t.status) ? (
            <Card>
              <Field value={msg} onChangeText={setMsg} placeholder="Write a reply" multiline />
              <ErrorText>{error}</ErrorText>
              <Button title="Send" loading={busy} disabled={!msg.trim()} onPress={send} />
            </Card>
          ) : null}
        </>
      ) : null}
    </Screen>
  );
}
