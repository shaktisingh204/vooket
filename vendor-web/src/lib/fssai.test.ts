import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fssaiRegistrationError, isValidFssai, normaliseFssai } from './fssai.ts';

test('an FSSAI number is 14 digits once spaces are removed', () => {
  assert.equal(normaliseFssai(' 1234 5678 901234 '), '12345678901234');
  assert.equal(isValidFssai('1234 5678 901234'), true);
  assert.equal(isValidFssai('1234-5678-90123'), false);
  assert.equal(isValidFssai('1234567890123'), false);
  assert.equal(isValidFssai(null), false);
});

test('registration explains a missing or malformed FSSAI number', () => {
  assert.equal(fssaiRegistrationError('  '), 'FSSAI number is required for food businesses.');
  assert.equal(fssaiRegistrationError('FSSAI12345'), 'Enter the 14-digit FSSAI licence number.');
  assert.equal(fssaiRegistrationError('12345678901234'), null);
});
