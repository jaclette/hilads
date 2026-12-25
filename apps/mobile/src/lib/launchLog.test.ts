import { test } from 'node:test';
import assert from 'node:assert/strict';
import { abandoned, segments, stateEvent } from './launchLog.ts';

const A = (t: number, e: string) => ({ timestamp: t, message: `Updates state change: ${e}, context = {}` });
const I = (t: number, e: string) => ({ timestamp: t, message: `Updates state change: state = idle, event = ${e}, context = {}` });

test('reads the event on Android and iOS, ignores other lines', () => {
  assert.equal(stateEvent('Updates state change: check, context = {"a":1}'), 'check');
  assert.equal(stateEvent('Updates state change: state = checking, event = checkCompleteUnavailable, context = x'), 'checkCompleteUnavailable');
  assert.equal(stateEvent('AppController appLoaderTask didLoadAsset'), null);
});

test('one segment per native start; only the first check and download count', () => {
  const s = segments([
    A(100, 'startStartup'), A(150, 'check'), A(400, 'checkCompleteAvailable'), A(410, 'download'), A(3000, 'downloadCompleteWithUpdate'), A(3100, 'endStartup'),
    A(9000, 'check'), A(9200, 'checkCompleteUnavailable'),              // a later check (back from the background)
    I(20000, 'startStartup'), I(20050, 'check'),                       // killed while checking
    I(40000, 'startStartup'), I(40020, 'check'), I(40100, 'checkError'),
  ]);
  assert.equal(s.length, 3);
  assert.deepEqual([s[0].checkAt, s[0].checkEnd, s[0].checkResult, s[0].downloadAt, s[0].downloadEnd, s[0].downloadResult], [150, 400, 'available', 410, 3000, 'downloaded']);
  assert.equal(s[1].checkEnd, null);
  assert.equal(s[2].checkResult, 'error');
});

test('a native start with no JS start before the next one is abandoned', () => {
  const s = segments([A(100, 'startStartup'), A(150, 'check'), A(5000, 'checkCompleteAvailable'), A(5010, 'download'), A(8000, 'startStartup')]);
  assert.deepEqual(abandoned(s[0], 8000, []), { phase: 'download', waited_ms: 4910 });
  assert.equal(abandoned(s[0], 8000, [5100]), null);
  assert.equal(abandoned(s[1], null, [8200]), null);
});
