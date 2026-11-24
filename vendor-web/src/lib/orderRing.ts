/**
 * The looping new-order ring for the vendor panel.
 *
 * Browsers only let a page start audio after the user has interacted with it
 * (autoplay policy). {@link unlockOrderRing} must therefore run inside a click
 * or key press — the "Enable order sound" button, or the first click anywhere
 * in the panel. After that the ring can start on its own when an order
 * arrives, even while the tab is in the background.
 */

const RING_PATH = '/sounds/new_order.mp3';

let element: HTMLAudioElement | null = null;
let unlocked = false;

function ringElement(): HTMLAudioElement {
  if (!element) {
    element = new Audio(RING_PATH);
    element.preload = 'auto';
    element.loop = true;
    element.volume = 1;
  }
  return element;
}

export function isOrderRingUnlocked(): boolean {
  return unlocked;
}

/**
 * Prime the ring inside a user gesture: play it muted, stop it straight away.
 * Resolves true once the browser allows sound for this page.
 */
export async function unlockOrderRing(): Promise<boolean> {
  if (typeof window === 'undefined') return false;
  if (unlocked) return true;
  const el = ringElement();
  const wasPlaying = !el.paused;
  el.muted = true;
  try {
    await el.play();
    if (!wasPlaying) {
      el.pause();
      el.currentTime = 0;
    }
    unlocked = true;
  } catch {
    unlocked = false;
  } finally {
    el.muted = false;
  }
  return unlocked;
}

/** Start (or keep) the looping ring. Resolves false when the browser blocked it. */
export async function startOrderRing(): Promise<boolean> {
  if (typeof window === 'undefined') return false;
  const el = ringElement();
  if (!el.paused) return true;
  el.loop = true;
  el.volume = 1;
  try {
    await el.play();
    unlocked = true;
    return true;
  } catch {
    return false;
  }
}

export function stopOrderRing(): void {
  if (!element) return;
  element.pause();
  try {
    element.currentTime = 0;
  } catch {
    // Not loaded yet - nothing to rewind.
  }
}
