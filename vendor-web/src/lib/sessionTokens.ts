/**
 * Which bearer token the vendor panel sends.
 *
 * A vendor's own login lives in `localStorage` (`sv-token`) so it survives
 * closing the browser. An admin "Login as vendor" session lives in
 * `sessionStorage` (`sv-impersonation-token`), so it belongs to the one tab
 * the admin panel opened and disappears when that tab closes.
 *
 * Inside an impersonation tab the impersonation token ALWAYS wins. Before
 * this rule a vendor login saved earlier in the same browser (for example a
 * restaurant the admin had signed into while setting it up) was sent
 * instead, so "Login as vendor" on one restaurant opened a different one.
 *
 * Kept free of React and app imports so it can be tested with `node --test`.
 */

type TokenStorage = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>;

export interface TokenStorages {
  /** Persistent storage for the vendor's own login (localStorage). */
  login: TokenStorage;
  /** Per-tab storage for an admin impersonation session (sessionStorage). */
  impersonation: TokenStorage;
}

export const LOGIN_TOKEN_KEY = 'sv-token';
export const IMPERSONATION_TOKEN_KEY = 'sv-impersonation-token';

export function activeToken(storages: TokenStorages): string | null {
  return storages.impersonation.getItem(IMPERSONATION_TOKEN_KEY) ?? storages.login.getItem(LOGIN_TOKEN_KEY);
}

export function impersonationToken(storages: TokenStorages): string | null {
  return storages.impersonation.getItem(IMPERSONATION_TOKEN_KEY);
}

export function storeLoginToken(storages: TokenStorages, token: string | null): void {
  if (token) storages.login.setItem(LOGIN_TOKEN_KEY, token);
  else storages.login.removeItem(LOGIN_TOKEN_KEY);
}

export function storeImpersonationToken(storages: TokenStorages, token: string | null): void {
  if (token) storages.impersonation.setItem(IMPERSONATION_TOKEN_KEY, token);
  else storages.impersonation.removeItem(IMPERSONATION_TOKEN_KEY);
}

/**
 * Drop only the credential this tab is using. Ending or losing an
 * impersonation session never signs the vendor's own saved login out.
 */
export function clearActiveToken(storages: TokenStorages): void {
  if (impersonationToken(storages)) storeImpersonationToken(storages, null);
  else storeLoginToken(storages, null);
}

/**
 * Older builds kept the impersonation token in localStorage, where it leaked
 * into every tab. Remove that copy so it can never be picked up again.
 */
export function removeLegacyImpersonationToken(storages: TokenStorages): void {
  storages.login.removeItem(IMPERSONATION_TOKEN_KEY);
}
