import React, { useState } from 'react';
import { Pressable } from 'react-native';
import { router } from 'expo-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { supportApi } from '@/api/support';
import { Badge, Button, Card, Empty, ErrorText, Field, Label, Loading, Muted, Row, Screen, Segmented, Title } from '@/components/ui';
import { formatDate, titleCase } from '@/lib/format';
import { useAuthStore } from '@/store/auth';

type Kind = 'general' | 'payment' | 'account';

export default function Support() {
  const role = useAuthStore((s) => s.role)!;
  const qc = useQueryClient();
  const [subject, setSubject] = useState('');
  const [description, setDescription] = useState('');
  const [kind, setKind] = useState<Kind>('general');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const list = useQuery({ queryKey: ['support', role], queryFn: () => supportApi.list(role) });

  const create = async () => {
    setBusy(true);
    setError(null);
    try {
      await supportApi.create(role, { subject: subject.trim(), description: description.trim(), ticket_type: kind });
      setSubject('');
      setDescription('');
      void qc.invalidateQueries({ queryKey: ['support', role] });
    } catch (err) {
      setError(errorMessage(err, 'Could not create ticket'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Screen refreshing={list.isRefetching} onRefresh={() => void list.refetch()}>
      <Title sub="We usually reply within a few hours">Support</Title>
      <Card>
        <Label>New ticket</Label>
        <Segmented
          value={kind}
          onChange={setKind}
          options={[
            { value: 'general', label: 'General' },
            { value: 'payment', label: 'Payment' },
            { value: 'account', label: 'Account' },
          ]}
        />
        <Field label="Subject" value={subject} onChangeText={setSubject} maxLength={255} />
        <Field label="Describe the issue" value={description} onChangeText={setDescription} multiline numberOfLines={4} style={{ minHeight: 96, textAlignVertical: 'top' }} maxLength={2000} />
        <ErrorText>{error}</ErrorText>
        <Button title="Submit ticket" loading={busy} disabled={!subject.trim() || description.trim().length < 5} onPress={create} />
      </Card>

      <Label>Your tickets</Label>
      {list.isLoading ? <Loading /> : null}
      <ErrorText>{list.error ? errorMessage(list.error) : null}</ErrorText>
      {!list.isLoading && !(list.data ?? []).length ? <Empty text="No tickets yet." /> : null}
      {(list.data ?? []).map((t) => (
        <Pressable key={t.id} onPress={() => router.push({ pathname: '/support/[id]', params: { id: String(t.id) } })}>
          <Card>
            <Row style={{ justifyContent: 'space-between' }}>
              <Label>{t.ticket_number ?? `#${t.id}`}</Label>
              <Badge text={titleCase(t.status)} tone={['resolved', 'closed'].includes(t.status) ? 'ok' : 'warn'} />
            </Row>
            <Muted>{t.subject ?? t.description}</Muted>
            <Muted>{formatDate(t.created_at)}</Muted>
          </Card>
        </Pressable>
      ))}
    </Screen>
  );
}
