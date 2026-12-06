#!/usr/bin/env bash
# Build APK EWS Monitor lalu terbitkan ke downloads/ untuk halaman unduh di landing page (#unduh).
# Pemakaian: bin/release-apk.sh   (naikkan versionCode & versionName di android/app/build.gradle dulu)
# Setelah itu commit downloads/ dan deploy.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
export JAVA_HOME="${JAVA_HOME:-/Applications/Android Studio.app/Contents/jbr/Contents/Home}"
SDK="${ANDROID_HOME:-$HOME/Library/Android/sdk}"

(cd "$ROOT/android" && ./gradlew assembleRelease -q)
APK="$ROOT/android/app/build/outputs/apk/release/app-release.apk"

GRADLE="$ROOT/android/app/build.gradle"
VERSION_NAME=$(sed -nE "s/^[[:space:]]*versionName '([^']+)'.*/\1/p" "$GRADLE")
VERSION_CODE=$(sed -nE 's/^[[:space:]]*versionCode ([0-9]+).*/\1/p' "$GRADLE")
MIN_SDK=$(sed -nE 's/^[[:space:]]*minSdk ([0-9]+).*/\1/p' "$GRADLE")
APKSIGNER=$(ls -d "$SDK"/build-tools/*/apksigner | sort -V | tail -1)
CERT=$("$APKSIGNER" verify --print-certs "$APK" 2>/dev/null | sed -nE 's/.*SHA-256 digest: ([0-9a-f]+)/\1/p' | head -1 \
    | tr 'a-f' 'A-F' | sed -E 's/(..)/\1:/g; s/:$//')

mkdir -p "$ROOT/downloads"
cp "$APK" "$ROOT/downloads/ews-monitor.apk"
SIZE=$(wc -c < "$ROOT/downloads/ews-monitor.apk" | tr -d ' ')
SHA=$(shasum -a 256 "$ROOT/downloads/ews-monitor.apk" | cut -d' ' -f1)
cat > "$ROOT/downloads/ews-monitor.json" <<JSON
{
    "version_name": "$VERSION_NAME",
    "version_code": $VERSION_CODE,
    "min_sdk": $MIN_SDK,
    "size": $SIZE,
    "sha256": "$SHA",
    "cert_sha256": "$CERT",
    "released_at": "$(date +%Y-%m-%d)"
}
JSON
cp "$APK" "$ROOT/android/dist/ews-monitor-$VERSION_NAME.apk" 2>/dev/null || true
echo "Terbit: downloads/ews-monitor.apk  v$VERSION_NAME ($VERSION_CODE), $SIZE byte"
