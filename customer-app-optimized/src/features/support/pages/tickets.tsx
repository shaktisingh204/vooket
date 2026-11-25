import { useInfiniteQuery } from '@tanstack/react-query';
import { useRouter } from 'expo-router';
import { FlatList, Pressable, RefreshControl, Text, View } from 'react-native';
import { LifeBuoy } from 'lucide-react-native';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { Loader } from '@/shared/components/ui/primitives';
import { colors } from '@/shared/theme';
import { getMyTickets, type SupportTicketRow } from '@/features/profile/services/accountApi';
import { bg, fg, themedStyles } from '@/shared/theme/adapt';

const STATUS_TONE: Record<string, { bg: string; fg: string }> = {
  open: { bg: '#eff6ff', fg: '#1d4ed8' },
  in_progress: { bg: '#fffbeb', fg: '#b45309' },
  pending: { bg: '#fffbeb', fg: '#b45309' },
  resolved: { bg: '#f0fdf4', fg: '#15803d' },
  closed: { bg: '#f4f4f5', fg: '#52525b' },
};

function formatDate(value: string): string {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
}

function TicketCard({ ticket }: { ticket: SupportTicketRow }) {
  const router = useRouter();
  const status = (ticket.status ?? 'open').toLowerCase();
  const tone = STATUS_TONE[status] ?? STATUS_TONE.open;
  return (
    <Pressable
      style={styles.card}
      accessibilityRole="button"
      accessibilityLabel={`Open ticket ${ticket.subject}`}
      onPress={() => router.push(`/profile/ticket/${ticket.id}` as never)}
    >
      <View style={styles.cardHead}>
        <Text style={styles.number} numberOfLines={1}>
          {ticket.ticket_number ? `#${ticket.ticket_number}` : `Ticket #${ticket.id}`}
        </Text>
        <View style={[styles.badge, { backgroundColor: bg(tone.bg) }]}>
          <Text style={[styles.badgeText, { color: fg(tone.fg) }]}>{status.replace(/_/g, ' ')}</Text>
        </View>
      </View>
      <Text style={styles.subject} numberOfLines={2}>{ticket.subject}</Text>
      {ticket.description ? (
        <Text style={styles.desc} numberOfLines={2}>{ticket.description}</Text>
      ) : null}
      <Text style={styles.meta}>
        {ticket.reference_type ? `${ticket.reference_type} #${ticket.reference_id ?? ''} · ` : ''}
        {formatDate(ticket.created_at)}
      </Text>
    </Pressable>
  );
}

/** The signed-in customer's support tickets, newest first, paginated. */
export { STATUS_TONE, formatDate };

export default function MyTicketsScreen() {
  const query = useInfiniteQuery({
    queryKey: ['my-support-tickets'],
    queryFn: ({ pageParam }) => getMyTickets(pageParam),
    initialPageParam: 1,
    getNextPageParam: (last) =>
      last && last.current_page < last.last_page ? last.current_page + 1 : undefined,
  });

  const tickets = query.data?.pages.flatMap((p) => p?.data ?? []) ?? [];

  return (
    <Screen header={<AppHeader variant="dark" title="My tickets" />} bottomNav={false} scroll={false}>
      {query.isLoading ? (
        <Loader label="Loading tickets…" />
      ) : query.isError ? (
        <View style={styles.empty}>
          <Text style={styles.emptyTitle}>Couldn&apos;t load your tickets</Text>
          <Pressable style={styles.retry} onPress={() => query.refetch()}>
            <Text style={styles.retryText}>Try again</Text>
          </Pressable>
        </View>
      ) : (
        <FlatList
          data={tickets}
          keyExtractor={(t) => String(t.id)}
          renderItem={({ item }) => <TicketCard ticket={item} />}
          contentContainerStyle={styles.list}
          onEndReached={() => {
            if (query.hasNextPage && !query.isFetchingNextPage) query.fetchNextPage();
          }}
          onEndReachedThreshold={0.4}
          refreshControl={<RefreshControl refreshing={query.isRefetching} onRefresh={() => query.refetch()} />}
          ListFooterComponent={query.isFetchingNextPage ? <Loader label="Loading…" /> : null}
          ListEmptyComponent={
            <View style={styles.empty}>
              <LifeBuoy size={36} color={fg(colors.neutral[300])} />
              <Text style={styles.emptyTitle}>No support tickets yet</Text>
              <Text style={styles.emptyDesc}>
                To report a problem, open the order or ride and tap Help. Your requests will show up here.
              </Text>
            </View>
          }
        />
      )}
    </Screen>
  );
}

const styles = themedStyles({
  list: { padding: 16, paddingBottom: 40, gap: 12, flexGrow: 1 },
  card: {
    backgroundColor: '#fff',
    borderRadius: 18,
    borderWidth: 1,
    borderColor: colors.neutral[100],
    padding: 14,
    gap: 6,
  },
  cardHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 8 },
  number: { flex: 1, fontSize: 12, fontWeight: '700', color: colors.neutral[500] },
  badge: { borderRadius: 999, paddingHorizontal: 10, paddingVertical: 3 },
  badgeText: { fontSize: 11, fontWeight: '800', textTransform: 'capitalize' },
  subject: { fontSize: 15, fontWeight: '700', color: colors.ink[900] },
  desc: { fontSize: 13, color: colors.neutral[500] },
  meta: { fontSize: 12, color: colors.neutral[400], textTransform: 'capitalize' },
  empty: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 32, gap: 8 },
  emptyTitle: { fontSize: 16, fontWeight: '800', color: colors.ink[900] },
  emptyDesc: { fontSize: 13, textAlign: 'center', color: colors.neutral[500] },
  retry: { marginTop: 8, borderRadius: 999, backgroundColor: colors.ink[900], paddingHorizontal: 24, paddingVertical: 10 },
  retryText: { color: '#fff', fontWeight: '800' },
});
