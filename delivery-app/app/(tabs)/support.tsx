import React, { useState } from 'react';
import { Pressable, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { categoriesFor, supportApi, type SupportCategory } from '@/api/support';
import { Badge, Button, Card, Empty, ErrorText, Field, Label, Loading, Muted, Row, Screen, Title, colors } from '@/components/ui';
import { formatDate, titleCase } from '@/lib/format';
import { useAuthStore } from '@/store/auth';

export default function Support() {
  const role = useAuthStore((s) => s.role)!;
  const qc = useQueryClient();
  const [subject, setSubject] = useState('');
  const [description, setDescription] = useState('');
  const [category, setCategory] = useState<SupportCategory>('other');
  const categories = categoriesFor(role);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const list = useQuery({ queryKey: ['support', role], queryFn: () => supportApi.list(role) });

  const create = async () => {
    setBusy(true);
    setError(null);
    try {
      await supportApi.create(role, { subject: subject.trim(), description: description.trim(), category });
      setSubject('');
      setDescription('');
      setCategory('other');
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
        <Text style={{ fontSize: 13, color: colors.muted, marginBottom: 6, fontWeight: '600' }}>Category</Text>
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginBottom: 12 }}>
          {categories.map((c) => {
            const selected = c.value === category;
            return (
              <Pressable
                key={c.value}
                accessibilityRole="radio"
                accessibilityState={{ selected }}
                onPress={() => setCategory(c.value)}
                style={{
                  paddingHorizontal: 12,
                  paddingVertical: 8,
                  borderRadius: 999,
                  borderWidth: 1,
                  borderColor: selected ? colors.brand : colors.border,
                  backgroundColor: selected ? colors.brandSoft : colors.card,
                }}
              >
                <Text style={{ color: selected ? colors.brandDark : colors.ink, fontWeight: '600' }}>{c.label}</Text>
              </Pressable>
            );
          })}
        </View>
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
            <Muted>
              {t.category ? `${titleCase(t.category)} · ` : ''}
              {formatDate(t.created_at)}
            </Muted>
          </Card>
        </Pressable>
      ))}
    </Screen>
  );
}
