import React, { useState } from 'react';
import { FlatList, KeyboardAvoidingView, Platform, RefreshControl, Text, View } from 'react-native';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Badge, Button, Card, Field, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { shortDate } from '@/lib/orderStatus';
import { supportApi } from '@/repositories/vendor';

export default function SupportScreen() {
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ['support'], queryFn: () => supportApi.list(1) });
  const [subject, setSubject] = useState('');
  const [description, setDescription] = useState('');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);

  const submit = async () => {
    setBusy(true);
    setMsg(null);
    try {
      await supportApi.create({ subject: subject.trim(), description: description.trim() });
      setSubject('');
      setDescription('');
      setMsg({ ok: true, text: 'Ticket raised. Our team will get back to you.' });
      qc.invalidateQueries({ queryKey: ['support'] });
    } catch (e) {
      setMsg({ ok: false, text: errorMessage(e) });
    } finally {
      setBusy(false);
    }
  };

  return (
    <Screen title="Help & support" back>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <FlatList
          data={q.data?.data ?? []}
          keyExtractor={(t) => String(t.id)}
          contentContainerStyle={styles.content}
          keyboardShouldPersistTaps="handled"
          refreshControl={<RefreshControl refreshing={false} onRefresh={() => q.refetch()} />}
          ListHeaderComponent={
            <View>
              <Card>
                <Text style={styles.h2}>Raise a ticket</Text>
                <Field label="Subject" value={subject} onChangeText={setSubject} maxLength={255} />
                <Field label="Describe the issue" value={description} onChangeText={setDescription} multiline maxLength={2000} style={{ minHeight: 90, textAlignVertical: 'top' }} />
                {msg ? <Text style={msg.ok ? [styles.text, { color: colors.success, marginBottom: 10 }] : styles.error}>{msg.text}</Text> : null}
                <Button title="Submit" onPress={submit} loading={busy} disabled={subject.trim().length < 3 || description.trim().length < 5} />
              </Card>
              <Text style={styles.h2}>Your tickets</Text>
              {q.isError ? <Text style={styles.error}>{errorMessage(q.error)}</Text> : null}
              {!q.isLoading && (q.data?.data ?? []).length === 0 ? <Text style={styles.muted}>No tickets yet.</Text> : null}
            </View>
          }
          renderItem={({ item }) => (
            <Card>
              <View style={[styles.row, { alignItems: 'center' }]}>
                <Text style={[styles.bold, { flex: 1 }]} numberOfLines={1}>
                  {item.subject || item.ticket_number || `Ticket #${item.id}`}
                </Text>
                <Badge text={item.status} color={item.status === 'resolved' || item.status === 'closed' ? colors.success : colors.warn} />
              </View>
              {item.description ? <Text style={[styles.muted, { marginTop: 4 }]} numberOfLines={2}>{item.description}</Text> : null}
              <Text style={[styles.muted, { fontSize: 12, marginTop: 4 }]}>{shortDate(item.created_at)}</Text>
            </Card>
          )}
        />
      </KeyboardAvoidingView>
    </Screen>
  );
}
