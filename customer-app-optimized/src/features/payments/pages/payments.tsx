import { useState } from 'react';
import { ActivityIndicator, Pressable, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  ArrowDownLeft,
  Bike,
  ChevronRight,
  CreditCard,
  ShoppingBag,
  Trash2,
  UtensilsCrossed,
  Wallet as WalletIcon,
} from 'lucide-react-native';
import { repositories } from '@/shared/repositories';
import type { PaymentHistoryEntry, SavedCard } from '@/shared/types/models';
import { toast } from '@/shared/stores/toastStore';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { BottomSheet } from '@/shared/components/ui/BottomSheet';
import { Loader } from '@/shared/components/ui/primitives';
import { colors } from '@/shared/theme';
import { formatCurrency, formatDateTime } from '@/shared/utils/utils';
import { bg, fg, themedStyles } from '@/shared/theme/adapt';

type Source = 'all' | 'order' | 'ride' | 'wallet';

const FILTERS: { key: Source; label: string }[] = [
  { key: 'all', label: 'All' },
  { key: 'order', label: 'Orders' },
  { key: 'ride', label: 'Rides' },
  { key: 'wallet', label: 'Wallet' },
];

const PAGE_SIZE = 20;

const METHOD_LABELS: Record<string, string> = {
  wallet: 'Wallet',
  online: 'Online',
  upi: 'UPI',
  card: 'Card',
  net_banking: 'Net banking',
  cash: 'Cash',
  cash_on_delivery: 'Cash on delivery',
};

function titleCase(value: string): string {
  return value
    .replace(/_/g, ' ')
    .toLowerCase()
    .replace(/\b\w/g, (c) => c.toUpperCase());
}

/**
 * Customer payments: tokenised saved cards (when the gateway has them
 * enabled), the wallet balance, and one combined, paginated history of order,
 * ride and wallet payments from `GET /payments/history`.
 */
