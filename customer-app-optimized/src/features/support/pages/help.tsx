import { useRouter } from 'expo-router';
import { Linking, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { ChevronRight, FileText, Mail, Package, Phone, ShieldCheck, Ticket } from 'lucide-react-native';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { useAuthStore } from '@/features/auth/store/authStore';
import { toast } from '@/shared/stores/toastStore';
import { colors } from '@/shared/theme';
import { SUPPORT_EMAIL, SUPPORT_PHONE } from '@/features/profile/constants/legal';
import { fg, themedStyles } from '@/shared/theme/adapt';

const FAQ = [
  {
    q: 'How do I report a problem with an order or ride?',
    a: 'Open the order or ride from your history and tap Help. You can attach photos and request a refund there.',
  },
  {
    q: 'When will I get my refund?',
    a: 'Approved refunds go to your wallet instantly, or to the original payment method in 5–7 working days.',
  },
  {
    q: 'How do I delete my account?',
    a: 'Go to Profile → Settings → Delete account.',
  },
];

function Row({ icon: Icon, label, onPress }: { icon: typeof Mail; label: string; onPress: () => void }) {
  return (
    <Pressable style={styles.row} onPress={onPress} accessibilityRole="button">
      <Icon size={20} color={fg(colors.neutral[500])} />
      <Text style={styles.rowLabel}>{label}</Text>
      <ChevronRight size={16} color={fg(colors.neutral[300])} />
    </Pressable>
  );
}

/** General help entry point: tickets, how to raise an issue, contact, FAQs. */
export default function HelpScreen() {
  const router = useRouter();
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);

  const open = (url: string) => Linking.openURL(url).catch(() => toast("Couldn't open that link", 'error'));

  return (
    <Screen header={<AppHeader variant="dark" title="Help & support" />} bottomNav={false} scroll={false}>
      <ScrollView contentContainerStyle={styles.content} showsVerticalScrollIndicator={false}>
        <View style={styles.card}>
          {isAuthenticated && (
            <Row icon={Ticket} label="My support tickets" onPress={() => router.push('/profile/tickets' as never)} />
          )}
          <Row icon={Package} label="Get help with an order or ride" onPress={() => router.push('/orders' as never)} />
          <Row icon={Mail} label={`Email ${SUPPORT_EMAIL}`} onPress={() => open(`mailto:${SUPPORT_EMAIL}`)} />
          {SUPPORT_PHONE ? (
            <Row icon={Phone} label={`Call ${SUPPORT_PHONE}`} onPress={() => open(`tel:${SUPPORT_PHONE}`)} />
          ) : null}
        </View>

        <Text style={styles.section}>Frequently asked questions</Text>
        <View style={styles.card}>
          {FAQ.map((item) => (
            <View key={item.q} style={styles.faq}>
              <Text style={styles.q}>{item.q}</Text>
              <Text style={styles.a}>{item.a}</Text>
            </View>
          ))}
        </View>

        <View style={[styles.card, { marginTop: 14 }]}>
          <Row icon={FileText} label="Terms of Service" onPress={() => router.push('/profile/terms' as never)} />
          <Row icon={ShieldCheck} label="Privacy Policy" onPress={() => router.push('/profile/privacy' as never)} />
        </View>
      </ScrollView>
    </Screen>
  );
}

const styles = themedStyles({
  content: { padding: 16, paddingBottom: 40 },
  section: {
    marginTop: 18,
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
  faq: {
    paddingHorizontal: 16,
    paddingVertical: 14,
    borderBottomWidth: StyleSheet.hairlineWidth,
    borderBottomColor: colors.neutral[100],
    gap: 4,
  },
  q: { fontSize: 14, fontWeight: '700', color: colors.ink[900] },
  a: { fontSize: 13, lineHeight: 19, color: colors.neutral[500] },
});
