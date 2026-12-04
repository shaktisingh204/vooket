/**
 * R4-6 voice prompts (customer audience). Port of
 * vendor-app/src/repositories/voicePrompts.ts: list the clips an admin has
 * uploaded for each lifecycle event, and keep the customer's per-event pick
 * in SecureStore so the push handler can play the chosen clip.
 */
import * as SecureStore from 'expo-secure-store';
import { api } from '@/shared/services/client';

export type VoicePromptAudio = {
  id: number;
  event: string;
  audience: 'all' | 'vendor' | 'delivery_partner' | 'customer' | 'driver';
  locale: string | null;
  label: string;
  audio_url: string;
};

type VoicePromptAudience = 'customer' | 'vendor' | 'delivery_partner' | 'driver';

const PICKS_KEY = 'vooket.voicePrompts.picks.v1';

export async function listVoicePrompts(
  audience: VoicePromptAudience = 'customer',
): Promise<VoicePromptAudio[]> {
  try {
    const r = await api<{ audios: VoicePromptAudio[] }>(
      `/voice-prompts?audience=${encodeURIComponent(audience)}`,
    );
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

export async function writePicks(picks: Record<string, number>): Promise<void> {
  try {
    await SecureStore.setItemAsync(PICKS_KEY, JSON.stringify(picks));
  } catch {
    // SecureStore unavailable (web/simulator) — picks default to the first
    // active clip on next read.
  }
}

export async function savePick(event: string, audioId: number): Promise<void> {
  const picks = await readPicks();
  picks[event] = audioId;
  await writePicks(picks);
}
