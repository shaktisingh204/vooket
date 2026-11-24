import { Platform } from 'react-native';
import * as SecureStore from 'expo-secure-store';
import { create } from 'zustand';

export type ThermalWidth = 58 | 80;

const WIDTH_KEY = 'sv_vendor_thermal_width';
const KOT_KEY = 'sv_vendor_thermal_kot';

const webStorage = (): Storage | null => {
  try {
    return typeof window !== 'undefined' && window.localStorage ? window.localStorage : null;
  } catch {
    return null;
  }
};

async function read(key: string): Promise<string | null> {
  try {
    return Platform.OS === 'web' ? webStorage()?.getItem(key) ?? null : await SecureStore.getItemAsync(key);
  } catch {
    return null;
  }
}

async function write(key: string, value: string): Promise<void> {
  try {
    if (Platform.OS === 'web') webStorage()?.setItem(key, value);
    else await SecureStore.setItemAsync(key, value);
  } catch {
    // Kept in memory for this session.
  }
}

interface PrintState {
  /** Thermal roll width of the printer used with this phone. */
  thermalWidth: ThermalWidth;
  /** Print the kitchen order ticket (KOT) above a thermal bill. */
  includeKot: boolean;
  loaded: boolean;
  load: () => Promise<void>;
  setThermalWidth: (width: ThermalWidth) => void;
  setIncludeKot: (include: boolean) => void;
}

/** Per-device print choices: the printer belongs to the counter, not the account. */
export const usePrintStore = create<PrintState>((set, get) => ({
  thermalWidth: 80,
  includeKot: true,
  loaded: false,
  load: async () => {
    if (get().loaded) return;
    const [width, kot] = await Promise.all([read(WIDTH_KEY), read(KOT_KEY)]);
    set({ thermalWidth: width === '58' ? 58 : 80, includeKot: kot !== '0', loaded: true });
  },
  setThermalWidth: (width) => {
    set({ thermalWidth: width });
    void write(WIDTH_KEY, String(width));
  },
  setIncludeKot: (include) => {
    set({ includeKot: include });
    void write(KOT_KEY, include ? '1' : '0');
  },
}));
