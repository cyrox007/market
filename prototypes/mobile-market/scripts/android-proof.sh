#!/usr/bin/env bash
# Compile the isolated, synthetic app only. No Metro server, EAS, device, store or release key.
set -euo pipefail
cd "$(dirname "$0")/.."
export EXPO_NO_TELEMETRY=1 EXPO_OFFLINE=1 CI=1
mode="${1:-build}"
if [[ "$mode" != build && "$mode" != --prebuild-only ]]; then
  echo 'Usage: bash scripts/android-proof.sh [--prebuild-only]' >&2; exit 2
fi
if [[ -n "$(git ls-files -- android)" ]]; then
  echo 'Refusing to overwrite tracked native project' >&2; exit 2
fi
node --input-type=module - <<'JS'
import { readFileSync } from 'node:fs';
const read = p => JSON.parse(readFileSync(p, 'utf8'));
const config = read('app.json').expo, deps = read('package.json').dependencies;
const sdk = read('node_modules/expo/bundledNativeModules.json');
if (config.android.package !== 'test.market.nativeprototype' || config.ios.bundleIdentifier !== 'test.market.nativeprototype' || config.updates.enabled !== false || config.android.allowBackup !== false || config.scheme !== 'market-prototype') throw Error('Not the isolated synthetic prototype');
for (const key of ['expo','react','react-native']) if (read(`node_modules/${key}/package.json`).version !== deps[key]) throw Error(`Unpinned ${key}`);
for (const key of ['react','react-native']) if (deps[key] !== sdk[key]) throw Error(`Incompatible ${key}`);
JS
# Build uses the template embedded in the installed, locked Expo package. No remote template.
npm exec -- expo prebuild --platform android --no-install --clean --template ./node_modules/expo/template.tgz
# CNG must not change the pinned dependencies or lockfile.
git diff --exit-code -- package.json package-lock.json
python3 scripts/verify-android-proof.py --prebuild-only
if [[ "$mode" == --prebuild-only ]]; then exit 0; fi

sdk_root="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-}}"
if [[ -z "$sdk_root" || ! -d "$sdk_root/platforms/android-37.0" || ! -d "$sdk_root/ndk/27.1.12297006" || ! -x "$sdk_root/build-tools/37.0.0/aapt" || ! -x "$sdk_root/build-tools/37.0.0/apksigner" ]] || ! command -v javac >/dev/null || ! command -v keytool >/dev/null; then
  echo 'Missing pinned Android SDK platform/build tools/NDK or full JDK; no APK built' >&2; exit 2
fi
export ANDROID_HOME="$sdk_root" ANDROID_SDK_ROOT="$sdk_root"
# Release VARIANT embeds production JS/Hermes; the stock synthetic debug key is intentionally used.
# Limit to arm64 to avoid a multi-ABI expensive compile. This is not a store-release build.
(cd android && ./gradlew :app:assembleRelease --no-daemon --no-parallel --max-workers=2 -PreactNativeArchitectures=arm64-v8a)
apk=android/app/build/outputs/apk/release/app-release.apk
test -s "$apk"
# Show the actual resolved Gradle engine, not merely the declared dependency.
engine_resolution="$(cd android && ./gradlew :app:dependencyInsight --configuration releaseRuntimeClasspath --dependency hermes-android --console=plain --no-daemon --no-parallel --max-workers=2)"
printf '%s\n' "$engine_resolution"
grep -Fq 'com.facebook.hermes:hermes-android:260318099.0.5' <<< "$engine_resolution"
mkdir -p dist/native-proof
python3 scripts/verify-android-proof.py --apk "$apk" --sdk "$sdk_root" --report dist/native-proof/proof.json
cp "$apk" dist/native-proof/market-native-synthetic-arm64.apk
