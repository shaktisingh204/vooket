/** An FSSAI licence number with the spaces removed ("1234 5678 901234" → "12345678901234"). */
export function normaliseFssai(value: string | null | undefined): string {
  return String(value ?? '').replace(/\s+/g, '');
}

/** Exactly 14 digits once spaces are removed, as the backend requires. */
export function isValidFssai(value: string | null | undefined): boolean {
  return /^\d{14}$/.test(normaliseFssai(value));
}

/** Error for the registration FSSAI field, or null when it is fine. */
export function fssaiRegistrationError(value: string | null | undefined): string | null {
  if (normaliseFssai(value) === '') return 'FSSAI number is required for food businesses.';
  return isValidFssai(value) ? null : 'Enter the 14-digit FSSAI licence number.';
}
