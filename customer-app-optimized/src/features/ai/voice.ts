/**
 * Voice in and out for the AI layer (§7.1 voice assistant).
 *
 *  - Speech to text: `expo-speech-recognition` (native recogniser on
 *    iOS/Android, the Web Speech API in the browser). Its config plugin in
 *    app.config.ts adds the microphone / speech-recognition permission strings
 *    and Android's RECORD_AUDIO permission.
 *  - Text to speech: `expo-speech`.
 *
 * Both native modules are loaded lazily. A build that does not include them
 * (Expo Go, an old dev client) or a device without a recogniser gets
 * `available: false` / a polite toast instead of a crash, and every caller
 * keeps working with typed input.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from '@/shared/stores/toastStore';

type RecognitionPackage = typeof import('expo-speech-recognition');
type RecognitionModule = RecognitionPackage['ExpoSpeechRecognitionModule'];
type SpeechPackage = typeof import('expo-speech');

/** Spoken language: Indian English understands Hinglish dish and brand names best. */
export const VOICE_LANGUAGE = 'en-IN';

let recognitionPackage: RecognitionPackage | null | undefined;
let speechPackage: SpeechPackage | null | undefined;

function recognition(): RecognitionModule | null {
  if (recognitionPackage === undefined) {
    try {
      // eslint-disable-next-line @typescript-eslint/no-require-imports
      recognitionPackage = require('expo-speech-recognition') as RecognitionPackage;
    } catch {
      recognitionPackage = null;
    }
  }
  return recognitionPackage?.ExpoSpeechRecognitionModule ?? null;
}

function speech(): SpeechPackage | null {
  if (speechPackage === undefined) {
    try {
      // eslint-disable-next-line @typescript-eslint/no-require-imports
      speechPackage = require('expo-speech') as SpeechPackage;
    } catch {
      speechPackage = null;
    }
  }
  return speechPackage;
}

/** True when this build and device can turn speech into text. */
export function isVoiceInputSupported(): boolean {
  const mod = recognition();
  if (!mod) return false;
  try {
    return mod.isRecognitionAvailable();
  } catch {
    return false;
  }
}

/* ------------------------------------------------------------------ */
/* Text to speech                                                      */
/* ------------------------------------------------------------------ */

