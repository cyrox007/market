#!/usr/bin/env bash
# Independent x86_64 synthetic build; leave the reviewed arm64 workflow unchanged.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root/prototypes/mobile-market"
export EXPO_NO_TELEMETRY=1 EXPO_OFFLINE=1 CI=1
bash scripts/android-proof.sh --prebuild-only
if [[ "${1:-}" == --prebuild-only ]]; then exit 0; fi
[[ $# == 0 ]]
sdk="${ANDROID_SDK_ROOT:?missing Android SDK}"
test -d "$sdk/platforms/android-37.0" && test -d "$sdk/ndk/27.1.12297006"
(cd android && ./gradlew :app:assembleRelease --no-daemon --no-parallel --max-workers=2 -PreactNativeArchitectures=x86_64)
engine="$(cd android && ./gradlew :app:dependencyInsight --configuration releaseRuntimeClasspath --dependency hermes-android --console=plain --no-daemon --no-parallel --max-workers=2)"
printf '%s\n' "$engine"
grep -Fq 'com.facebook.hermes:hermes-android:260318099.0.5' <<< "$engine"
python3 "$root/scripts/mobile_android_runtime.py" verify --apk android/app/build/outputs/apk/release/app-release.apk --sdk "$sdk" --output "$RUNNER_TEMP/market-android-runtime-proof"
