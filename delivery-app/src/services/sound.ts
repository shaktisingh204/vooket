import { createAudioPlayer, setAudioModeAsync, type AudioPlayer } from 'expo-audio';
import { Vibration } from 'react-native';

let player: AudioPlayer | null = null;

/** Loops the offer alert + vibration until stopOfferAlert() is called. */
export async function startOfferAlert(): Promise<void> {
  try {
    await setAudioModeAsync({ playsInSilentMode: true, shouldPlayInBackground: true }).catch(() => undefined);
    if (!player) player = createAudioPlayer(require('../../assets/sounds/offer.wav'));
    player.loop = true;
    player.seekTo(0).catch(() => undefined);
    player.play();
  } catch {
    // sound is a nicety; the modal is still shown
  }
  Vibration.vibrate([0, 500, 400, 500], true);
}

export function stopOfferAlert(): void {
  try {
    player?.pause();
  } catch {
    // ignore
  }
  Vibration.cancel();
}
