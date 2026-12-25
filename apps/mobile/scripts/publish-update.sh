#!/usr/bin/env bash
# The ONLY way to publish an app update (2026-12-14, after iPhones on the App Store build sat on runtime 2.2.0
# for a week while every update went to 2.2.2 and nobody saw it).
#
#   scripts/publish-update.sh -m "What changed (commit)" [-p ios|android|all] [--critical] [--dry-run]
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
#
# Rules (owner, 2026-12-21, after app.json moved to runtime 2.2.7 and a report still said 2.2.2):
#  a. STOP when app.json's runtime is not a live runtime in store-builds.json, or when a local .ipa/.aab carries a
#     runtime store-builds.json doesn't list (a new build nobody registered).
#  b. After publishing, one line per runtime: the update id Expo serves and the store builds it reaches. The report
#     to the owner copies those lines.
#  c. A native dependency added or changed since the last runtime change (package.json) STOPS the publish unless
#     --native-ok: the new code must check for the module (requireOptionalNativeModule) and fall back on older
#     runtimes, and the report names which builds get the fallback.
#  d. The commit that last changed app.json's runtimeVersion must also change store-builds.json (else STOP).
set -euo pipefail
cd "$(dirname "$0")/.."

MSG=""; PLATFORM="all"; DRY=0; NATIVE_OK=0; CRITICAL=0
while [ $# -gt 0 ]; do
  case "$1" in
    -m) MSG="$2"; shift 2 ;;
    -p) PLATFORM="$2"; shift 2 ;;
    --dry-run) DRY=1; shift ;;
    --native-ok) NATIVE_OK=1; shift ;;
    --critical) CRITICAL=1; shift ;;
    *) echo "Unknown argument: $1" >&2; exit 2 ;;
  esac
done
[ -n "$MSG" ] || { echo 'Usage: scripts/publish-update.sh -m "message" [-p ios|android|all] [--critical] [--dry-run]' >&2; exit 2; }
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
# Rule a: a local artifact newer than every registered build must be registered (old, retired builds are ignored).
for (plat, b), (rt, f) in sorted(local.items()):
    if want not in (plat, 'all') or rt is None or not str(b).isdigit(): continue
    newest = max(int(x['build']) for x in cfg[plat] if str(x['build']).isdigit())
    if int(b) > newest:
        print(f"   STOP: {f} ({plat} build {b}) (runtime {rt}) is newer than every build in store-builds.json: add it there", file=sys.stderr); bad = True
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

# ── Rules c and d: native code and runtime changes ───────────────────────────
RT_COMMIT=$(git log -1 --format=%h -G'"runtimeVersion"' -- app.json)
if [ -n "$RT_COMMIT" ] && ! git show --name-only --format= "$RT_COMMIT" | grep -q 'apps/mobile/store-builds.json'; then
  echo "   STOP (rule d): commit $RT_COMMIT changed app.json's runtimeVersion without store-builds.json"; exit 1
fi
NATIVE=$(python3 scripts/native-deps-since.py "$RT_COMMIT")
if [ -n "$NATIVE" ]; then
  echo "== Native dependencies changed since the last runtime change ($RT_COMMIT): $NATIVE"
  [ "$NATIVE_OK" = 1 ] || { echo "   STOP (rule c): guard them with requireOptionalNativeModule, then rerun with --native-ok (or make a new store build and runtime)"; exit 1; }
fi
echo "== Will publish to:"; sed 's/^/   /' "$WORK/targets"
echo "== Critical: $([ "$CRITICAL" = 1 ] && echo 'YES (extra.updateCritical = true: builds that read it make the player wait for it)' || echo no)"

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
  python3 - "$p" "$rt" "$CRITICAL" <<'EOF'
import json, sys
p, rt, critical = sys.argv[1], sys.argv[2], sys.argv[3] == '1'
a = json.load(open('app.json'))
a['expo'].setdefault(p, {})['runtimeVersion'] = rt
# --critical (2026-12-25): the app reads it in the update's manifest (extra.expoClient.extra.updateCritical).
a['expo'].setdefault('extra', {})['updateCritical'] = critical
open('app.json', 'w').write(json.dumps(a, indent=2, ensure_ascii=False) + '\n')
EOF
  npx eas update --channel production --environment production --platform "$p" --non-interactive --message "$MSG ($p $rt)" 2>&1 | tee "$WORK/eas-$p-$rt.log"
  restore
  # The bundle size, recorded per publish (2026-12-25): eas update leaves its export in dist/. gzip -9 approximates
  # what a phone downloads for the code; assets are only fetched when they changed.
  hbc=$(ls dist/_expo/static/js/"$p"/*.hbc 2>/dev/null | head -1 || true)
  bytes=0; gz=0
  if [ -n "$hbc" ]; then bytes=$(stat -f%z "$hbc"); gz=$(gzip -9c "$hbc" | wc -c | tr -d ' '); fi
  assets_kb=$(du -sk dist/assets 2>/dev/null | cut -f1 || echo 0)
  group=$(grep "Update group ID" "$WORK/eas-$p-$rt.log" | awk '{print $4}' | tail -1 || true)
  uid=$(grep -iE "^(ios|android) update ID" "$WORK/eas-$p-$rt.log" | awk '{print $4}' | tail -1 || true)
  echo "   size: bundle $((bytes / 1024)) KB, gzip $((gz / 1024)) KB, assets $assets_kb KB"
  python3 -c '
import json, sys, datetime
p, rt, group, uid, b, gz, akb, crit, msg = sys.argv[1:]
print(json.dumps({"at": datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"), "platform": p, "runtime": rt,
                  "group": group or None, "update_id": uid or None, "bundle_bytes": int(b), "bundle_gzip_bytes": int(gz),
                  "assets_kb": int(akb), "critical": crit == "1", "message": msg}, ensure_ascii=False))' \
    "$p" "$rt" "$group" "$uid" "$bytes" "$gz" "$assets_kb" "$CRITICAL" "$MSG" >> scripts/update-history.jsonl
  # The update's name for the Admin chart marks ("App update: …"): the backend reads ../../backend/api/data/app-updates.jsonl
  # (committed with update-history.jsonl; a new name shows after the next Render deploy).
  [ -n "$uid" ] && python3 -c '
import json, sys, datetime
p, rt, group, uid, msg, commit = sys.argv[1:]
print(json.dumps({"at": datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"), "platform": p, "runtime": rt,
                  "group": group or None, "update_id": uid, "message": msg, "commit": commit or None}, ensure_ascii=False))' \
    "$p" "$rt" "$group" "$uid" "$MSG" "$(git rev-parse HEAD 2>/dev/null)" >> ../../backend/api/data/app-updates.jsonl
done < "$WORK/targets"

# ── 4. Check with Expo what phones get now ───────────────────────────────────
echo "== After: what phones get now"
fail=0
while read -r p rt; do
  now=$(live_update "$p" "$rt"); created=$(echo "$now" | awk '{print $2}')
  ok=$([ "$created" \> "$STARTED" ] && echo ok || echo "NOT THE NEW UPDATE")
  [ "$ok" = ok ] || fail=1
  prev=$(grep "^   $p $rt:" "$WORK/before" | awk '{print $5}')
  builds=$(python3 -c "import json; print(', '.join(b['version']+' ('+b['build']+')' for b in json.load(open('store-builds.json'))['$p'] if b['runtime']=='$rt' and not b.get('skip')))")
  echo "   $p $rt: $now  $ok  -> reaches $p $builds"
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
