/**
 * R4-6 voice prompts: delivery partner picks between the alternative clips the
 * admin uploaded for each lifecycle event (new offer, picked up, delivered…).
 * The pick persists per device via SecureStore so the push handler can look it
 * up when a notification arrives.
 */
import * as SecureStore from 'expo-secure-store';
import { api, queryString } from './client';

export type VoicePromptAudio = {
  id: number;
  event: string;
  audience: 'all' | 'vendor' | 'delivery_partner' | 'customer' | 'driver';
  locale: string | null;
  label: string;
  audio_url: string;
};

const PICKS_KEY = 'vooket.voicePrompts.picks.v1';

export async function listVoicePrompts(audience: 'delivery_partner' | 'driver'): Promise<VoicePromptAudio[]> {
  try {
    const r = await api<{ audios: VoicePromptAudio[] }>(`/voice-prompts${queryString({ audience })}`);
    return r.audios ?? [];
  } catch {
    return [];
  }
}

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