export default function PaymentsScreen() {
  const queryClient = useQueryClient();
  const [source, setSource] = useState<Source>('all');
  const [cardToRemove, setCardToRemove] = useState<SavedCard | null>(null);

  const wallet = useQuery({ queryKey: ['wallet'], queryFn: () => repositories.wallet.getWallet(), retry: false });
  const savedCards = useQuery({
    queryKey: ['saved-cards'],
    queryFn: () => repositories.payments.savedCards(),
    retry: false,
  });

  const history = useInfiniteQuery({
    queryKey: ['payment-history', source],
    queryFn: ({ pageParam }) => repositories.payments.history({ source, page: pageParam, per_page: PAGE_SIZE }),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.current_page < last.last_page ? last.current_page + 1 : undefined),
  });

  const removeCard = useMutation({
    mutationFn: (card: SavedCard) => repositories.payments.deleteSavedCard(card.id),
    onSuccess: () => {
      toast('Card removed');
      setCardToRemove(null);
      queryClient.invalidateQueries({ queryKey: ['saved-cards'] });
    },
    onError: (err) => toast(err instanceof Error && err.message ? err.message : 'Could not remove the card', 'error'),
  });

  const rows = history.data?.pages.flatMap((p) => p.data) ?? [];
  const total = history.data?.pages[0]?.total ?? 0;

  return (
    <Screen header={<AppHeader variant="dark" title="Payments" />} bottomNav={false}>
      <View style={styles.content}>
        <Pressable style={styles.walletCard} onPress={() => router.push('/wallet' as never)}>
          <View style={styles.iconWrap}>
            <WalletIcon size={20} color={fg(colors.brand[700])} />
          </View>
          <View style={styles.info}>
            <Text style={styles.label}>Wallet balance</Text>
            <Text style={styles.desc}>
              {wallet.data ? formatCurrency(wallet.data.balance) : wallet.isLoading ? 'Loading…' : 'Add money and pay in one tap'}
            </Text>
          </View>
          <ChevronRight size={16} color={fg(colors.neutral[300])} />
        </Pressable>

        {savedCards.data?.enabled && (
          <View style={styles.section}>
            <Text style={styles.title}>Saved cards</Text>
            {savedCards.data.cards.length === 0 ? (
              <Text style={styles.note}>
                No saved cards yet. When you pay online, tick “Save card” in the payment window and the card is stored
                securely (tokenised) by our payment partner for faster checkout.
              </Text>
            ) : (
              <View style={styles.list}>
                {savedCards.data.cards.map((card) => (
                  <View key={card.id} style={styles.row}>
                    <View style={styles.iconWrap}>
                      <CreditCard size={20} color={fg(colors.brand[700])} />
                    </View>
                    <View style={styles.info}>
                      <Text style={styles.label}>
                        {card.network ?? 'Card'} •••• {card.last4 ?? '----'}
                      </Text>
                      <Text style={styles.desc}>
                        {[card.issuer, card.type ? titleCase(card.type) : null,
                          card.expiry_month && card.expiry_year
                            ? `Expires ${String(card.expiry_month).padStart(2, '0')}/${String(card.expiry_year).slice(-2)}`
                            : null]
                          .filter(Boolean)
                          .join(' · ')}
                      </Text>
                    </View>
                    <Pressable
                      onPress={() => setCardToRemove(card)}
                      hitSlop={8}
                      accessibilityRole="button"
                      accessibilityLabel={`Remove card ending ${card.last4 ?? ''}`}
                    >
                      <Trash2 size={18} color={fg(colors.danger)} />
                    </Pressable>
                  </View>
                ))}
              </View>
            )}
          </View>
        )}

        <View style={styles.section}>
          <Text style={styles.title}>Payment history</Text>
          <View style={styles.filters}>
            {FILTERS.map((f) => {
              const active = f.key === source;
              return (
                <Pressable
                  key={f.key}
                  onPress={() => setSource(f.key)}
                  accessibilityRole="tab"
                  accessibilityState={{ selected: active }}
                  style={[styles.chip, active && styles.chipActive]}
                >
                  <Text style={[styles.chipText, active && styles.chipTextActive]}>{f.label}</Text>
                </Pressable>
              );
            })}
          </View>

          {history.isLoading && <Loader label="Loading payments…" />}

          {history.isError && (
            <View style={styles.stateCard}>
              <Text style={styles.label}>Couldn’t load your payments</Text>
              <Pressable style={styles.retryBtn} onPress={() => void history.refetch()}>
                <Text style={styles.retryText}>Retry</Text>
              </Pressable>
            </View>
          )}

          {history.isSuccess && rows.length === 0 && (
            <View style={styles.stateCard}>
              <Text style={styles.label}>No payments yet</Text>
              <Text style={styles.desc}>Your order, ride and wallet payments will show up here.</Text>
            </View>
          )}

          {rows.length > 0 && (
            <View style={styles.list}>
              {rows.map((entry) => (
                <HistoryRow key={entry.id} entry={entry} />
              ))}
            </View>
          )}

          {history.hasNextPage && (
            <Pressable
              style={styles.moreBtn}
              onPress={() => void history.fetchNextPage()}
              disabled={history.isFetchingNextPage}
            >
              {history.isFetchingNextPage ? (
                <ActivityIndicator size="small" color={fg(colors.brand[700])} />
              ) : (
                <Text style={styles.moreText}>Load more ({rows.length} of {total})</Text>
              )}
            </Pressable>
          )}
        </View>

        <Text style={styles.note}>
          All payments are processed securely. Refunds go straight to your wallet or original payment method.
        </Text>
      </View>

      <BottomSheet title="Remove card?" visible={cardToRemove !== null} onClose={() => setCardToRemove(null)}>
        <Text style={styles.desc}>
          {cardToRemove ? `${cardToRemove.network ?? 'Card'} ending ${cardToRemove.last4 ?? ''} will be removed from your saved cards.` : ''}
        </Text>
        <View style={styles.sheetActions}>
          <Pressable style={[styles.sheetBtn, styles.sheetCancel]} onPress={() => setCardToRemove(null)}>
            <Text style={styles.sheetCancelText}>Keep</Text>
          </Pressable>
          <Pressable
            style={[styles.sheetBtn, styles.sheetRemove, removeCard.isPending && { opacity: 0.6 }]}
            disabled={removeCard.isPending}
            onPress={() => cardToRemove && removeCard.mutate(cardToRemove)}
          >
            <Text style={styles.sheetRemoveText}>{removeCard.isPending ? 'Removing…' : 'Remove'}</Text>
          </Pressable>
        </View>
      </BottomSheet>
    </Screen>
  );
}

