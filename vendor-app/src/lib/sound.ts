import { Audio } from 'expo-av';

let sound: Audio.Sound | null = null;
let modeSet = false;

/** Start the looping new-order ringtone (stops on {@link stopAlertSound}). */
export async function playAlertSound(): Promise<void> {
  try {
    if (!modeSet) {
      await Audio.setAudioModeAsync({ playsInSilentModeIOS: true, staysActiveInBackground: false, shouldDuckAndroid: false });
      modeSet = true;
    }
    if (!sound) {
      const created = await Audio.Sound.createAsync(require('../../assets/sounds/new_order.wav'), {
        isLooping: true,
        volume: 1,
      });
      sound = created.sound;
    }
    await sound.setPositionAsync(0);
    await sound.playAsync();
  } catch {
    // Audio unavailable (e.g. web autoplay policy) — the visual alert still shows.
  }
}

export async function stopAlertSound(): Promise<void> {
  try {
    await sound?.stopAsync();
  } catch {
    // ignore
  }
}
