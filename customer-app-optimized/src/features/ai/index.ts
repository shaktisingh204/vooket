/** AI feature public surface (contract C12). */
export { aiApi, isAiAvailable } from './api';
export type { AiItem, AiAction, AiSuggestionCard, AiVertical } from './api';
export { trackAiEvent, useTrackAiView } from './tracker';
export {
  AiAssistantEntry,
  AiBuyAgainRail,
  AiRecommendedRail,
  AiSuggestionCards,
  useAiAvailable,
} from './components/AiSurfaces';