function HistoryRow({ entry }: { entry: PaymentHistoryEntry }) {
  const credit = entry.direction === 'credit';
  const Icon =
    entry.source === 'ride'
      ? Bike
      : entry.source === 'wallet'
        ? credit
          ? ArrowDownLeft
          : WalletIcon
        : entry.service === 'grocery'
          ? ShoppingBag
          : UtensilsCrossed;

  const target =
    entry.source === 'order' ? `/order/${entry.source_id}` : entry.source === 'ride' ? `/ride/${entry.source_id}` : '/wallet';

  const method = entry.payment_method ? METHOD_LABELS[entry.payment_method] ?? titleCase(entry.payment_method) : null;
  const status = entry.source === 'wallet' ? null : entry.payment_status ? titleCase(entry.payment_status) : null;
  const meta = [entry.occurred_at ? formatDateTime(entry.occurred_at) : null, method, status].filter(Boolean).join(' · ');

  return (
    <Pressable style={styles.row} onPress={() => router.push(target as never)}>
      <View style={[styles.iconWrap, credit && { backgroundColor: bg('#ecfdf5') }]}>
        <Icon size={18} color={fg(credit ? colors.success : colors.brand[700])} />
      </View>
      <View style={styles.info}>
        <Text style={styles.label} numberOfLines={1}>
          {entry.title}
        </Text>
        <Text style={styles.desc} numberOfLines={1}>
          {meta}
        </Text>
      </View>
      <Text style={[styles.amount, credit && { color: fg(colors.success) }]}>
        {credit ? '+' : '−'}
        {formatCurrency(entry.amount)}
      </Text>
    </Pressable>
  );
}

const styles = themedStyles({
  content: {
    padding: 16,
    paddingBottom: 40,
    gap: 20,
  },
  section: {
    gap: 10,
  },
  title: {
    fontSize: 15,
    fontWeight: '800',
    color: colors.ink[900],
  },
  list: {
    gap: 10,
  },
  walletCard: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    borderRadius: 16,
    borderWidth: 1,
    borderColor: colors.brand[100],
    backgroundColor: colors.brand[50],
    padding: 14,
  },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    borderRadius: 16,
    borderWidth: 1,
    borderColor: colors.neutral[100],
    backgroundColor: '#fff',
    padding: 14,
  },
  iconWrap: {
    width: 40,
    height: 40,
    borderRadius: 12,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.brand[50],
  },
  info: {
    flex: 1,
    minWidth: 0,
  },
  label: {
    fontSize: 14,
    fontWeight: '700',
    color: colors.ink[900],
  },
  desc: {
    fontSize: 12,
    color: colors.neutral[500],
    marginTop: 2,
  },
  amount: {
    fontSize: 14,
    fontWeight: '800',
    color: colors.ink[900],
  },
  filters: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 8,
  },
  chip: {
    paddingHorizontal: 14,
    paddingVertical: 7,
    borderRadius: 999,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    backgroundColor: '#fff',
  },
  chipActive: {
    borderColor: colors.brand[600],
    backgroundColor: colors.brand[600],
  },
  chipText: {
    fontSize: 12,
    fontWeight: '700',
    color: colors.neutral[700],
  },
  chipTextActive: {
    color: '#fff',
  },
  stateCard: {
    borderRadius: 16,
    borderWidth: 1,
    borderColor: colors.neutral[100],
    backgroundColor: '#fff',
    padding: 16,
    alignItems: 'center',
    gap: 6,
  },
  retryBtn: {
    marginTop: 6,
    paddingHorizontal: 16,
    paddingVertical: 8,
    borderRadius: 999,
    backgroundColor: colors.ink[900],
  },
  retryText: {
    color: '#fff',
    fontWeight: '700',
    fontSize: 13,
  },
  moreBtn: {
    height: 44,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.brand[200],
    alignItems: 'center',
    justifyContent: 'center',
  },
  moreText: {
    fontSize: 13,
    fontWeight: '700',
    color: colors.brand[700],
  },
  note: {
    fontSize: 12,
    lineHeight: 18,
    color: colors.neutral[400],
  },
  sheetActions: {
    flexDirection: 'row',
    gap: 10,
    marginTop: 16,
  },
  sheetBtn: {
    flex: 1,
    height: 46,
    borderRadius: 12,
    alignItems: 'center',
    justifyContent: 'center',
  },
  sheetCancel: {
    borderWidth: 1,
    borderColor: colors.neutral[200],
  },
  sheetCancelText: {
    fontWeight: '700',
    color: colors.ink[900],
  },
  sheetRemove: {
    backgroundColor: colors.danger,
  },
  sheetRemoveText: {
    fontWeight: '800',
    color: '#fff',
  },
});
