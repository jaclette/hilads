#!/usr/bin/env bash
# The ONLY way to publish an app update (2026-12-14, after iPhones on the App Store build sat on runtime 2.2.0
# for a week while every update went to 2.2.2 and nobody saw it).
#
#   scripts/publish-update.sh -m "What changed (commit)" [-p ios|android|all] [--dry-run]
#
# 1. Prints the builds live in the stores (store-builds.json) with their update runtime, checked against the
#    local .ipa / .aab when present: stops on any mismatch, and when the runtime app.json would publish to is
#    not one of them.
# 2. Exports .env.local (eas update ignores it: EXPO_NO_DOTENV) and checks a fresh bundle: api.hilads.live in,
#    localhost:8080 out.
# 3. Publishes once per platform and per live runtime (app.json's runtime set for that one publish, then restored
#    exactly), never to a runtime marked "skip".
# 4. Asks Expo, for each platform and runtime, which update a phone gets now: stops if it isn't the one just
#    published, and checks the skipped runtimes got nothing. Prints the rollback command for each.
set -euo pipefail
cd "$(dirname "$0")/.."

MSG=""; PLATFORM="all"; DRY=0
while [ $# -gt 0 ]; do
  case "$1" in
    -m) MSG="$2"; shift 2 ;;
    -p) PLATFORM="$2"; shift 2 ;;
    --dry-run) DRY=1; shift ;;
    *) echo "Unknown argument: $1" >&2; exit 2 ;;
  esac
done
[ -n "$MSG" ] || { echo 'Usage: scripts/publish-update.sh -m "message" [-p ios|android|all] [--dry-run]' >&2; exit 2; }
case "$PLATFORM" in ios|android|all) ;; *) echo "-p must be ios, android or all" >&2; exit 2 ;; esac

PROJECT_ID=$(python3 -c "import json;print(json.load(open('app.json'))['expo']['extra']['eas']['projectId'])")
WORK=$(mktemp -d "${TMPDIR:-/tmp}/publish-update.XXXX")
cp app.json "$WORK/app.json.orig"
restore() { cp "$WORK/app.json.orig" app.json; }
trap 'restore; rm -rf "$WORK"' EXIT

# What a phone on (platform, runtime) gets from Expo right now: "<update id> <created> <group>", or a directive.
live_update() {
  curl -s -m 20 "https://u.expo.dev/$PROJECT_ID" -H "expo-platform: $1" -H "expo-runtime-version: $2" \
    -H "expo-channel-name: production" -H "expo-protocol-version: 1" -H "accept: multipart/mixed" | python3 -c '
import sys, re, json
r = sys.stdin.read()
m = re.search(r"name=\"manifest\".*?\r?\n\r?\n(\{.*?\})\r?\n--", r, re.S)
if m:
    j = json.loads(m.group(1)); print(j.get("id"), j.get("createdAt"), (j.get("metadata") or {}).get("updateGroup") or "-")
else:
    d = re.search(r"\"type\":\"(\w+)\"", r); print("none", "-", d.group(1) if d else "no-update")'
}

# ── 1. Live store builds and their runtimes ──────────────────────────────────
echo "== Live store builds (store-builds.json)"
python3 - "$PLATFORM" > "$WORK/targets" <<'EOF'
import json, sys, glob, subprocess, zipfile, plistlib, os
want = sys.argv[1]
cfg = json.load(open('store-builds.json'))
app = json.load(open('app.json'))['expo']

def ipa_runtime(path):
    z = zipfile.ZipFile(path)
    info = next(n for n in z.namelist() if n.endswith('.app/Info.plist') and n.count('/') == 2)
    expo = next(n for n in z.namelist() if n.endswith('.app/Expo.plist') and n.count('/') == 2)
    i = plistlib.loads(z.read(info)); e = plistlib.loads(z.read(expo))
    return i.get('CFBundleVersion'), e.get('EXUpdatesRuntimeVersion')

def aab_runtime(path):
    c = json.loads(zipfile.ZipFile(path).read('base/assets/app.config'))
    rt = c.get('android', {}).get('runtimeVersion') or c.get('runtimeVersion')
    if isinstance(rt, dict): rt = c.get('version') if rt.get('policy') == 'appVersion' else None
    return str(c.get('android', {}).get('versionCode')), rt

local = {}
for f in glob.glob('build-*.ipa'):
    try: b, rt = ipa_runtime(f); local[('ios', b)] = (rt, f)
    except Exception: pass
for f in glob.glob('build-*.aab'):
    try: b, rt = aab_runtime(f); local[('android', b)] = (rt, f)
    except Exception: pass

