/**
 * AI assistant chat (contract C12: POST /ai/assistant {message, context?}).
 *
 * Renders the assistant's reply plus any item cards (with add-to-cart) and
 * action buttons (open store, search, reorder…). Supports recipe-to-grocery
 * prompts ("ingredients for paneer butter masala") through the suggested
 * prompt chips. When the endpoint is missing or switched off the screen shows
 * a friendly unavailable state instead of an error.
 */
import { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, Text, TextInput, View } from 'react-native';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import {
  ChevronRight,
  Mic,
  SendHorizontal,
  Sparkles,
  Store as StoreIcon,
  UtensilsCrossed,
  Volume2,
  VolumeX,
} from 'lucide-react-native';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { EmptyState } from '@/shared/components/ui/primitives';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { AddToCartControl } from '@/shared/components/product/AddToCart';
import { useAuthStore } from '@/features/auth/store/authStore';
import { carryProduct } from '@/shared/utils/routeState';
import { formatCurrency } from '@/shared/utils/utils';
import { colors } from '@/shared/theme';
import { aiApi, isAiAvailable, type AiAction, type AiItem, type AiRecipeBreakdown } from '../api';
import { trackAiEvent } from '../tracker';
import { useAiAvailable, useRunAiAction } from '../components/AiSurfaces';
import { VoiceListeningSheet } from '../components/VoiceListening';
import { speak, stopSpeaking, useVoiceInput } from '../voice';
import { fg, themedStyles } from '@/shared/theme/adapt';

interface ChatMessage {
  id: string;
  role: 'user' | 'assistant';
  text: string;
  items?: AiItem[];
  actions?: AiAction[];
  recipe?: AiRecipeBreakdown | null;
  error?: boolean;
}

const PROMPTS: Record<string, string[]> = {
  grocery: [
    'Ingredients for paneer butter masala for 4',
    'What am I running low on?',
    'Healthy breakfast essentials for the week',
    'Party snacks for 10 people',
  ],
  food: [
    'Suggest something spicy for dinner',
    'Healthy lunch under ₹250',
    'What did I order last time?',
    'Best biryani near me',
  ],
  general: [
    'Ingredients for chicken biryani',
    'Suggest a quick dinner',
    'What am I running low on?',
    'Book a ride to my saved places',
  ],
};

let seq = 0;
const nextId = () => `m${Date.now()}-${seq++}`;

