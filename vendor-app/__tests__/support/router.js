/**
 * expo-router stand-in for screen-level tests.
 *
 * `router` collects navigation calls so tests can assert on them, and
 * `setParams()` feeds `useLocalSearchParams()`. `<Redirect>` renders a marker
 * element carrying its target so redirect-only routes can be asserted too.
 */
const React = require('react');
const { Pressable, Text } = require('react-native');

const router = {
  push: jest.fn(),
  replace: jest.fn(),
  back: jest.fn(),
  navigate: jest.fn(),
  dismiss: jest.fn(),
  dismissAll: jest.fn(),
  setParams: jest.fn(),
  canGoBack: jest.fn(() => true),
};

let params = {};
let pathname = '/';

function setParams(next) {
  params = { ...next };
}

function setPathname(next) {
  pathname = next;
}

function resetRouter() {
  Object.values(router).forEach((fn) => fn.mockClear && fn.mockClear());
  params = {};
  pathname = '/';
}

const hrefToString = (href) =>
  typeof href === 'string' ? href : href && href.pathname ? href.pathname : String(href);

function Redirect({ href }) {
  return React.createElement(Text, { testID: 'redirect' }, hrefToString(href));
}

function Link({ href, children, asChild, onPress, ...rest }) {
  const press = () => {
    if (onPress) onPress();
    router.push(href);
  };
  if (asChild && React.isValidElement(children)) {
    return React.cloneElement(children, { onPress: press });
  }
  return React.createElement(Pressable, { ...rest, onPress: press }, children);
}

const Screen = () => null;
function Stack({ children }) {
  return React.createElement(React.Fragment, null, null);
}
Stack.Screen = Screen;
function Tabs() {
  return null;
}
Tabs.Screen = Screen;

function useFocusEffect(effect) {
  React.useEffect(() => effect(), [effect]);
}

const expoRouterMock = {
  __esModule: true,
  router,
  useRouter: () => router,
  useLocalSearchParams: () => params,
  useGlobalSearchParams: () => params,
  useSegments: () => pathname.split('/').filter(Boolean),
  usePathname: () => pathname,
  useNavigation: () => ({ setOptions: jest.fn(), addListener: jest.fn(() => jest.fn()), goBack: router.back }),
  useRootNavigationState: () => ({ key: 'root' }),
  useFocusEffect,
  Redirect,
  Link,
  Stack,
  Tabs,
  Slot: () => null,
};

module.exports = { expoRouterMock, router, setParams, setPathname, resetRouter };
