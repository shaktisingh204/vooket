import { Pressable, Text, View } from 'react-native';
import { useRouter } from 'expo-router';
import { ChevronRight, Headset, Sparkles } from 'lucide-react-native';
import { BottomSheet } from '@/shared/components/ui/BottomSheet';
import { useAuthStore } from '@/features/auth/store/authStore';
import { colors } from '@/shared/theme';
import { bg, fg, themedStyles } from '@/shared/theme/adapt';

/**
 * The home header's Help entry: two clear choices.
 *
 * - "Chat with AI assistant (instant)" opens the existing assistant chat.
 * - "Talk to a human" opens Help & support (support tickets, help with an
 *   order or ride, email and call).
 */
export function HelpSheet({
  visible,
  onClose,
  context = 'general',
}: {
  visible: boolean;
  onClose: () => void;
  /** Which assistant prompts to start with. */
  context?: 'food' | 'grocery' | 'rides' | 'general';
}) {
  const router = useRouter();
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);

  /** The assistant needs an account; Help & support also serves guests. */
  const go = (path: string, needsAccount: boolean) => {
    onClose();
    // A guest signs in first and AuthPage's `?redirect=` brings them back to
    // the help option they chose.
    router.push(
      (needsAccount && !isAuthenticated ? `/auth/login?redirect=${encodeURIComponent(path)}` : path) as never
    );
  };

  return (
    <BottomSheet visible={visible} onClose={onClose} title="Help" subtitle="How would you like to get help?">
      <View style={styles.list}>
        <Pressable
          style={({ pressed }) => [styles.option, pressed && styles.pressed]}
          onPress={() => go(`/assistant?context=${context}`, true)}
          accessibilityRole="button"
          accessibilityLabel="Chat with AI assistant (instant)"
        >
          <View style={[styles.icon, { backgroundColor: bg(colors.brand[50]) }]}>
            <Sparkles size={22} color={fg(colors.brand[600])} />
          </View>
          <View style={styles.copy}>
            <Text style={styles.title}>Chat with AI assistant (instant)</Text>
            <Text style={styles.desc}>Quick answers about orders, rides, refunds and more.</Text>
          </View>
          <ChevronRight size={18} color={fg(colors.neutral[300])} />
        </Pressable>

        <Pressable
          style={({ pressed }) => [styles.option, pressed && styles.pressed]}
          onPress={() => go('/profile/help', false)}
          accessibilityRole="button"
          accessibilityLabel="Talk to a human"
        >
          <View style={[styles.icon, { backgroundColor: bg(colors.food[50]) }]}>
            <Headset size={22} color={fg(colors.food[600])} />
          </View>
          <View style={styles.copy}>
            <Text style={styles.title}>Talk to a human</Text>
            <Text style={styles.desc}>Raise a support ticket, chat with our team, email or call us.</Text>
          </View>
          <ChevronRight size={18} color={fg(colors.neutral[300])} />
        </Pressable>
      </View>
    </BottomSheet>
  );
}

const styles = themedStyles({
  list: {
    gap: 10,
    paddingBottom: 8,
  },
  option: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    padding: 14,
    borderRadius: 16,
    borderWidth: 1,
    borderColor: colors.neutral[100],
    backgroundColor: '#fff',
  },
  pressed: {
    opacity: 0.85,
  },
  icon: {
    width: 44,
    height: 44,
    borderRadius: 22,
    alignItems: 'center',
    justifyContent: 'center',
  },
  copy: {
    flex: 1,
    minWidth: 0,
    gap: 2,
  },
  title: {
    fontSize: 15,
    fontWeight: '800',
    color: colors.ink[900],
  },
  desc: {
    fontSize: 12,
    lineHeight: 17,
    color: colors.neutral[500],
  },
});
