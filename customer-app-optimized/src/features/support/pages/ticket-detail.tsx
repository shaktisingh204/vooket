import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useLocalSearchParams } from 'expo-router';
import { KeyboardAvoidingView, Platform, Pressable, ScrollView, Text, TextInput, View } from 'react-native';
import { Send } from 'lucide-react-native';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { Loader } from '@/shared/components/ui/primitives';
import { colors } from '@/shared/theme';
import { toast } from '@/shared/stores/toastStore';
import { getMyTicket, replyToTicket } from '@/features/profile/services/accountApi';
import { STATUS_TONE, formatDate } from '@/features/support/pages/tickets';
import { bg, fg, themedStyles } from '@/shared/theme/adapt';

const CLOSED = ['closed', 'resolved', 'rejected'];

/** One support ticket: its details, the agent/customer thread and a reply box. */
export default function TicketDetailScreen() {
  const params = useLocalSearchParams<{ id?: string }>();
  const id = Number(params.id);
  const qc = useQueryClient();
  const [draft, setDraft] = useState('');

  const query = useQuery({
    queryKey: ['my-support-ticket', id],
    queryFn: () => getMyTicket(id),
    enabled: Number.isFinite(id) && id > 0,
    refetchInterval: 30000,
  });

  const reply = useMutation({
    mutationFn: (message: string) => replyToTicket(id, message),
    onSuccess: () => {
      setDraft('');
      void qc.invalidateQueries({ queryKey: ['my-support-ticket', id] });
      void qc.invalidateQueries({ queryKey: ['my-support-tickets'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : "Couldn't send your message", 'error'),
  });

  const ticket = query.data;
  const status = (ticket?.status ?? 'open').toLowerCase();
  const tone = STATUS_TONE[status] ?? STATUS_TONE.open;
  const closed = CLOSED.includes(status);
  const messages = ticket?.messages ?? [];

  return (
    <Screen
      header={<AppHeader variant="dark" title={ticket?.ticket_number ? `#${ticket.ticket_number}` : 'Support ticket'} />}
      bottomNav={false}
      scroll={false}
    >
      {query.isLoading ? (
        <Loader label="Loading ticket…" />
      ) : query.isError || !ticket ? (
        <View style={styles.empty}>
          <Text style={styles.emptyTitle}>Couldn&apos;t load this ticket</Text>
          <Pressable style={styles.retry} onPress={() => query.refetch()}>
            <Text style={styles.retryText}>Try again</Text>
          </Pressable>
        </View>
      ) : (
        <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
          <ScrollView contentContainerStyle={styles.body}>
            <View style={styles.card}>
              <View style={styles.headRow}>
                <Text style={styles.subject}>{ticket.subject}</Text>
                <View style={[styles.badge, { backgroundColor: bg(tone.bg) }]}>
                  <Text style={[styles.badgeText, { color: fg(tone.fg) }]}>{status.replace(/_/g, ' ')}</Text>
                </View>
              </View>
              {ticket.description ? <Text style={styles.desc}>{ticket.description}</Text> : null}
              <Text style={styles.meta}>
                {ticket.reference_type ? `${ticket.reference_type} #${ticket.reference_id ?? ''} · ` : ''}
                {formatDate(ticket.created_at)}
              </Text>
            </View>

            {messages.length === 0 ? (
              <Text style={styles.hint}>No replies yet. Our support team will respond here.</Text>
            ) : (
              messages.map((m) => (
                <View key={m.id} style={[styles.bubble, m.is_from_customer ? styles.mine : styles.theirs]}>
                  <Text style={styles.author}>{m.is_from_customer ? 'You' : 'Support'}</Text>
                  <Text style={[styles.message, m.is_from_customer && styles.messageMine]}>{m.message}</Text>
                  <Text style={styles.time}>{new Date(m.created_at).toLocaleString()}</Text>
                </View>
              ))
            )}
          </ScrollView>

          {closed ? (
            <Text style={[styles.hint, styles.closedHint]}>This ticket is {status}. Raise a new request from the order or ride if you still need help.</Text>
          ) : (
            <View style={styles.composer}>
              <TextInput
                style={styles.input}
                value={draft}
                onChangeText={setDraft}
                placeholder="Write a reply…"
                placeholderTextColor={fg(colors.neutral[400])}
                multiline
                maxLength={2000}
                accessibilityLabel="Reply to support"
              />
              <Pressable
                style={[styles.send, (!draft.trim() || reply.isPending) && styles.sendDisabled]}
                disabled={!draft.trim() || reply.isPending}
                onPress={() => reply.mutate(draft.trim())}
                accessibilityRole="button"
                accessibilityLabel="Send reply"
              >
                <Send size={18} color={fg('#fff')} />
              </Pressable>
            </View>
          )}
        </KeyboardAvoidingView>
      )}
    </Screen>
  );
}

const styles = themedStyles({
  body: { padding: 16, paddingBottom: 24, gap: 12 },
  card: { backgroundColor: '#fff', borderRadius: 18, borderWidth: 1, borderColor: colors.neutral[100], padding: 14, gap: 6 },
  headRow: { flexDirection: 'row', alignItems: 'flex-start', justifyContent: 'space-between', gap: 8 },
  subject: { flex: 1, fontSize: 16, fontWeight: '800', color: colors.ink[900] },
  badge: { borderRadius: 999, paddingHorizontal: 10, paddingVertical: 3 },
  badgeText: { fontSize: 11, fontWeight: '800', textTransform: 'capitalize' },
  desc: { fontSize: 14, color: colors.neutral[500] },
  meta: { fontSize: 12, color: colors.neutral[400], textTransform: 'capitalize' },
  hint: { fontSize: 13, color: colors.neutral[500], textAlign: 'center', paddingHorizontal: 16 },
  closedHint: { paddingVertical: 16 },
  bubble: { maxWidth: '85%', borderRadius: 16, padding: 12, gap: 4 },
  mine: { alignSelf: 'flex-end', backgroundColor: colors.ink[900] },
  theirs: { alignSelf: 'flex-start', backgroundColor: '#fff', borderWidth: 1, borderColor: colors.neutral[100] },
  author: { fontSize: 11, fontWeight: '800', color: colors.neutral[400] },
  message: { fontSize: 14, color: colors.ink[900] },
  messageMine: { color: '#fff' },
  time: { fontSize: 10, color: colors.neutral[400] },
  composer: { flexDirection: 'row', alignItems: 'flex-end', gap: 8, padding: 12, borderTopWidth: 1, borderTopColor: colors.neutral[100], backgroundColor: '#fff' },
  input: { flex: 1, minHeight: 44, maxHeight: 120, borderRadius: 14, borderWidth: 1, borderColor: colors.neutral[200], paddingHorizontal: 12, paddingVertical: 10, fontSize: 14, color: colors.ink[900] },
  send: { width: 44, height: 44, borderRadius: 22, backgroundColor: colors.ink[900], alignItems: 'center', justifyContent: 'center' },
  sendDisabled: { opacity: 0.4 },
  empty: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 32, gap: 8 },
  emptyTitle: { fontSize: 16, fontWeight: '800', color: colors.ink[900] },
  retry: { marginTop: 8, borderRadius: 999, backgroundColor: colors.ink[900], paddingHorizontal: 24, paddingVertical: 10 },
  retryText: { color: '#fff', fontWeight: '800' },
});