export default function AssistantScreen() {
  const params = useLocalSearchParams<{ context?: string; q?: string; voice?: string }>();
  const context = params.context === 'food' || params.context === 'grocery' || params.context === 'rides'
    ? params.context
    : 'general';
  const router = useRouter();
  const insets = useSafeAreaInsets();
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const available = useAiAvailable('assistant');
  const runAction = useRunAiAction();

  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [input, setInput] = useState('');
  const [sending, setSending] = useState(false);
  const scrollRef = useRef<ScrollView>(null);
  const autoSent = useRef(false);
  // Voice assistant (§7.1): replies are read aloud after a spoken question,
  // or always once the customer turns the speaker on.
  const [speakReplies, setSpeakReplies] = useState(params.voice === '1');
  const [speakingId, setSpeakingId] = useState<string | null>(null);

  const readAloud = (id: string, text: string) => {
    if (speak(text, { onDone: () => setSpeakingId((current) => (current === id ? null : current)) })) {
      setSpeakingId(id);
    }
  };

  const toggleSpeaker = () => {
    if (speakReplies) {
      stopSpeaking();
      setSpeakingId(null);
    }
    setSpeakReplies((on) => !on);
  };

  const voice = useVoiceInput({ onFinal: (text) => void send(text, { viaVoice: true }) });

  useEffect(() => () => stopSpeaking(), []);

  const send = async (raw: string, options: { viaVoice?: boolean } = {}) => {
    const text = raw.trim();
    if (!text || sending) return;
    stopSpeaking();
    setSpeakingId(null);
    setInput('');
    setMessages((m) => [...m, { id: nextId(), role: 'user', text }]);
    setSending(true);
    trackAiEvent('search', 'search', null, { query: text, source: 'assistant', vertical: context });
    try {
      const reply = await aiApi.assistant(text, context);
      if (!reply) {
        // Endpoint missing / disabled — the unavailable state takes over.
        return;
      }
      const replyId = nextId();
      const replyText = reply.reply || (reply.items.length ? 'Here is what I found:' : "I couldn't find anything for that.");
      setMessages((m) => [
        ...m,
        {
          id: replyId,
          role: 'assistant',
          text: replyText,
          items: reply.items,
          actions: reply.actions,
          recipe: reply.recipe,
        },
      ]);
      if (options.viaVoice || speakReplies) readAloud(replyId, replyText);
    } catch (error) {
      setMessages((m) => [
        ...m,
        {
          id: nextId(),
          role: 'assistant',
          text: error instanceof Error && error.message ? error.message : 'Something went wrong. Please try again.',
          error: true,
        },
      ]);
    } finally {
      setSending(false);
    }
  };

  // A prompt handed over from a suggestion card / search is sent once.
  useEffect(() => {
    if (autoSent.current || !params.q || !isAuthenticated || !isAiAvailable('assistant')) return;
    autoSent.current = true;
    void send(String(params.q));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [params.q, isAuthenticated]);

  // Opened from a voice entry point (?voice=1): start listening once.
  const voiceStarted = useRef(false);
  useEffect(() => {
    if (params.voice !== '1' || params.q || voiceStarted.current || !isAuthenticated || !isAiAvailable('assistant')) return;
    voiceStarted.current = true;
    void voice.start();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [params.voice, params.q, isAuthenticated]);

  useEffect(() => {
    const t = setTimeout(() => scrollRef.current?.scrollToEnd({ animated: true }), 50);
    return () => clearTimeout(t);
  }, [messages.length, sending]);

  const onAction = (action: AiAction, items: AiItem[] = []) => {
    if (runAction(action, items)) return;
    if (action.query) void send(action.query);
  };

  const header = <AppHeader variant="dark" title="Vooket AI" />;

  if (!isAuthenticated) {
    return (
      <Screen header={header} bottomNav={false}>
        <EmptyState
          title="Sign in to chat with Vooket AI"
          message="The assistant uses your orders and preferences to help you."
          actionLabel="Sign in"
          onAction={() => router.push('/auth/login' as never)}
        />
      </Screen>
    );
  }

  if (!available) {
    return (
      <Screen header={header} bottomNav={false}>
        <EmptyState
          title="AI assistant isn't available right now"
          message="Please check back soon. You can still search and browse as usual."
          actionLabel="Go to search"
          onAction={() => router.replace(`/search?type=${context === 'grocery' ? 'grocery' : 'food'}` as never)}
        />
      </Screen>
    );
  }

  const prompts = PROMPTS[context] ?? PROMPTS.general;

  return (
    <Screen header={header} bottomNav={false} scroll={false} padded={false} background="#fff">
      <ScrollView
        ref={scrollRef}
        style={styles.flex}
        contentContainerStyle={styles.thread}
        keyboardShouldPersistTaps="handled"
      >
        {messages.length === 0 && (
          <View style={styles.intro}>
            <View style={styles.introIcon}>
              <Sparkles size={22} color={fg('#fff')} />
            </View>
            <Text style={styles.introTitle}>How can I help?</Text>
            <Text style={styles.introText}>
              Ask for dish ideas, turn a recipe into a grocery list, or find what you are running low on. Tap the
              mic to talk: I will read my answers back to you.
            </Text>
            <View style={styles.promptList}>
              {prompts.map((p) => (
                <Pressable key={p} onPress={() => void send(p)} style={styles.prompt} accessibilityRole="button">
                  <Text style={styles.promptText}>{p}</Text>
                  <ChevronRight size={14} color={fg(colors.neutral[400])} />
                </Pressable>
              ))}
            </View>
          </View>
        )}

        {messages.map((msg) => (
          <View key={msg.id} style={msg.role === 'user' ? styles.rowUser : styles.rowBot}>
            <View
              style={[
                styles.bubble,
                msg.role === 'user' ? styles.bubbleUser : styles.bubbleBot,
                msg.error && styles.bubbleError,
              ]}
            >
              <Text style={msg.role === 'user' ? styles.textUser : styles.textBot}>{msg.text}</Text>
            </View>
            {msg.role === 'assistant' && !msg.error ? (
              <Pressable
                onPress={() => {
                  if (speakingId === msg.id) {
                    stopSpeaking();
                    setSpeakingId(null);
                  } else {
                    readAloud(msg.id, msg.text);
                  }
                }}
                hitSlop={8}
                style={styles.listenBtn}
                accessibilityRole="button"
                accessibilityLabel={speakingId === msg.id ? 'Stop reading aloud' : 'Read this reply aloud'}
              >
                {speakingId === msg.id ? (
                  <VolumeX size={14} color={fg(colors.brand[700])} />
                ) : (
                  <Volume2 size={14} color={fg(colors.neutral[500])} />
                )}
                <Text style={styles.listenText}>{speakingId === msg.id ? 'Stop' : 'Listen'}</Text>
              </Pressable>
            ) : null}

            {msg.recipe ? <RecipeBreakdown recipe={msg.recipe} /> : null}

            {msg.items && msg.items.length > 0 ? (
              <View style={styles.items}>
                {msg.items.map((item) => (
                  <AssistantItemCard key={item.key} item={item} />
                ))}
              </View>
            ) : null}

            {msg.actions && msg.actions.length > 0 ? (
              <View style={styles.actions}>
                {msg.actions.map((a) => (
                  <Pressable key={a.key} onPress={() => onAction(a, msg.items)} style={styles.actionBtn} accessibilityRole="button">
                    <Text style={styles.actionText} numberOfLines={1}>
                      {a.label}
                    </Text>
                  </Pressable>
                ))}
              </View>
            ) : null}
          </View>
        ))}

        {sending && (
          <View style={styles.rowBot}>
            <View style={[styles.bubble, styles.bubbleBot, styles.typing]}>
              <ActivityIndicator size="small" color={fg(colors.brand[600])} />
              <Text style={styles.textBot}>Thinking…</Text>
            </View>
          </View>
        )}
      </ScrollView>

      <View style={[styles.composer, { paddingBottom: Math.max(insets.bottom, 10) }]}>
        <Pressable
          onPress={toggleSpeaker}
          style={[styles.iconBtn, speakReplies && styles.iconBtnOn]}
          accessibilityRole="switch"
          accessibilityState={{ checked: speakReplies }}
          accessibilityLabel="Read replies aloud"
        >
          {speakReplies ? <Volume2 size={18} color={fg('#fff')} /> : <VolumeX size={18} color={fg(colors.neutral[500])} />}
        </Pressable>
        <TextInput
          value={input}
          onChangeText={setInput}
          placeholder="Ask Vooket AI…"
          placeholderTextColor={fg(colors.neutral[400])}
          style={styles.input}
          multiline
          maxLength={1000}
          returnKeyType="send"
          blurOnSubmit
          onSubmitEditing={() => void send(input)}
          accessibilityLabel="Message"
        />
        {input.trim() ? (
          <Pressable
            onPress={() => void send(input)}
            disabled={sending}
            style={[styles.sendBtn, sending && styles.sendBtnOff]}
            accessibilityRole="button"
            accessibilityLabel="Send"
          >
            <SendHorizontal size={18} color={fg('#fff')} />
          </Pressable>
        ) : (
          <Pressable
            onPress={() => void voice.start()}
            disabled={sending}
            style={[styles.sendBtn, sending && styles.sendBtnOff]}
            accessibilityRole="button"
            accessibilityLabel="Ask by voice"
          >
            <Mic size={18} color={fg('#fff')} />
          </Pressable>
        )}
      </View>
      <VoiceListeningSheet
        visible={voice.listening}
        transcript={voice.transcript}
        hint="Try “ingredients for paneer butter masala”"
        onDone={voice.stop}
        onCancel={voice.cancel}
      />
    </Screen>
  );
}

/** Recipe-to-grocery: every ingredient, with the ones not in stock struck through. */
function RecipeBreakdown({ recipe }: { recipe: AiRecipeBreakdown }) {
  const missing = new Set(recipe.missing);
  return (
    <View style={styles.recipe} accessibilityRole="summary">
      <Text style={styles.recipeTitle}>
        {recipe.dish ? `Shopping list for ${recipe.dish}` : 'Your shopping list'}
      </Text>
      <View style={styles.recipeChips}>
        {recipe.ingredients.map((ingredient) => {
          const isMissing = missing.has(ingredient);
          return (
            <View
              key={ingredient}
              style={[styles.recipeChip, isMissing && styles.recipeChipMissing]}
              accessibilityLabel={isMissing ? `${ingredient}, not available right now` : ingredient}
            >
              <Text style={[styles.recipeChipText, isMissing && styles.recipeChipTextMissing]}>{ingredient}</Text>
            </View>
          );
        })}
      </View>
      {recipe.missing.length > 0 ? (
        <Text style={styles.recipeNote}>Struck-through items are not available near you right now.</Text>
      ) : null}
    </View>
  );
}

function AssistantItemCard({ item }: { item: AiItem }) {
  const router = useRouter();

  if (item.kind === 'product') {
    const p = item.product;
    const service = p.type === 'food' ? 'food' : 'grocery';
    const open = () => {
      carryProduct(p, service);
      router.push(`/product/${p.id}?service=${service}` as never);
    };
    return (
      <View style={styles.itemCard}>
        <Pressable onPress={open} style={styles.itemMain}>
          <ProductImage src={p.image} style={styles.itemImg} />
          <View style={styles.itemText}>
            <Text style={styles.itemName} numberOfLines={2}>
              {p.name}
            </Text>
            <Text style={styles.itemMeta} numberOfLines={1}>
              {[formatCurrency(p.price), p.unit_label].filter(Boolean).join(' · ')}
            </Text>
            {item.reason ? (
              <Text style={styles.itemReason} numberOfLines={1}>
                {item.reason}
              </Text>
            ) : null}
          </View>
        </Pressable>
        {p.is_available === false ? (
          <Text style={styles.soldOut}>Out of stock</Text>
        ) : (
          <AddToCartControl productId={p.id} type={service} size="sm" product={p} />
        )}
      </View>
    );
  }

  const isRestaurant = item.kind === 'restaurant';
  const entity = isRestaurant ? item.restaurant : item.store;
  const image = isRestaurant ? item.restaurant.cover_image ?? item.restaurant.logo : item.store.logo ?? null;
  const route = isRestaurant ? `/restaurant/${entity.id}` : `/store/${entity.id}`;
  const subtitle = isRestaurant ? item.restaurant.cuisine_type : item.store.address;

  return (
    <Pressable onPress={() => router.push(route as never)} style={styles.itemCard} accessibilityRole="button">
      <View style={styles.itemMain}>
        {image ? (
          <ProductImage src={image} style={styles.itemImg} />
        ) : (
          <View style={[styles.itemImg, styles.itemIcon]}>
            {isRestaurant ? (
              <UtensilsCrossed size={18} color={fg(colors.neutral[500])} />
            ) : (
              <StoreIcon size={18} color={fg(colors.neutral[500])} />
            )}
          </View>
        )}
        <View style={styles.itemText}>
          <Text style={styles.itemName} numberOfLines={1}>
            {entity.name}
          </Text>
          {subtitle ? (
            <Text style={styles.itemMeta} numberOfLines={1}>
              {subtitle}
            </Text>
          ) : null}
          {item.reason ? (
            <Text style={styles.itemReason} numberOfLines={1}>
              {item.reason}
            </Text>
          ) : null}
        </View>
      </View>
      <Text style={styles.openText}>{isRestaurant ? 'Open restaurant' : 'Open store'}</Text>
    </Pressable>
  );
}

const styles = themedStyles({
  flex: { flex: 1 },
  thread: { padding: 16, gap: 14, paddingBottom: 24 },
  intro: { alignItems: 'center', gap: 8, paddingTop: 16 },
  introIcon: {
    width: 48,
    height: 48,
    borderRadius: 24,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.brand[600],
  },
  introTitle: { fontFamily: 'Outfit_800ExtraBold', fontSize: 20, color: colors.ink[900] },
  introText: {
    fontFamily: 'Outfit_400Regular',
    fontSize: 13,
    color: colors.neutral[500],
    textAlign: 'center',
    paddingHorizontal: 12,
  },
  promptList: { alignSelf: 'stretch', gap: 8, marginTop: 12 },
  prompt: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    paddingHorizontal: 14,
    paddingVertical: 12,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.ink[100],
    backgroundColor: colors.ink[50],
  },
  promptText: { flex: 1, fontFamily: 'Outfit_600SemiBold', fontSize: 13, color: colors.ink[800] },
  rowUser: { alignItems: 'flex-end', gap: 8 },
  rowBot: { alignItems: 'flex-start', gap: 8 },
  bubble: { maxWidth: '86%', paddingHorizontal: 14, paddingVertical: 10, borderRadius: 16 },
  bubbleUser: { backgroundColor: colors.brand[600], borderBottomRightRadius: 4 },
  bubbleBot: { backgroundColor: colors.ink[50], borderBottomLeftRadius: 4 },
  bubbleError: { backgroundColor: '#fef2f2' },
  typing: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  textUser: { fontFamily: 'Outfit_400Regular', fontSize: 14, color: '#fff' },
  textBot: { fontFamily: 'Outfit_400Regular', fontSize: 14, color: colors.ink[900] },
  items: { alignSelf: 'stretch', gap: 8 },
  itemCard: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    padding: 10,
    borderRadius: 14,
    borderWidth: 1,
    borderColor: colors.ink[100],
    backgroundColor: '#fff',
  },
  itemMain: { flex: 1, minWidth: 0, flexDirection: 'row', alignItems: 'center', gap: 10 },
  itemImg: { width: 52, height: 52, borderRadius: 10 },
  itemIcon: { alignItems: 'center', justifyContent: 'center', backgroundColor: colors.ink[50] },
  itemText: { flex: 1, minWidth: 0, gap: 2 },
  itemName: { fontFamily: 'Outfit_700Bold', fontSize: 13, color: colors.ink[900] },
  itemMeta: { fontFamily: 'Outfit_400Regular', fontSize: 12, color: colors.neutral[500] },
  itemReason: { fontFamily: 'Outfit_400Regular', fontSize: 11, color: colors.brand[700] },
  soldOut: { fontFamily: 'Outfit_600SemiBold', fontSize: 12, color: colors.danger },
  openText: { fontFamily: 'Outfit_700Bold', fontSize: 12, color: colors.brand[600] },
  actions: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  recipe: {
    alignSelf: 'stretch',
    gap: 8,
    padding: 12,
    borderRadius: 14,
    borderWidth: 1,
    borderColor: colors.ink[100],
    backgroundColor: '#fff',
  },
  recipeTitle: { fontFamily: 'Outfit_700Bold', fontSize: 13, color: colors.ink[900] },
  recipeChips: { flexDirection: 'row', flexWrap: 'wrap', gap: 6 },
  recipeChip: { paddingHorizontal: 10, paddingVertical: 4, borderRadius: 999, backgroundColor: colors.brand[50] },
  recipeChipMissing: { backgroundColor: colors.ink[50] },
  recipeChipText: { fontFamily: 'Outfit_600SemiBold', fontSize: 12, color: colors.brand[700] },
  recipeChipTextMissing: { color: colors.neutral[500], textDecorationLine: 'line-through' },
  recipeNote: { fontFamily: 'Outfit_400Regular', fontSize: 11, color: colors.neutral[500] },
  actionBtn: {
    paddingHorizontal: 12,
    paddingVertical: 8,
    borderRadius: 999,
    borderWidth: 1,
    borderColor: colors.brand[200],
    backgroundColor: colors.brand[50],
    maxWidth: 260,
  },
  actionText: { fontFamily: 'Outfit_700Bold', fontSize: 12, color: colors.brand[700] },
  composer: {
    flexDirection: 'row',
    alignItems: 'flex-end',
    gap: 8,
    paddingHorizontal: 12,
    paddingTop: 10,
    borderTopWidth: 1,
    borderTopColor: colors.ink[100],
    backgroundColor: '#fff',
  },
  input: {
    flex: 1,
    minHeight: 42,
    maxHeight: 120,
    paddingHorizontal: 14,
    paddingTop: 11,
    paddingBottom: 11,
    borderRadius: 21,
    backgroundColor: colors.ink[50],
    fontFamily: 'Outfit_400Regular',
    fontSize: 14,
    color: colors.ink[900],
  },
  sendBtn: {
    width: 42,
    height: 42,
    borderRadius: 21,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.brand[600],
  },
  sendBtnOff: { opacity: 0.4 },
  iconBtn: {
    width: 42,
    height: 42,
    borderRadius: 21,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.ink[50],
  },
  iconBtnOn: { backgroundColor: colors.brand[600] },
  listenBtn: { flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 4 },
  listenText: { fontFamily: 'Outfit_600SemiBold', fontSize: 11, color: colors.neutral[500] },
});
