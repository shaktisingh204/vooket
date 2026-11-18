import React, { useState } from 'react';
import { View } from 'react-native';
import { useLocalSearchParams } from 'expo-router';
import { useQuery } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { supportApi } from '@/api/support';
import { Badge, Body, Button, Card, ErrorText, Field, Label, Loading, Muted, Row, Screen, colors } from '@/components/ui';
import { formatDate, titleCase } from '@/lib/format';

export default function TicketDetail() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const ticketId = Number(id);
  const q = useQuery({ queryKey: ['support', 'ticket', ticketId], queryFn: () => supportApi.show(ticketId), enabled: !!ticketId });
  const [msg, setMsg] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const send = async () => {
    setBusy(true);
    setError(null);
    try {
      await supportApi.reply(ticketId, msg.trim());
      setMsg('');
      void q.refetch();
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
            <Muted>{formatDate(t.created_at)}</Muted>
          </Card>
          {(t.messages ?? []).map((m) => {
            const mine = !(m.is_admin || m.sender_type === 'admin');
            return (
              <View key={m.id} style={{ alignItems: mine ? 'flex-end' : 'flex-start' }}>
                <Card style={{ maxWidth: '85%', backgroundColor: mine ? colors.brandSoft : colors.card }}>
                  <Body>{m.message}</Body>
                  <Muted>{formatDate(m.created_at)}</Muted>
                </Card>
              </View>
            );
          })}
          {!['closed', 'resolved'].includes(t.status) ? (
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
