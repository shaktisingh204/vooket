import { useEffect, useState } from 'react';
import { useRouter } from 'expo-router';
import { Pressable, ScrollView, StyleSheet, Switch, Text, View } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import Constants from 'expo-constants';
import { Check, ChevronRight, FileText, Info, Languages, LifeBuoy, Moon, ShieldCheck, Smartphone, Sun, Trash2 } from 'lucide-react-native';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { useAuthStore } from '@/features/auth/store/authStore';
import { repositories } from '@/shared/repositories';
import { toast } from '@/shared/stores/toastStore';
import { colors } from '@/shared/theme';
import { DeleteAccountSheet } from '@/features/profile/components/DeleteAccountSheet';
import { useLiveLocationStore } from '@/shared/stores/liveLocationStore';
import type { User } from '@/shared/types/catalog';
import { fg, themedStyles } from '@/shared/theme/adapt';
import {
  APPEARANCE_OPTIONS,
  setAppearancePreference,
  useAppearancePreference,
  type AppearancePreference,
} from '@/shared/theme/appearance';

const APPEARANCE_ICONS: Record<AppearancePreference, typeof Info> = {
  light: Sun,
  dark: Moon,
  system: Smartphone,
};

/** Light / Dark / Use device setting — stored on this device only. */
function AppearanceCard() {
  const preference = useAppearancePreference();
  return (
    <View style={styles.card} accessibilityRole="radiogroup" accessibilityLabel="Appearance">
      {APPEARANCE_OPTIONS.map(({ value, label }) => {
        const Icon = APPEARANCE_ICONS[value];
        const selected = preference === value;
        return (
          <Pressable
            key={value}
            style={styles.row}
            onPress={() => setAppearancePreference(value)}
            accessibilityRole="radio"
            accessibilityState={{ selected, checked: selected }}
            accessibilityLabel={label}
            testID={`appearance-${value}`}
          >
            <Icon size={20} color={fg(colors.neutral[500])} />
            <Text style={styles.rowLabel}>{label}</Text>
            {selected ? <Check size={18} color={fg(colors.brand[600])} /> : null}
          </Pressable>
        );
      })}
    </View>
  );
}

const PREFS_KEY = 'settings.notification_preferences';

interface NotificationPrefs {
  order_updates: boolean;
  promotions: boolean;
}

const DEFAULT_PREFS: NotificationPrefs = { order_updates: true, promotions: true };

function NavRow({ icon: Icon, label, value, onPress, danger }: {
  icon: typeof Info;
  label: string;
  value?: string;
  onPress?: () => void;
  danger?: boolean;
}) {
  return (
    <Pressable style={styles.row} onPress={onPress} disabled={!onPress} accessibilityRole={onPress ? 'button' : undefined}>
      <Icon size={20} color={fg(danger ? colors.danger : colors.neutral[500])} />
      <Text style={[styles.rowLabel, danger && { color: fg(colors.danger) }]}>{label}</Text>
      {value ? <Text style={styles.rowValue}>{value}</Text> : null}
      {onPress ? <ChevronRight size={16} color={fg(colors.neutral[300])} /> : null}
    </Pressable>
  );
}

