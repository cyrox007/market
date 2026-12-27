#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
[[ "$MARKET_ANDROID_PILOT_BUILD" == 1 && "$EXPO_PUBLIC_MARKET_ANDROID_PILOT_BUILD" == 1 && "$EXPO_PUBLIC_MARKET_ANDROID_PILOT_ORIGIN" == 'https://localhost:8765' ]]
cd "$root/prototypes/mobile-market"
node --input-type=module - <<'JS'
import {readFileSync} from 'node:fs';
const deps=JSON.parse(readFileSync('package.json')).dependencies,expected=JSON.parse(readFileSync('node_modules/expo/bundledNativeModules.json'));
for(const key of ['expo','react','react-native','react-native-safe-area-context'])if(JSON.parse(readFileSync(`node_modules/${key}/package.json`)).version!==deps[key])throw Error('Pinned dependency mismatch '+key);
for(const key of ['react','react-native'])if(deps[key]!==expected[key])throw Error('SDK compatibility mismatch '+key);
if(expected['react-native-safe-area-context']!=='~'+deps['react-native-safe-area-context'])throw Error('SDK safe-area compatibility mismatch');
JS
[[ -z "$(git ls-files -- android)" ]]
npm exec -- expo prebuild --platform android --no-install --clean --template ./node_modules/expo/template.tgz
git diff --exit-code -- package.json package-lock.json
python3 "$root/scripts/android-pilot/configure-network.py" --android android --certificate "$MARKET_ANDROID_PILOT_FIXTURE_DIR/ca.pem"
grep -Fq 'gradle-9.4.1-bin.zip' android/gradle/wrapper/gradle-wrapper.properties
if [[ "${1:-}" == --prebuild-only ]]; then exit 0; fi
[[ $# == 0 ]]
sdk="${ANDROID_SDK_ROOT:?missing SDK}"
test -d "$sdk/platforms/android-37.0" && test -d "$sdk/ndk/27.1.12297006"
(cd android && ./gradlew :app:assembleRelease --no-daemon --no-parallel --max-workers=2 -PreactNativeArchitectures=x86_64)
engine="$(cd android && ./gradlew :app:dependencyInsight --configuration releaseRuntimeClasspath --dependency hermes-android --console=plain --no-daemon --no-parallel --max-workers=2)"
printf '%s\n' "$engine";grep -Fq 'com.facebook.hermes:hermes-android:260318099.0.5' <<< "$engine"
python3 "$root/scripts/android-pilot/verify-apk.py" --apk android/app/build/outputs/apk/release/app-release.apk --sdk "$sdk" --key android/app/debug.keystore --certificate "$MARKET_ANDROID_PILOT_FIXTURE_DIR/ca.pem" --output "$RUNNER_TEMP/market-android-pilot-proof"