/** Make a chat reply sound natural when read aloud. */
export function textForSpeech(text: string): string {
  return text
    .replace(/[*_#`>~]/g, '')
    .replace(/₹\s?(\d[\d,]*(?:\.\d+)?)/g, (_, amount: string) => `${amount} rupees`)
    .replace(/[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}\u{FE0F}]/gu, '')
    .replace(/\s+/g, ' ')
    .trim();
}

/** Read text aloud; returns false when text to speech is not available. */
export function speak(text: string, handlers: { onDone?: () => void } = {}): boolean {
  const Speech = speech();
  const spoken = textForSpeech(text);
  if (!Speech || !spoken) return false;
  try {
    void Speech.stop();
    Speech.speak(spoken, {
      language: VOICE_LANGUAGE,
      rate: 1,
      pitch: 1,
      onDone: handlers.onDone,
      onStopped: handlers.onDone,
      onError: handlers.onDone,
    });
    return true;
  } catch {
    return false;
  }
}

export function stopSpeaking(): void {
  try {
    void speech()?.stop();
  } catch {
    // Nothing is playing, or the module is missing: nothing to stop.
  }
}

/* ------------------------------------------------------------------ */
/* Speech to text                                                      */
/* ------------------------------------------------------------------ */

export type VoiceStatus = 'idle' | 'starting' | 'listening';

const ERROR_MESSAGES: Record<string, string> = {
  'not-allowed': 'Allow microphone access in Settings to use voice.',
  'service-not-allowed': 'Speech recognition is turned off on this device.',
  'language-not-supported': 'Voice input is not available in your language on this device.',
  'no-speech': "Didn't catch that. Tap the mic and try again.",
  'speech-timeout': "Didn't catch that. Tap the mic and try again.",
  network: 'Voice input needs an internet connection.',
  busy: 'The microphone is busy. Try again in a moment.',
  'audio-capture': 'Could not use the microphone.',
};

/**
 * Speech-to-text session. `start()` asks for permission, listens once, shows
 * the live transcript in `transcript` and hands the final phrase to
 * `onFinal`. Returns false from `start()` (after telling the user why) when
 * voice is not possible, so the caller can fall back to the keyboard.
 */
export function useVoiceInput({ onFinal }: { onFinal: (text: string) => void }) {
  const [status, setStatus] = useState<VoiceStatus>('idle');
  const [transcript, setTranscript] = useState('');
  const onFinalRef = useRef(onFinal);
  const subscriptions = useRef<{ remove: () => void }[]>([]);
  const delivered = useRef(false);
  const latest = useRef('');

  useEffect(() => {
    onFinalRef.current = onFinal;
  }, [onFinal]);

  const detach = useCallback(() => {
    subscriptions.current.forEach((s) => s.remove());
    subscriptions.current = [];
  }, []);

  const deliver = useCallback((text: string) => {
    const phrase = text.trim();
    if (delivered.current || !phrase) return;
    delivered.current = true;
    onFinalRef.current(phrase);
  }, []);

  const start = useCallback(async (): Promise<boolean> => {
    const mod = recognition();
    if (!mod) {
      toast('Voice input needs the latest version of the app. You can type instead.', 'info');
      return false;
    }
    if (status !== 'idle') return true;

    stopSpeaking();
    setStatus('starting');
    try {
      if (!mod.isRecognitionAvailable()) {
        toast('Speech recognition is not available on this device. You can type instead.', 'info');
        setStatus('idle');
        return false;
      }
      const permission = await mod.requestPermissionsAsync();
      if (!permission.granted) {
        toast(ERROR_MESSAGES['not-allowed'], 'error');
        setStatus('idle');
        return false;
      }

      detach();
      delivered.current = false;
      latest.current = '';
      setTranscript('');

      subscriptions.current = [
        mod.addListener('start', () => setStatus('listening')),
        mod.addListener('result', (event) => {
          const text = event.results[0]?.transcript ?? '';
          latest.current = text;
          setTranscript(text);
          if (event.isFinal) deliver(text);
        }),
        mod.addListener('error', (event) => {
          if (event.error !== 'aborted') {
            toast(ERROR_MESSAGES[event.error] ?? 'Voice input stopped. Please try again.', 'error');
          }
        }),
        mod.addListener('end', () => {
          // Some recognisers end without a final result: use what was heard.
          deliver(latest.current);
          detach();
          setStatus('idle');
        }),
      ];

      mod.start({
        lang: VOICE_LANGUAGE,
        interimResults: true,
        continuous: false,
        maxAlternatives: 1,
        addsPunctuation: false,
      });
      return true;
    } catch {
      detach();
      setStatus('idle');
      toast('Could not start voice input. You can type instead.', 'error');
      return false;
    }
  }, [deliver, detach, status]);

  /** Stop listening and use what was heard so far. */
  const stop = useCallback(() => {
    try {
      recognition()?.stop();
    } catch {
      setStatus('idle');
    }
  }, []);

  /** Stop listening and throw the phrase away. */
  const cancel = useCallback(() => {
    delivered.current = true;
    try {
      recognition()?.abort();
    } catch {
      // Already stopped.
    }
    detach();
    setStatus('idle');
    setTranscript('');
  }, [detach]);

  useEffect(
    () => () => {
      if (subscriptions.current.length > 0) {
        delivered.current = true;
        try {
          recognition()?.abort();
        } catch {
          // Already stopped.
        }
        detach();
      }
    },
    [detach]
  );

  return { status, listening: status !== 'idle', transcript, start, stop, cancel };
}
