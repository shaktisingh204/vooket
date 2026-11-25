import React from 'react';
import { Alert, Linking } from 'react-native';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import * as DocumentPicker from 'expo-document-picker';
import RegisterScreen from '../app/register';
import ApplicationStatusScreen from '../app/application-status';
import LoginScreen from '../app/login';
import { useAuthStore } from '@/store/authStore';
import { setToken } from '@/lib/tokenStorage';
import {
  EMPTY_REGISTRATION,
  buildRegistrationPayload,
  kycMimeType,
  normaliseReferralCode,
  normaliseTime,
  reapplyChanges,
  reapplyFormFrom,
  validateRegistration,
} from '@/lib/onboarding';
import { mockApi, respond } from './support/mockApi';
import { renderScreen } from './support/render';
import { router, setParams } from './support/router';
import { vendorUser } from './support/fixtures';

jest.mock('expo-document-picker', () => ({ getDocumentAsync: jest.fn() }));
jest.mock('expo-image-picker', () => ({
  requestCameraPermissionsAsync: jest.fn(() => Promise.resolve({ granted: true })),
  requestMediaLibraryPermissionsAsync: jest.fn(() => Promise.resolve({ granted: true })),
  launchCameraAsync: jest.fn(() => Promise.resolve({ canceled: true })),
  launchImageLibraryAsync: jest.fn(() => Promise.resolve({ canceled: true })),
}));

/** Public State -> District -> Zone lists the registration form loads. */
const geoRoutes = {
  'GET /geo/states': [{ id: 1, name: 'Odisha', code: 'OD' }],
  'GET /geo/districts': [{ id: 7, state_id: 1, name: 'Baleswar' }],
  'GET /geo/zones': [{ id: 12, name: 'Soro', city: 'Soro', state_id: 1, district_id: 7, food_enabled: true, grocery_enabled: true }],
};

async function pickLocation() {
  fireEvent.press(screen.getByRole('button', { name: 'State' }));
  fireEvent.press(await screen.findByRole('button', { name: 'State: Odisha' }));
  fireEvent.press(await screen.findByRole('button', { name: 'District: Baleswar' }));
  fireEvent.press(await screen.findByRole('button', { name: 'Zone: Soro' }));
}

const pendingUser = { ...vendorUser, vendor: { ...vendorUser.vendor, status: 'pending', fssai_number: '12345678901234', pan_number: 'ABCDE1234F' } };
const rejectedUser = { ...vendorUser, vendor: { ...pendingUser.vendor, status: 'rejected', rejection_reason: 'FSSAI licence is unreadable' } };

const filledRestaurant = {
  ...EMPTY_REGISTRATION,
  business_name: ' Curry House ',
  owner_name: 'Asha Rao',
  email: 'Asha@Curry.test',
  phone: '98111 22222',
  password: 'secret123',
  otp: '123456',
  otp_token: 'tok',
  fssai_number: '12345678901234',
  avg_prep_time_min: '25',
  opens_at: '9:00',
  closes_at: '23:30',
  referral_code: ' spice1 ',
};

