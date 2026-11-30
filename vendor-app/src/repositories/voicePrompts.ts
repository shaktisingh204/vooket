/**
 * R4-6 voice prompts: the vendor app lets its user pick between the audio
 * clips the admin has uploaded for each lifecycle event. The pick is saved
 * locally so the app plays the chosen clip on that event's push.
 */
import * as SecureStore from 'expo-secure-store';
import { api } from '@/lib/api';

export type VoicePromptAudio = {
  id: number;
  event: string;
  audience: 'all' | 'vendor' | 'delivery_partner' | 'customer' | 'driver';
  locale: string | null;
  label: string;
  audio_url: string;
};

const PICKS_KEY = 'vooket.voicePrompts.picks.v1';

export async function listVoicePrompts(audience: 'vendor' | 'delivery_partner' | 'customer'): Promise<VoicePromptAudio[]> {
  try {
    const r = await api<{ audios: VoicePromptAudio[] }>(`/voice-prompts?audience=${audience}`);
    return r.audios ?? [];
  } catch {
    return [];
  }
}

/** Read the pick table ({event: audioId}) the picker UI maintains. */
export async function readPicks(): Promise<Record<string, number>> {
  try {
    const raw = await SecureStore.getItemAsync(PICKS_KEY);
    return raw ? (JSON.parse(raw) as Record<string, number>) : {};
  } catch {
    return {};
  }
}

export async function savePick(event: string, audioId: number): Promise<void> {
  const picks = await readPicks();
  picks[event] = audioId;
  await SecureStore.setItemAsync(PICKS_KEY, JSON.stringify(picks));
}
