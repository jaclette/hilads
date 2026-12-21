"""Rule c of publish-update.sh: native dependencies (package.json) added or changed since a commit (the last runtime
change). Prints them as name@version, space-separated; nothing when none. Usage: native-deps-since.py <commit>"""
import json, re, subprocess, sys

commit = sys.argv[1] if len(sys.argv) > 1 else ''
old = {}
if commit:
    out = subprocess.run(['git', 'show', f'{commit}:apps/mobile/package.json'], capture_output=True, text=True).stdout
    old = json.loads(out or '{}').get('dependencies', {})
new = json.load(open('package.json')).get('dependencies', {})
native = re.compile(r'^(expo-|react-native-|@react-native|@expo/|@sentry/react-native|@shopify/)')
print(' '.join(f'{k}@{v}' for k, v in sorted(new.items()) if native.match(k) and old.get(k) != v))