describe('onboarding rules', () => {
  it('validates the registration like the server and reports each problem', () => {
    expect(validateRegistration(filledRestaurant)).toEqual({});
    const e = validateRegistration({ ...EMPTY_REGISTRATION, opens_at: '10:00', closes_at: '10:00', avg_prep_time_min: '0' });
    expect(Object.keys(e).sort()).toEqual(
      ['avg_prep_time_min', 'business_name', 'closes_at', 'email', 'fssai_number', 'otp', 'owner_name', 'password', 'phone'].sort(),
    );
    expect(validateRegistration({ ...filledRestaurant, otp: '12' }).otp).toBe('Enter the 6-digit OTP.');
    // FSSAI: exactly 14 digits once spaces are removed, the same rule the server applies.
    expect(validateRegistration({ ...filledRestaurant, fssai_number: '1234-5678-90123' }).fssai_number).toBe('Enter the 14-digit FSSAI licence number.');
    expect(validateRegistration({ ...filledRestaurant, fssai_number: '1234567890123' }).fssai_number).toBe('Enter the 14-digit FSSAI licence number.');
    expect(validateRegistration({ ...filledRestaurant, fssai_number: '1234 5678 901234' }).fssai_number).toBeUndefined();
    expect(buildRegistrationPayload({ ...filledRestaurant, fssai_number: ' 1234 5678 901234 ' }).fssai_number).toBe('12345678901234');
    expect(validateRegistration({ ...filledRestaurant, opens_at: '25:00' }).opens_at).toBeDefined();
    // Grocery stores need no FSSAI or hours.
    expect(validateRegistration({ ...filledRestaurant, vendor_type: 'grocery', fssai_number: '', opens_at: '', closes_at: '' })).toEqual({});
  });

  it('builds the register body: trims, normalises and never sends restaurant fields for a grocery store', () => {
    const body = buildRegistrationPayload(filledRestaurant);
    expect(body).toMatchObject({
      vendor_type: 'restaurant',
      business_name: 'Curry House',
      email: 'asha@curry.test',
      phone: '9811122222',
      country_code: '+91',
      otp: '123456',
      otp_token: 'tok',
      avg_prep_time_min: 25,
      opens_at: '09:00',
      closes_at: '23:30',
      referral_code: 'SPICE1',
    });
    expect(body).not.toHaveProperty('gst_number');

    const grocery = buildRegistrationPayload({ ...filledRestaurant, vendor_type: 'grocery', referral_code: '' });
    expect(grocery).not.toHaveProperty('fssai_number');
    expect(grocery).not.toHaveProperty('opens_at');
    expect(grocery).not.toHaveProperty('avg_prep_time_min');
    expect(grocery).not.toHaveProperty('referral_code');
  });

  it('normalises referral codes, times, KYC file types and re-apply changes', () => {
    expect(normaliseReferralCode(['  ab12cd ', 'x'])).toBe('AB12CD');
    expect(normaliseReferralCode(undefined)).toBe('');
    expect(normaliseTime('0930')).toBe('09:30');
    expect(kycMimeType('image/jpg', 'a.jpg')).toBe('image/jpeg');
    expect(kycMimeType(null, 'licence.PDF')).toBe('application/pdf');
    expect(kycMimeType('application/msword', 'a.doc')).toBeNull();

    const initial = reapplyFormFrom(pendingUser.vendor as never);
    expect(initial.fssai_number).toBe('12345678901234');
    const changes = reapplyChanges(initial, { ...initial, business_name: '', pan_number: '', gst_number: 'gst99', fssai_number: '9999 9999 999999' });
    // A required name is never cleared; optional fields may be.
    expect(changes).toEqual({ pan_number: null, gst_number: 'GST99', fssai_number: '99999999999999' });
  });
});

