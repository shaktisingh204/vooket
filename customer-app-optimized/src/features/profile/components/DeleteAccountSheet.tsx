import { useState } from 'react';
import { useRouter } from 'expo-router';
import { ActivityIndicator, Pressable, Text, TextInput, View } from 'react-native';
import { Check } from 'lucide-react-native';
import { BottomSheet } from '@/shared/components/ui/BottomSheet';
import { useAuthStore } from '@/features/auth/store/authStore';
import { toast } from '@/shared/stores/toastStore';
import { colors } from '@/shared/theme';
import { deleteAccount } from '@/features/profile/services/accountApi';
import { fg, themedStyles } from '@/shared/theme/adapt';

const REASONS = [
  "I don't use the app anymore",
  'Privacy concerns',
  'I have another account',
  'Problems with orders or rides',
  'Other',
];

/**
 * Permanent account deletion (App Store / Play requirement). The customer picks
 * an optional reason, confirms they understand, and the account is deleted via
 * `DELETE /profile`; the local session is then cleared.
 */
export function DeleteAccountSheet({ visible, onClose }: { visible: boolean; onClose: () => void }) {
  const router = useRouter();
  const logout = useAuthStore((s) => s.logout);
  const [reason, setReason] = useState<string | null>(null);
  const [details, setDetails] = useState('');
  const [acknowledged, setAcknowledged] = useState(false);
  const [pending, setPending] = useState(false);

  const close = () => {
    if (pending) return;
    setReason(null);
    setDetails('');
    setAcknowledged(false);
    onClose();
  };

  const submit = async () => {
    if (!acknowledged || pending) return;
    setPending(true);
    const fullReason = [reason, details.trim()].filter(Boolean).join(' — ');
    try {
      await deleteAccount(fullReason || undefined);
    } catch (error) {
      setPending(false);
      toast(error instanceof Error ? error.message : "Couldn't delete your account", 'error');
      return;
    }
    // Tokens are already revoked server side; clear the local session.
    await logout();
    setPending(false);
    onClose();
    toast('Your account has been deleted');
    router.replace('/' as never);
  };

  return (
    <BottomSheet title="Delete account?" visible={visible} onClose={close} scrollable>
      <Text style={styles.desc}>
        Your profile, saved addresses and personal details will be permanently removed and you will be signed out on
        all devices. Records we must keep by law (such as invoices and payments) are retained without your personal
        details. This cannot be undone.
      </Text>

      <Text style={styles.label}>Why are you leaving? (optional)</Text>
      <View style={styles.reasons}>
        {REASONS.map((r) => {
          const active = reason === r;
          return (
            <Pressable
              key={r}
              style={[styles.chip, active && styles.chipActive]}
              onPress={() => setReason(active ? null : r)}
              accessibilityRole="radio"
              accessibilityState={{ selected: active }}
            >
              <Text style={[styles.chipText, active && styles.chipTextActive]}>{r}</Text>
            </Pressable>
          );
        })}
      </View>
      <TextInput
        value={details}
        onChangeText={setDetails}
        placeholder="Tell us more (optional)"
        placeholderTextColor={fg(colors.neutral[400])}
        style={styles.input}
        multiline
        maxLength={500}
      />

      <Pressable
        style={styles.ackRow}
        onPress={() => setAcknowledged((v) => !v)}
        accessibilityRole="checkbox"
        accessibilityState={{ checked: acknowledged }}
      >
        <View style={[styles.box, acknowledged && styles.boxOn]}>
          {acknowledged && <Check size={14} color={fg('#fff')} />}
        </View>
        <Text style={styles.ackText}>I understand my account will be permanently deleted.</Text>
      </Pressable>

      <View style={styles.actions}>
        <Pressable style={[styles.btn, styles.cancel]} onPress={close} disabled={pending}>
          <Text style={styles.cancelText}>Cancel</Text>
        </Pressable>
        <Pressable
          style={[styles.btn, styles.danger, (!acknowledged || pending) && { opacity: 0.5 }]}
          onPress={submit}
          disabled={!acknowledged || pending}
        >
          {pending ? <ActivityIndicator color={fg('#fff')} size="small" /> : <Text style={styles.dangerText}>Delete permanently</Text>}
        </Pressable>
      </View>
    </BottomSheet>
  );
}

const styles = themedStyles({
  desc: { fontSize: 14, lineHeight: 21, color: colors.neutral[500] },
  label: { marginTop: 16, marginBottom: 8, fontSize: 13, fontWeight: '700', color: colors.ink[800] },
  reasons: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  chip: {
    borderRadius: 999,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    paddingHorizontal: 12,
    paddingVertical: 7,
  },
  chipActive: { borderColor: colors.danger, backgroundColor: '#fef2f2' },
  chipText: { fontSize: 13, color: colors.ink[800] },
  chipTextActive: { color: colors.danger, fontWeight: '700' },
  input: {
    marginTop: 12,
    minHeight: 70,
    borderRadius: 14,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    paddingHorizontal: 14,
    paddingVertical: 10,
    fontSize: 14,
    color: colors.ink[900],
    textAlignVertical: 'top',
  },
  ackRow: { flexDirection: 'row', alignItems: 'center', gap: 10, marginTop: 16 },
  box: {
    width: 22,
    height: 22,
    borderRadius: 6,
    borderWidth: 1.5,
    borderColor: colors.neutral[300],
    alignItems: 'center',
    justifyContent: 'center',
  },
  boxOn: { backgroundColor: colors.danger, borderColor: colors.danger },
  ackText: { flex: 1, fontSize: 13, color: colors.ink[800] },
  actions: { flexDirection: 'row', gap: 10, marginTop: 18 },
  btn: { flex: 1, borderRadius: 999, alignItems: 'center', justifyContent: 'center', paddingVertical: 13, minHeight: 46 },
  cancel: { borderWidth: 1, borderColor: colors.neutral[200] },
  cancelText: { fontSize: 14, fontWeight: '700', color: colors.ink[800] },
  danger: { backgroundColor: colors.danger },
  dangerText: { fontSize: 14, fontWeight: '800', color: '#fff' },
});
