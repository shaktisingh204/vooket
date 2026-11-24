import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  IMPERSONATION_TOKEN_KEY,
  LOGIN_TOKEN_KEY,
  activeToken,
  clearActiveToken,
  removeLegacyImpersonationToken,
  storeImpersonationToken,
  storeLoginToken,
  type TokenStorages,
} from './sessionTokens.ts';

function memoryStorage() {
  const values = new Map<string, string>();
  return {
    getItem: (key: string) => values.get(key) ?? null,
    setItem: (key: string, value: string) => void values.set(key, value),
    removeItem: (key: string) => void values.delete(key),
  };
}

function browser(): TokenStorages {
  return { login: memoryStorage(), impersonation: memoryStorage() };
}

test('regression: an earlier vendor login does not hijack "Login as vendor"', () => {
  const tab = browser();
  // The admin had signed in to FFC earlier in this browser.
  storeLoginToken(tab, 'ffc-login-token');
  // Then clicked "Login as vendor" on Dalma Ghara.
  storeImpersonationToken(tab, 'dalma-impersonation-token');

  assert.equal(activeToken(tab), 'dalma-impersonation-token');
});

test('a normal vendor login is used when no impersonation is active', () => {
  const tab = browser();
  storeLoginToken(tab, 'ffc-login-token');

  assert.equal(activeToken(tab), 'ffc-login-token');
});

test('ending impersonation keeps the vendor login saved earlier', () => {
  const tab = browser();
  storeLoginToken(tab, 'ffc-login-token');
  storeImpersonationToken(tab, 'dalma-impersonation-token');

  clearActiveToken(tab);

  assert.equal(tab.impersonation.getItem(IMPERSONATION_TOKEN_KEY), null);
  assert.equal(activeToken(tab), 'ffc-login-token');
});

test('the old shared localStorage impersonation token is removed', () => {
  const tab = browser();
  tab.login.setItem(IMPERSONATION_TOKEN_KEY, 'stale');
  tab.login.setItem(LOGIN_TOKEN_KEY, 'own-login');

  removeLegacyImpersonationToken(tab);

  assert.equal(tab.login.getItem(IMPERSONATION_TOKEN_KEY), null);
  assert.equal(activeToken(tab), 'own-login');
});