describe('Register your store', () => {
  beforeEach(async () => {
    await setToken(null);
    useAuthStore.setState({ user: null, isAuthenticated: false, initialized: true, bootError: null });
  });

  it('is reachable from the Vooket sign-in screen', () => {
    mockApi({});
    renderScreen(<LoginScreen />);
    expect(screen.getByText('Vooket')).toBeOnTheScreen();
    expect(screen.queryByText(/SuperBasket/)).toBeNull();
    fireEvent.press(screen.getByRole('button', { name: 'Register your store' }));
    expect(router.push).toHaveBeenCalledWith('/register');
  });

  it('prefills the referral code from a shared link and blocks submit until the phone is verified', async () => {
    setParams({ ref: 'spice1' });
    const api = mockApi({});
    renderScreen(<RegisterScreen />);

    expect(screen.getByLabelText('Referral code').props.value).toBe('SPICE1');
    fireEvent.press(screen.getByRole('button', { name: 'Submit application' }));
    expect(screen.getByText('Please fix the highlighted fields.')).toBeOnTheScreen();
    expect(screen.getByText('Send the OTP to your phone first.')).toBeOnTheScreen();
    expect(api.calls.find((c) => c.path === '/auth/vendor/register')).toBeUndefined();
    // The location lists are not mocked here: the picker says so instead of failing silently.
    expect(await screen.findByText(/Could not load locations/)).toBeOnTheScreen();
  });

  it('verifies the phone, registers the restaurant, signs the owner in and opens the application status', async () => {
    setParams({ ref: 'SPICE1' });
    const api = mockApi({
      ...geoRoutes,
      'POST /auth/otp/send': { token: 'otp-tok' },
      'POST /auth/vendor/register': { user: { id: 50 }, profile: pendingUser.vendor },
      'POST /auth/login/email': { token: 'new-token', user: pendingUser },
      'GET /vendor/me': pendingUser,
      'POST /push-tokens': {},
    });
    renderScreen(<RegisterScreen />);

    fireEvent.changeText(screen.getByLabelText('Business name'), 'Curry House');
    fireEvent.changeText(screen.getByLabelText('Owner / contact person'), 'Asha Rao');
    fireEvent.changeText(screen.getByLabelText('Opening time (HH:MM)'), '09:00');
    fireEvent.changeText(screen.getByLabelText('Closing time (HH:MM)'), '23:00');
    fireEvent.changeText(screen.getByLabelText('Email'), 'asha@curry.test');
    fireEvent.changeText(screen.getByLabelText('Mobile number'), '9811122222');
    fireEvent.press(screen.getByRole('button', { name: 'Send OTP' }));
    fireEvent.changeText(await screen.findByLabelText('OTP'), '654321');
    fireEvent.changeText(screen.getByLabelText('Password'), 'secret123');
    fireEvent.changeText(screen.getByLabelText('FSSAI number'), '12345678901234');
    await pickLocation();
    fireEvent.press(screen.getByRole('button', { name: 'Submit application' }));

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/application-status'));
    expect(api.calls).toContainEqual(
      expect.objectContaining({ method: 'POST', path: '/auth/otp/send', body: expect.objectContaining({ phone: '9811122222', purpose: 'verify' }) }),
    );
    const register = api.calls.find((c) => c.path === '/auth/vendor/register');
    expect(register?.body).toMatchObject({
      vendor_type: 'restaurant',
      business_name: 'Curry House',
      otp: '654321',
      otp_token: 'otp-tok',
      fssai_number: '12345678901234',
      opens_at: '09:00',
      closes_at: '23:00',
      avg_prep_time_min: 20,
      referral_code: 'SPICE1',
      state_id: 1,
      district_id: 7,
      zone_id: 12,
    });
    expect(useAuthStore.getState().isAuthenticated).toBe(true);
    expect(useAuthStore.getState().user?.vendor?.status).toBe('pending');
  });

  it('shows the server error against the field (e.g. an invalid referral code) and does not sign in', async () => {
    const api = mockApi({
      ...geoRoutes,
      'POST /auth/otp/send': { token: 'otp-tok' },
      'POST /auth/vendor/register': respond(422, {
        success: false,
        message: 'Validation failed',
        errors: { referral_code: ['This referral code is not valid.'] },
      }),
    });
    renderScreen(<RegisterScreen />);

    fireEvent.press(screen.getByText('Grocery store'));
    fireEvent.changeText(screen.getByLabelText('Business name'), 'FreshMart');
    fireEvent.changeText(screen.getByLabelText('Owner / contact person'), 'Ravi');
    fireEvent.changeText(screen.getByLabelText('Email'), 'ravi@fresh.test');
    fireEvent.changeText(screen.getByLabelText('Mobile number'), '9811122223');
    fireEvent.press(screen.getByRole('button', { name: 'Send OTP' }));
    fireEvent.changeText(await screen.findByLabelText('OTP'), '654321');
    fireEvent.changeText(screen.getByLabelText('Password'), 'secret123');
    fireEvent.changeText(screen.getByLabelText('Referral code'), 'NOPE99');
    await pickLocation();
    fireEvent.press(screen.getByRole('button', { name: 'Submit application' }));

    expect(await screen.findAllByText('This referral code is not valid.')).not.toHaveLength(0);
    const register = api.calls.find((c) => c.path === '/auth/vendor/register');
    expect(register?.body).not.toHaveProperty('opens_at');
    expect(api.calls.find((c) => c.path === '/auth/login/email')).toBeUndefined();
    expect(useAuthStore.getState().isAuthenticated).toBe(false);
  });
});

