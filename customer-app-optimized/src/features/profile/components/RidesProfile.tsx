import { useRouter } from 'expo-router';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import {
  ArrowLeft,
  Bell,
  ChevronRight,
  CircleUser,
  Coins,
  Gift,
  HelpCircle,
  LogOut,
  MapPin,
  Settings,
  Ticket,
  Trash2,
  Wallet as WalletIcon,
} from 'lucide-react-native';
import { Avatar } from '@/shared/components/ui/Avatar';
import { avatarSource } from '@/features/profile/services/accountApi';
import { formatCurrency } from '@/shared/utils/utils';
import { colors } from '@/shared/theme';
import type { ProfileVariantProps } from './GroceryProfile';
import { fg, themedStyles } from '@/shared/theme/adapt';

/** One flat list row in the rides-reference menu style: icon, label, chevron. */
function RRow({
  icon: Icon,
  label,
  subtitle,
  value,
  iconColor,
  to,
  onClick,
  tone,
}: {
  icon: typeof CircleUser;
  label: string;
  subtitle?: string;
  value?: React.ReactNode;
  iconColor?: string;
  to?: string;
  onClick?: () => void;
  tone?: 'default' | 'danger';
}) {
  const router = useRouter();
  const danger = tone === 'danger';
  return (
    <Pressable
      onPress={() => (to ? router.push(to as never) : onClick?.())}
      style={styles.row}
    >
      <Icon size={22} color={fg(iconColor ?? (danger ? colors.danger : colors.neutral[500]))} />
      <View style={styles.rowText}>
        <Text style={[styles.rowLabel, danger && { color: fg(colors.danger) }]} numberOfLines={1}>
          {label}
        </Text>
        {subtitle ? <Text style={styles.rowSub}>{subtitle}</Text> : null}
      </View>
      {value}
      <ChevronRight size={16} color={fg(colors.neutral[300])} />
    </Pressable>
  );
}

/**
 * The Rides module's profile screen — rides-reference's flat menu list: the account row
 * on top, then the ride-centric rows down to Log out. Every row maps to a
 * real destination or action in this app.
 */
export function RidesProfile({
  brand,
  user,
  walletBalance,
  onBack,
  onOpenNotifications,
  onOpenCoupons,
  onLogout,
  onDeleteAccount,
}: ProfileVariantProps) {
  const router = useRouter();
  const identity = user?.name ?? user?.email ?? 'User';

  return (
    <View style={styles.root}>
      <Pressable onPress={onBack} hitSlop={8} style={styles.backBtn}>
        <ArrowLeft size={22} color={fg(colors.ink[900])} />
      </Pressable>

      {/* The flat white menu list. */}
      <View style={styles.list}>
        <Pressable style={styles.profileRow} onPress={() => router.push('/profile/edit' as never)}>
          <Avatar name={identity} size="sm" uri={avatarSource(user?.avatar)} />
          <View style={styles.rowText}>
            <Text style={styles.profileName} numberOfLines={1}>
              {identity}
            </Text>
            <Text style={styles.rowSub} numberOfLines={1}>
              {user?.phone ?? user?.email ?? ''}
            </Text>
          </View>
          <ChevronRight size={16} color={fg(colors.neutral[300])} />
        </Pressable>

        <RRow icon={HelpCircle} label="Help" to="/profile/help" />
        <RRow icon={Ticket} label="My support tickets" to="/profile/tickets" />
        {/* §3.1: the same address book Food and Grocery use; Home/Work appear as ride shortcuts. */}
        <RRow icon={MapPin} label="Saved addresses" to="/profile/addresses" />
        <RRow icon={WalletIcon} label="Payment" to="/profile/payments" />
        <RRow icon={CircleUser} label="My Rides" to="/orders" />
        {/* Safety, Pass and the Captain signup strip are not built yet, so
            they stay off the menu instead of showing a "coming soon" toast. */}
        <RRow icon={Gift} label="Refer & earn" to="/refer" />
        <RRow icon={Ticket} label="My Rewards" onClick={onOpenCoupons} />
        <RRow
          icon={Coins}
          label={`${brand} Money`}
          value={
            <Text style={styles.moneyValue}>
              {walletBalance !== null ? formatCurrency(walletBalance) : '—'}
            </Text>
          }
          to="/wallet"
        />
        <RRow icon={Bell} label="Notifications" onClick={onOpenNotifications} />
        <RRow icon={Settings} label="Settings" to="/profile/settings" />
        <RRow icon={LogOut} label="Log out" tone="danger" onClick={onLogout} />
      </View>

      <Pressable style={styles.deleteBtn} onPress={onDeleteAccount}>
        <Trash2 size={16} color={fg(colors.danger)} />
        <Text style={styles.deleteText}>Delete account</Text>
      </Pressable>
    </View>
  );
}

const styles = themedStyles({
  root: {
    gap: 14,
    paddingBottom: 24,
  },
  backBtn: {
    width: 40,
    height: 40,
    borderRadius: 20,
    alignItems: 'center',
    justifyContent: 'center',
    alignSelf: 'flex-start',
  },
  list: {
    backgroundColor: '#fff',
    borderRadius: 16,
    borderWidth: 1,
    borderColor: colors.neutral[100],
    overflow: 'hidden',
  },
  profileRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    paddingHorizontal: 16,
    paddingVertical: 16,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: colors.neutral[100],
  },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    paddingHorizontal: 16,
    paddingVertical: 14,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: colors.neutral[100],
  },
  rowText: {
    flex: 1,
    minWidth: 0,
  },
  profileName: {
    fontSize: 15,
    fontWeight: '800',
    color: colors.ink[900],
  },
  rowLabel: {
    fontSize: 15,
    fontWeight: '700',
    color: colors.ink[900],
  },
  rowSub: {
    fontSize: 12,
    color: colors.neutral[500],
    marginTop: 1,
  },
  moneyValue: {
    fontSize: 13,
    fontWeight: '800',
    color: colors.success,
  },
  deleteBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 6,
    alignSelf: 'center',
    paddingVertical: 8,
    paddingHorizontal: 12,
  },
  deleteText: {
    fontSize: 14,
    fontWeight: '700',
    color: colors.danger,
  },
});