bad = False
for plat in ('ios', 'android'):
    if want not in (plat, 'all'): continue
    for b in cfg[plat]:
        seen = local.get((plat, b['build']))
        check = ''
        if seen:
            check = f"(checked in {seen[1]}: {seen[0]})"
            if seen[0] != b['runtime']: check += '  <-- MISMATCH'; bad = True
        elif b['build'] != 'next':
            check = '(no local artifact to check)'
        skip = f"  SKIP: {b['skip']}" if b.get('skip') else ''
        print(f"   {plat:8} {b['version']:6} build {b['build']:5} runtime {b['runtime']:6} {check}{skip}", file=sys.stderr)
        if not b.get('skip'): print(plat, b['runtime'])
    rt = app.get(plat, {}).get('runtimeVersion') or app.get('runtimeVersion')
    if isinstance(rt, dict): rt = app.get('version') if rt.get('policy') == 'appVersion' else None
    live = {b['runtime'] for b in cfg[plat] if not b.get('skip')}
    if rt not in live:
        print(f"   STOP: app.json's {plat} runtime is {rt}, no live {plat} build is on it", file=sys.stderr); bad = True
if bad: sys.exit(1)
EOF
sort -u "$WORK/targets" -o "$WORK/targets"
echo "== Will publish to:"; sed 's/^/   /' "$WORK/targets"

echo "== Before: what phones get now (rollback points)"
while read -r p rt; do echo "   $p $rt: $(live_update "$p" "$rt")"; done < "$WORK/targets" | tee "$WORK/before"

# ── 2. Environment and bundle check ──────────────────────────────────────────
set -a; . ./.env.local; set +a
echo "== Bundle check (api.hilads.live in, localhost:8080 out)"
for p in $( [ "$PLATFORM" = all ] && echo ios android || echo "$PLATFORM" ); do
  EXPO_NO_DOTENV=1 npx expo export --platform "$p" --no-bytecode --output-dir "$WORK/export-$p" > "$WORK/export-$p.log" 2>&1 \
    || { echo "   $p: export failed:"; tail -20 "$WORK/export-$p.log"; exit 1; }
  api=$({ grep -rho "https://api.hilads.live" "$WORK/export-$p" || true; } | wc -l | tr -d ' ')
  loc=$({ grep -rho "localhost:8080" "$WORK/export-$p" || true; } | wc -l | tr -d ' ')
  echo "   $p: api.hilads.live x$api, localhost:8080 x$loc"
  [ "$api" -ge 1 ] && [ "$loc" -eq 0 ] || { echo "   STOP: wrong API URL in the $p bundle"; exit 1; }
done

if [ "$DRY" = 1 ]; then echo "== Dry run: nothing published"; exit 0; fi

# ── 3. Publish once per platform and runtime ─────────────────────────────────
STARTED=$(date -u +%Y-%m-%dT%H:%M:%SZ)
while read -r p rt; do
  echo "== Publishing $p, runtime $rt"
  python3 - "$p" "$rt" <<'EOF'
import json, sys
p, rt = sys.argv[1], sys.argv[2]
a = json.load(open('app.json'))
a['expo'].setdefault(p, {})['runtimeVersion'] = rt
open('app.json', 'w').write(json.dumps(a, indent=2, ensure_ascii=False) + '\n')
EOF
  npx eas update --channel production --environment production --platform "$p" --non-interactive --message "$MSG ($p $rt)"
  restore
done < "$WORK/targets"

# ── 4. Check with Expo what phones get now ───────────────────────────────────
echo "== After: what phones get now"
fail=0
while read -r p rt; do
  now=$(live_update "$p" "$rt"); created=$(echo "$now" | awk '{print $2}')
  ok=$([ "$created" \> "$STARTED" ] && echo ok || echo "NOT THE NEW UPDATE")
  [ "$ok" = ok ] || fail=1
  prev=$(grep "^   $p $rt:" "$WORK/before" | awk '{print $5}')
  echo "   $p $rt: $now  $ok"
  echo "      rollback: npx eas update:republish --group $prev --platform $p --destination-branch production --non-interactive -m \"Rollback $p $rt\""
done < "$WORK/targets"
echo "== Skipped runtimes (must not have changed)"
python3 -c "
import json
for p in ('ios','android'):
    for b in json.load(open('store-builds.json'))[p]:
        if b.get('skip'): print(p, b['runtime'])" | while read -r p rt; do echo "   $p $rt: $(live_update "$p" "$rt")"; done
[ "$fail" = 0 ] || { echo "STOP: at least one live runtime does not serve the new update"; exit 1; }
echo "== Done. app.json restored."
