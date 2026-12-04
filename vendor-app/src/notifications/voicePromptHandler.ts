/**
 * R4-6 voice prompts: when a push arrives with `data.event`, play the audio
 * clip the vendor picked for that event (see the voice-prompts picker screen).
 * The clip lookup uses the cached voice-prompts list so we never hit the
 * network on the notification-received hot path.
 */
import * as Notifications from 'expo-notifications';
import { Audio } from 'expo-av';
import { listVoicePrompts, readPicks, type VoicePromptAudio } from '@/repositories/voicePrompts';

const AUDIENCE = 'vendor' as const;
const DEBOUNCE_MS = 2000;

let cache: VoicePromptAudio[] | null = null;
let cachedAt = 0;
const CACHE_TTL_MS = 60_000;
let lastPlayedAt = 0;
let activeSound: Audio.Sound | null = null;

async function loadPrompts(): Promise<VoicePromptAudio[]> {
  const now = Date.now();
  if (cache && now - cachedAt < CACHE_TTL_MS) return cache;
  cache = await listVoicePrompts(AUDIENCE);
  cachedAt = now;
  return cache;
}

async function playPromptFor(event: string): Promise<void> {
  const now = Date.now();
  if (now - lastPlayedAt < DEBOUNCE_MS) return;
  lastPlayedAt = now;

  try {
    const [prompts, picks] = await Promise.all([loadPrompts(), readPicks()]);
    const pickedId = picks[event];
    // Fall back to the first active clip the admin uploaded when the user
    // has not picked one yet, so the feature is useful out of the box.
    const chosen =
      prompts.find((p) => pickedId !== undefined && p.id === pickedId && p.event === event) ??
      prompts.find((p) => p.event === event);
    if (!chosen) return;

    if (activeSound) {
      await activeSound.unloadAsync().catch(() => undefined);
      activeSound = null;
    }
    const { sound } = await Audio.Sound.createAsync({ uri: chosen.audio_url });
    activeSound = sound;
    sound.setOnPlaybackStatusUpdate((status) => {
      if ('didJustFinish' in status && status.didJustFinish) {
        sound.unloadAsync().catch(() => undefined);
        if (activeSound === sound) activeSound = null;
      }
    });
    await sound.playAsync();
  } catch {
    // Playback is best-effort; the system push already made its own sound.
  }
}

/**
 * Subscribe to `Notifications.addNotificationReceivedListener` and play the
 * picked voice prompt for the lifecycle event the push carries. Returns a
 * cleanup function that removes the listener.
 */
export function registerVoicePromptHandler(): () => void {
  const subscription = Notifications.addNotificationReceivedListener((notification) => {
    const data = (notification.request?.content?.data ?? {}) as Record<string, unknown>;
    const event = typeof data.event === 'string' ? data.event : null;
    if (!event) return;
    void playPromptFor(event);
  });

  return () => {
    subscription.remove();
    if (activeSound) {
      activeSound.unloadAsync().catch(() => undefined);
      activeSound = null;
    }
  };
}
