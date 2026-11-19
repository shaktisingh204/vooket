/**
 * Icon packs ship thousands of ESM components; tests only need something
 * renderable, so every named export resolves to a plain empty View.
 */
const React = require('react');
const { View } = require('react-native');

const Icon = (props) => React.createElement(View, { testID: props.testID });

module.exports = new Proxy(
  { __esModule: true, default: Icon },
  { get: (target, key) => (key in target ? target[key] : Icon) },
);