describe('Application status: KYC and re-apply', () => {
  const kyc = {
    types: ['gst_certificate', 'pan_card', 'fssai_license', 'trade_license', 'cancelled_cheque', 'id_proof', 'address_proof', 'other'],
    documents: [{ id: 7, type: 'fssai_license', filename: 'fssai.jpg', status: 'rejected', rejection_reason: 'Blurry photo', created_at: '2026-11-19T10:00:00Z' }],
  };

  it('lists KYC documents with review status and uploads a PDF for a pending application', async () => {
    useAuthStore.setState({ user: pendingUser as never, isAuthenticated: true, initialized: true, bootError: null });
    (DocumentPicker.getDocumentAsync as jest.Mock).mockResolvedValue({
      canceled: false,
      assets: [{ uri: 'file:///pan.pdf', name: 'pan.pdf', mimeType: 'application/pdf', size: 2000 }],
    });
    const alertSpy = jest.spyOn(Alert, 'alert').mockImplementation((_t, _m, buttons) => {
      buttons?.find((b) => b.text === 'Choose PDF or file')?.onPress?.();
    });
    const api = mockApi({
      'GET /vendor/documents': kyc,
      'POST /vendor/documents': [{ id: 8, type: 'pan_card', filename: 'pan.pdf', status: 'pending' }],
    });
    renderScreen(<ApplicationStatusScreen />);

    expect(await screen.findByText('fssai.jpg')).toBeOnTheScreen();
    expect(screen.getByText('Reason: Blurry photo')).toBeOnTheScreen();
    expect(screen.getByText(/under review/)).toBeOnTheScreen();

    fireEvent.press(screen.getByRole('button', { name: 'Upload PAN card' }));
    await waitFor(() => expect(api.calls.some((c) => c.method === 'POST' && c.path === '/vendor/documents')).toBe(true));
    const upload = api.calls.find((c) => c.method === 'POST' && c.path === '/vendor/documents');
    expect(upload?.body).toBeInstanceOf(FormData);
    alertSpy.mockRestore();
  });

  it('opens a private KYC document through a short-lived signed link', async () => {
    useAuthStore.setState({ user: pendingUser as never, isAuthenticated: true, initialized: true, bootError: null });
    const openURL = jest.spyOn(Linking, 'openURL').mockResolvedValue(true);
    const signed = 'https://api.test/api/v1/kyc-documents/signed/vendor/3/7?expires=1&fp=x&signature=y&viewer=9';
    const api = mockApi({
      'GET /vendor/documents': { ...kyc, documents: [{ ...kyc.documents[0], download_path: '/kyc-documents/vendor/3/7' }] },
      'GET /kyc-documents/vendor/3/7/link': { url: signed, expires_at: '2026-11-19T10:10:00Z' },
    });
    renderScreen(<ApplicationStatusScreen />);

    fireEvent.press(await screen.findByRole('button', { name: 'View FSSAI licence' }));
    await waitFor(() => expect(openURL).toHaveBeenCalledWith(signed));
    expect(api.calls.some((c) => c.path === '/kyc-documents/vendor/3/7/link')).toBe(true);
    openURL.mockRestore();
  });

  it('refuses an unsupported file before uploading', async () => {
    useAuthStore.setState({ user: pendingUser as never, isAuthenticated: true, initialized: true, bootError: null });
    (DocumentPicker.getDocumentAsync as jest.Mock).mockResolvedValue({
      canceled: false,
      assets: [{ uri: 'file:///a.doc', name: 'a.doc', mimeType: 'application/msword', size: 2000 }],
    });
    const alerts: string[] = [];
    const alertSpy = jest.spyOn(Alert, 'alert').mockImplementation((title, _m, buttons) => {
      alerts.push(title);
      buttons?.find((b) => b.text === 'Choose PDF or file')?.onPress?.();
    });
    const api = mockApi({ 'GET /vendor/documents': kyc });
    renderScreen(<ApplicationStatusScreen />);

    fireEvent.press(await screen.findByRole('button', { name: 'Upload PAN card' }));
    await waitFor(() => expect(alerts).toContain('Unsupported file'));
    expect(api.calls.some((c) => c.method === 'POST')).toBe(false);
    alertSpy.mockRestore();
  });

  it('lets a rejected owner fix details and resubmit', async () => {
    useAuthStore.setState({ user: rejectedUser as never, isAuthenticated: true, initialized: true, bootError: null });
    const api = mockApi({
      'GET /vendor/documents': kyc,
      'POST /auth/vendor/reapply': { ...rejectedUser.vendor, status: 'pending', rejection_reason: null },
      'GET /vendor/me': pendingUser,
    });
    renderScreen(<ApplicationStatusScreen />);

    expect(screen.getByText('Reason: FSSAI licence is unreadable')).toBeOnTheScreen();
    fireEvent.changeText(screen.getByLabelText('FSSAI number'), '99999999999999');
    fireEvent.press(screen.getByRole('button', { name: 'Resubmit application' }));

    expect(await screen.findByText('Application resubmitted. We will review it shortly.')).toBeOnTheScreen();
    expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/auth/vendor/reapply', body: { fssai_number: '99999999999999' } }));
    expect(useAuthStore.getState().user?.vendor?.status).toBe('pending');
  });

  it('shows the server refusal when the application cannot be resubmitted', async () => {
    useAuthStore.setState({ user: rejectedUser as never, isAuthenticated: true, initialized: true, bootError: null });
    mockApi({
      'GET /vendor/documents': kyc,
      'POST /auth/vendor/reapply': respond(422, { success: false, message: 'Your application cannot be resubmitted in its current state.' }),
    });
    renderScreen(<ApplicationStatusScreen />);

    fireEvent.press(screen.getByRole('button', { name: 'Resubmit application' }));
    expect(await screen.findByText('Your application cannot be resubmitted in its current state.')).toBeOnTheScreen();
  });

  it('gives dark-store staff no upload or edit controls', async () => {
    useAuthStore.setState({ user: { ...pendingUser, is_vendor_staff: true } as never, isAuthenticated: true, initialized: true, bootError: null });
    mockApi({ 'GET /vendor/documents': kyc });
    renderScreen(<ApplicationStatusScreen />);

    expect(await screen.findByText('fssai.jpg')).toBeOnTheScreen();
    expect(screen.queryByRole('button', { name: 'Upload PAN card' })).toBeNull();
    expect(screen.queryByText('Edit application details')).toBeNull();
  });
});
