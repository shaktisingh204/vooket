import { Alert } from 'react-native';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import * as ImagePicker from 'expo-image-picker';
import ProfileEdit from '../app/profile-edit';
import { useAuthStore } from '@/store/auth';
import { isValidPincode } from '@/lib/format';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { partnerProfile, partnerUser } from './support/fixtures';

jest.mock('expo-image-picker', () => ({
  requestMediaLibraryPermissionsAsync: jest.fn(async () => ({ granted: true })),
  launchImageLibraryAsync: jest.fn(async () => ({
    canceled: false,
    assets: [{ uri: 'file:///tmp/me.jpg', fileName: 'me.jpg', mimeType: 'image/jpeg' }],
  })),
}));

const withAddress = partnerProfile({ address: '5 Station Road', city: 'Balasore', state: 'Odisha', pincode: '756001', profile_photo_url: null });

function signIn(profile = withAddress) {
  useAuthStore.setState({ token: 't', role: 'delivery_partner', user: partnerUser, profile, profileStale: false, initialized: true });
}

describe('isValidPincode', () => {
  it('accepts six-digit PIN codes that do not start with 0', () => {
    expect(isValidPincode('756001')).toBe(true);
    expect(isValidPincode(' 110001 ')).toBe(true);
    expect(isValidPincode('056001')).toBe(false);
    expect(isValidPincode('75600')).toBe(false);
    expect(isValidPincode('75600A')).toBe(false);
  });
});

describe('Edit profile: personal details', () => {
  beforeEach(() => {
    jest.spyOn(Alert, 'alert').mockImplementation(() => undefined);
    signIn();
  });

  afterEach(() => jest.restoreAllMocks());

  it('prefills the saved address and saves changes to the profile endpoint', async () => {
    const api = mockApi({
      'PUT /delivery-partner/profile': (call: { body: Record<string, unknown> }) => ({ ...withAddress, ...call.body }),
      'GET /delivery-partner/profile': { ...withAddress, city: 'Cuttack' },
    });
    renderScreen(<ProfileEdit />);

    expect(screen.getByLabelText('Address')).toHaveDisplayValue('5 Station Road');
    expect(screen.getByLabelText('PIN code')).toHaveDisplayValue('756001');

    fireEvent.changeText(screen.getByLabelText('City'), 'Cuttack');
    fireEvent.press(screen.getByRole('button', { name: 'Save address' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({
          method: 'PUT',
          path: '/delivery-partner/profile',
          body: { address: '5 Station Road', city: 'Cuttack', state: 'Odisha', pincode: '756001' },
        }),
      ),
    );
    await waitFor(() => expect(useAuthStore.getState().profile?.city).toBe('Cuttack'));
  });

  it('blocks an invalid PIN code or empty address before calling the API', async () => {
    const api = mockApi({});
    renderScreen(<ProfileEdit />);

    fireEvent.changeText(screen.getByLabelText('PIN code'), '12AB');
    fireEvent.changeText(screen.getByLabelText('Address'), '   ');
    fireEvent.press(screen.getByRole('button', { name: 'Save address' }));

    expect(await screen.findByText('Enter a valid 6-digit PIN code')).toBeOnTheScreen();
    expect(screen.getByText('Enter your address')).toBeOnTheScreen();
    expect(api.calls.filter((c) => c.method === 'PUT')).toHaveLength(0);
  });

  it('uploads a new profile photo as multipart to /profile/avatar', async () => {
    const api = mockApi({
      'POST /profile/avatar': { avatar: 'avatars/me.jpg' },
      'GET /delivery-partner/profile': { ...withAddress, profile_photo_url: 'http://api.test/storage/avatars/me.jpg' },
    });
    renderScreen(<ProfileEdit />);

    fireEvent.press(screen.getByRole('button', { name: 'Add photo' }));

    await waitFor(() => expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/profile/avatar' })));
    expect(ImagePicker.launchImageLibraryAsync).toHaveBeenCalled();
    expect(await screen.findByRole('button', { name: 'Change photo' })).toBeOnTheScreen();
    expect(screen.getByLabelText('Profile photo')).toBeOnTheScreen();
  });
});
