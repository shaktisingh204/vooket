#!/bin/bash
set -uo pipefail
# Usage: scripts/deploy/build-apks.sh <work-dir>   (APPS="vendor-app" to build one app)
B="$1"; REPO=/Users/harshkhandelwal/vooket
export JAVA_HOME=/Library/Java/JavaVirtualMachines/microsoft-17.jdk/Contents/Home
export ANDROID_HOME=$HOME/Library/Android/sdk
export EXPO_PUBLIC_API_BASE_URL=https://newapi.vooket.com/api/v1
export EXPO_PUBLIC_DATA_SOURCE=api
export EXPO_PUBLIC_REVERB_APP_KEY=$(grep ^REVERB_APP_KEY= $HOME/.vooket/deploy-secrets.env | cut -d= -f2)
export EXPO_PUBLIC_REVERB_HOST=newapi.vooket.com EXPO_PUBLIC_REVERB_PORT=443 EXPO_PUBLIC_REVERB_SCHEME=https
export VENDOR_APP_NAME="Vooket Vendor" APP_NAME="Vooket Partner"
export NODE_ENV=production CI=1
# Stale Metro transforms keep old EXPO_PUBLIC_* values (API URL), so start clean.
# Final APKs live in ~/vooket/apks; every build deletes the old ones first.
DEST=$REPO/apks; mkdir -p "$DEST" "$B/out"
apkname() { case $1 in customer-app-optimized) echo Customer;; vendor-app) echo Vendor;; delivery-app) echo Partner;; *) echo $1;; esac; }
for app in ${APPS:-customer-app-optimized vendor-app delivery-app}; do rm -f "$DEST/Vooket-$(apkname $app).apk" "$B/out/$app.apk"; done
echo "old APKs deleted"
rm -rf "${TMPDIR:-/tmp}"/metro-cache "${TMPDIR:-/tmp}"/metro-file-map-*
for app in ${APPS:-customer-app-optimized vendor-app delivery-app}; do
  echo "===== $app $(date +%T)"
  W=$B/$app; rm -rf $W; mkdir -p $W
  (cd $REPO && git archive HEAD $app | tar -x -C $B) 
  cp -Rc $REPO/$app/node_modules $W/node_modules
  cd $W
  npx expo prebuild --platform android --no-install --clean > $B/$app.prebuild.log 2>&1 || { echo "PREBUILD FAILED"; tail -20 $B/$app.prebuild.log; continue; }
  cd android
  echo "org.gradle.jvmargs=-Xmx4g -XX:MaxMetaspaceSize=1g" >> gradle.properties
  sed -i "" "s/^reactNativeArchitectures=.*/reactNativeArchitectures=armeabi-v7a,arm64-v8a/" gradle.properties
  if [ -d ../node_modules/react-native-worklets ]; then ./gradlew :react-native-worklets:assembleRelease --no-daemon -q > $B/$app.worklets.log 2>&1 || { echo "WORKLETS FAILED"; tail -20 $B/$app.worklets.log; }
    for so in ../node_modules/react-native-worklets/android/build/intermediates/cxx/RelWithDebInfo/*/obj/*/libworklets.so; do abi=$(basename $(dirname $so)); mkdir -p ../node_modules/react-native-worklets/android/build/intermediates/cmake/release/obj/$abi; cp $so ../node_modules/react-native-worklets/android/build/intermediates/cmake/release/obj/$abi/; done
    echo "worklets libs staged: $(ls ../node_modules/react-native-worklets/android/build/intermediates/cmake/release/obj 2>/dev/null | tr '\n' ' ')"
  fi
  ./gradlew assembleRelease --no-daemon -q > $B/$app.gradle.log 2>&1 || { echo "GRADLE FAILED"; grep -E "error|FAILED|What went wrong" -A3 $B/$app.gradle.log | head -30; continue; }
  APK=$(ls app/build/outputs/apk/release/*.apk | head -1)
  cp "$APK" $B/out/$app.apk && echo "OK $app $(du -h $B/out/$app.apk | cut -f1) $(date +%T)"
  # Only ship an APK whose bundle points at the configured API host.
  HOST=${EXPO_PUBLIC_API_BASE_URL#https://}; HOST=${HOST%%/*}
  nw=$(unzip -p $B/out/$app.apk assets/index.android.bundle | grep -ac "$HOST" || true)
  if [ "${nw:-0}" -ge 1 ]; then cp $B/out/$app.apk "$DEST/Vooket-$(apkname $app).apk"; echo "  -> $DEST/Vooket-$(apkname $app).apk (API $HOST)"; else echo "  !! $app bundle does not contain $HOST, not copied"; fi
done
echo "===== ALL DONE $(date +%T)"