export default function SettingsScreen() {
  const router = useRouter();
  const { user, isAuthenticated, setUser } = useAuthStore();
  const [prefs, setPrefs] = useState<NotificationPrefs>(DEFAULT_PREFS);
  const [deleteOpen, setDeleteOpen] = useState(false);
  const locationConsent = useLiveLocationStore((s) => (s.loaded && s.userId === user?.id ? s.consent : null));
  const locationEnabled = useLiveLocationStore((s) => s.loaded && s.userId === user?.id && s.enabled);

  useEffect(() => {
    if (isAuthenticated && user?.id) void useLiveLocationStore.getState().load(user.id);
  }, [isAuthenticated, user?.id]);

  const updateLocationConsent = (allow: boolean) => {
    useLiveLocationStore
      .getState()
      .setConsent(allow)
      .then(() => toast(allow ? 'Live location sharing on' : 'Live location sharing off', 'success'))
      .catch(() => toast('Could not save. Please try again.', 'error'));
  };

  useEffect(() => {
    // Server-side preferences win when present; otherwise the local copy.
    const serverPrefs = (user as (User & { notification_preferences?: Partial<NotificationPrefs> | null }) | null)
      ?.notification_preferences;
    if (serverPrefs && typeof serverPrefs === 'object' && !Array.isArray(serverPrefs)) {
      setPrefs({ ...DEFAULT_PREFS, ...serverPrefs });
      return;
    }
    AsyncStorage.getItem(PREFS_KEY)
      .then((raw) => {
        if (raw) setPrefs({ ...DEFAULT_PREFS, ...(JSON.parse(raw) as Partial<NotificationPrefs>) });
      })
      .catch(() => undefined);
  }, [user]);

  const updatePref = (key: keyof NotificationPrefs, value: boolean) => {
    const next = { ...prefs, [key]: value };
    setPrefs(next);
    AsyncStorage.setItem(PREFS_KEY, JSON.stringify(next)).catch(() => undefined);
    if (isAuthenticated) {
      repositories.user
        .updateProfile({ notification_preferences: next } as Partial<User>)
        .then((updated) => {
          if (updated && typeof updated === 'object' && 'id' in updated) setUser(updated);
        })
        .catch(() => toast('Saved on this device only', 'error'));
    }
  };

  const version = Constants.expoConfig?.version ?? '—';

  return (
    <Screen header={<AppHeader variant="dark" title="Settings" />} bottomNav={false} scroll={false}>
      <ScrollView contentContainerStyle={styles.content} showsVerticalScrollIndicator={false}>
        <Text style={styles.section}>Appearance</Text>
        <AppearanceCard />

        <Text style={styles.section}>Notifications</Text>
        <View style={styles.card}>
          <View style={styles.row}>
            <View style={{ flex: 1 }}>
              <Text style={styles.rowLabel}>Order & ride updates</Text>
              <Text style={styles.rowHint}>Status changes for your orders and rides</Text>
            </View>
            <Switch
              value={prefs.order_updates}
              onValueChange={(v) => updatePref('order_updates', v)}
              accessibilityLabel="Order and ride updates"
            />
          </View>
          <View style={styles.row}>
            <View style={{ flex: 1 }}>
              <Text style={styles.rowLabel}>Offers & promotions</Text>
              <Text style={styles.rowHint}>Deals, coupons and new features</Text>
            </View>
            <Switch
              value={prefs.promotions}
              onValueChange={(v) => updatePref('promotions', v)}
              accessibilityLabel="Offers and promotions"
            />
          </View>
        </View>

        {isAuthenticated && locationEnabled && (
          <>
            <Text style={styles.section}>Privacy</Text>
            <View style={styles.card}>
              <View style={styles.row}>
                <View style={{ flex: 1 }}>
                  <Text style={styles.rowLabel}>Share live location during deliveries</Text>
                  <Text style={styles.rowHint}>
                    Your delivery partner or driver can find you while an order or ride is active. Stops when it ends.
                  </Text>
                </View>
                <Switch
                  value={locationConsent === true}
                  onValueChange={updateLocationConsent}
                  accessibilityLabel="Share live location during deliveries"
                />
              </View>
            </View>
          </>
        )}

        <Text style={styles.section}>General</Text>
        <View style={styles.card}>
          <NavRow icon={Languages} label="Language" value="English" />
          <NavRow icon={LifeBuoy} label="Help & support" onPress={() => router.push('/profile/help' as never)} />
        </View>

        <Text style={styles.section}>Legal</Text>
        <View style={styles.card}>
          <NavRow icon={FileText} label="Terms of Service" onPress={() => router.push('/profile/terms' as never)} />
          <NavRow icon={ShieldCheck} label="Privacy Policy" onPress={() => router.push('/profile/privacy' as never)} />
        </View>

        {isAuthenticated && (
          <>
            <Text style={styles.section}>Account</Text>
            <View style={styles.card}>
              <NavRow icon={Trash2} label="Delete account" danger onPress={() => setDeleteOpen(true)} />
            </View>
          </>
        )}

        <View style={styles.versionRow}>
          <Info size={14} color={fg(colors.neutral[400])} />
          <Text style={styles.version}>App version {version}</Text>
        </View>
      </ScrollView>

      <DeleteAccountSheet visible={deleteOpen} onClose={() => setDeleteOpen(false)} />
    </Screen>
  );
}

const styles = themedStyles({
  content: { padding: 16, paddingBottom: 40 },
  section: {
    marginTop: 14,
    marginBottom: 8,
    marginLeft: 4,
    fontSize: 12,
    fontWeight: '800',
    letterSpacing: 0.6,
    textTransform: 'uppercase',
    color: colors.neutral[500],
  },
  card: {
    backgroundColor: '#fff',
    borderRadius: 20,
    borderWidth: 1,
    borderColor: colors.neutral[100],
    overflow: 'hidden',
  },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    paddingHorizontal: 16,
    paddingVertical: 15,
    borderBottomWidth: StyleSheet.hairlineWidth,
    borderBottomColor: colors.neutral[100],
  },
  rowLabel: { flex: 1, fontSize: 14, fontWeight: '600', color: colors.ink[800] },
  rowHint: { marginTop: 2, fontSize: 12, color: colors.neutral[500] },
  rowValue: { fontSize: 13, fontWeight: '600', color: colors.neutral[500] },
  versionRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, marginTop: 24 },
  version: { fontSize: 12, color: colors.neutral[400] },
});
