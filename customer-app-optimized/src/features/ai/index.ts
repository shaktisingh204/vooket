/** AI feature public surface (contract C12). */
export { aiApi, isAiAvailable } from './api';
export type {
  AiItem,
  AiAction,
  AiSuggestionCard,
  AiVertical,
  AiOfferSuggestion,
  AiRideSuggestion,
  AiDeliveryTiming,
} from './api';
export { isVoiceInputSupported, speak, stopSpeaking, useVoiceInput } from './voice';
export { AiCartSuggestionsRail, AiDeliveryTimingHint, AiOfferSuggestions } from './components/AiCartSurfaces';
export { AiRideSuggestions } from './components/AiRideSuggestions';
export { VoiceListeningSheet } from './components/VoiceListening';
export { trackAiEvent, useTrackAiView } from './tracker';
export {
  AiAssistantEntry,
  AiBuyAgainRail,
  AiRecommendedRail,
  AiSuggestionCards,
  MealIcon,
  useAiAvailable,
} from './components/AiSurfaces';
export {
  MEAL_NAMES,
  checkMealClock,
  mealPeriodAt,
  mealRailTitle,
  reportMealPeriodEnd,
  useMealClock,
  type MealPeriod,
} from './mealPeriod';
