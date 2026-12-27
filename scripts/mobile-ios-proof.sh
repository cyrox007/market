#!/usr/bin/env bash
# Isolated #283 CNG and native simulator compile. Never EAS/store/device/signing.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root/prototypes/mobile-market"
export EXPO_NO_TELEMETRY=1 EXPO_OFFLINE=1 CI=1 COCOAPODS_DISABLE_STATS=true
mode="${1:-build}"
if [[ "$mode" != build && "$mode" != --prebuild-only ]]; then
  echo 'Usage: bash scripts/mobile-ios-proof.sh [--prebuild-only]' >&2; exit 2
fi
if [[ -n "$(git ls-files -- ios)" ]]; then
  echo 'Refusing to overwrite tracked native project' >&2; exit 2
fi
node --input-type=module - <<'JS'
import { readFileSync } from 'node:fs';
const read = p => JSON.parse(readFileSync(p, 'utf8'));
const config = read('app.json').expo, deps = read('package.json').dependencies;
const sdk = read('node_modules/expo/bundledNativeModules.json');
if (config.ios.bundleIdentifier !== 'test.market.nativeprototype' || config.android.package !== config.ios.bundleIdentifier ||
    config.updates.enabled !== false || config.scheme !== 'market-prototype' || config.ios.supportsTablet !== false) throw Error('Not the isolated synthetic prototype');
for (const key of ['expo','react','react-native']) if (read(`node_modules/${key}/package.json`).version !== deps[key]) throw Error(`Unpinned ${key}`);
for (const key of ['react','react-native']) if (deps[key] !== sdk[key]) throw Error(`Incompatible ${key}`);
JS
# Expo 58 supports iOS CNG on Linux; CocoaPods/Xcode compilation remains macOS-only.
npm exec -- expo prebuild --platform ios --no-install --clean --template ./node_modules/expo/template.tgz
git diff --exit-code -- package.json package-lock.json
python3 "$root/scripts/verify_mobile_ios_proof.py" --prototype "$PWD"
if [[ "$mode" == --prebuild-only ]]; then exit 0; fi

if [[ "$(uname -s)" != Darwin || "$(uname -m)" != arm64 ]] || ! command -v xcodebuild >/dev/null || ! command -v pod >/dev/null; then
  echo 'Required standard macOS arm64 Xcode/CocoaPods environment unavailable; no native iOS build' >&2; exit 2
fi
xcodebuild -version
[[ "$(xcodebuild -version | head -n1)" == 'Xcode 26.4.1' ]] || { echo 'Xcode 26.4.1 required' >&2; exit 2; }
[[ "$(xcrun --sdk iphonesimulator --show-sdk-version)" == '26.4' ]] || { echo 'iOS Simulator SDK 26.4 required' >&2; exit 2; }
[[ "$(pod --version)" == '1.17.0' ]] || { echo 'CocoaPods 1.17.0 required' >&2; exit 2; }
xcodebuild -showsdks
# Only official CocoaPods/RN dependency installation from the locked Expo template.
(cd ios && pod install)
test -s ios/Podfile.lock
git diff --exit-code -- package.json package-lock.json
mkdir -p dist/native-ios-proof
derived="$(mktemp -d "$PWD/dist/ios-proof-build.XXXXXX")"
trap 'rm -rf -- "$derived"' EXIT
# Release embeds JS/Hermes and does not rely on running Metro.
# No Apple signing identity, provisioning profile, device or store API.
xcodebuild -workspace ios/MarketPrototype.xcworkspace -scheme MarketPrototype -configuration Release \
  -sdk iphonesimulator -destination 'generic/platform=iOS Simulator' -derivedDataPath "$derived" \
  -jobs 2 ARCHS=arm64 ONLY_ACTIVE_ARCH=NO CODE_SIGNING_ALLOWED=NO CODE_SIGNING_REQUIRED=NO \
  CODE_SIGN_IDENTITY= DEVELOPMENT_TEAM= build
app="$derived/Build/Products/Release-iphonesimulator/MarketPrototype.app"
test -s "$app/MarketPrototype"
test -s "$app/main.jsbundle"
linked="$(xcrun otool -L "$app/MarketPrototype")"
printf '%s\n' "$linked"
grep -Fq '@rpath/hermesvm.framework/hermesvm' <<< "$linked"
# Diagnostic evidence from the real compiled binary, not a reconstruction.
xcrun vtool -show-build "$app/MarketPrototype"
framework="$app/Frameworks/hermesvm.framework/hermesvm"
test -s "$framework"
# Apple lipo -remove can preserve a single-slice FAT wrapper after stripping.
# Print independent tool/header diagnostics and require exactly arm64 on the real file.
file "$framework"
od -An -tx1 -N40 "$framework"
xcrun otool -hv "$framework"
archs="$(xcrun lipo -archs "$framework")"
printf 'Embedded Hermes framework architectures: %s\n' "$archs"
[[ "$archs" == arm64 ]]
xcrun vtool -show-build "$framework"
grep -E '^[[:space:]]*(PRODUCT_BUNDLE_IDENTIFIER|IPHONEOS_DEPLOYMENT_TARGET)[[:space:]]*=' ios/MarketPrototype.xcodeproj/project.pbxproj
archive="$PWD/dist/native-ios-proof/market-native-synthetic-ios-simulator-arm64.zip"
test ! -e "$archive"
ditto -c -k --sequesterRsrc --keepParent "$app" "$archive"
python3 "$root/scripts/verify_mobile_ios_proof.py" --prototype "$PWD" --app "$app" --archive "$archive" --report "$PWD/dist/native-ios-proof/proof.json"
cp ios/Podfile.lock dist/native-ios-proof/Podfile.lock
