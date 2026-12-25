/**
 * The native update log, read at launch (owner, 2026-12-25): pure parsing, no React Native, so it runs under
 * node --test (launchLog.test.ts). expo-updates writes one line per state change of its startup procedure
 * ("Updates state change: check, …" on Android, "… state = idle, event = check, …" on iOS) to a file that lives
 * across launches. A native start (startStartup) begins a segment; in it the first check and the first download
 * are the launch's own (a later check in the same segment is the one made on coming back from the background).
 */

export type LogLine = { timestamp: number; message: string };

export type Segment = {
  start: number;                       // startStartup
  checkAt: number | null;              // check started
  checkEnd: number | null;
  checkResult: 'available' | 'none' | 'error' | null;
  downloadAt: number | null;
  downloadEnd: number | null;
  downloadResult: 'downloaded' | 'rollback' | 'nothing' | 'error' | null;
  last: number;                        // the segment's last line
};

/** The state machine's event in a log line, or null for any other line. */
export function stateEvent(message: string): string | null {
  if (!message.includes('Updates state change')) return null;
  const ios = /event = (\w+)/.exec(message);
  if (ios) return ios[1];
  const android = /Updates state change: (\w+)/.exec(message);
  return android ? android[1] : null;
}

const CHECK_END: Record<string, Segment['checkResult']> = {
  checkCompleteAvailable: 'available', checkCompleteWithUpdate: 'available', checkCompleteWithRollback: 'available',
  checkCompleteUnavailable: 'none', checkError: 'error',
};
const DOWNLOAD_END: Record<string, Segment['downloadResult']> = {
  downloadCompleteWithUpdate: 'downloaded', downloadCompleteWithRollback: 'rollback',
  downloadCompleteUnavailable: 'nothing', downloadError: 'error',
};

/** The native starts found in the log, oldest first. */
export function segments(lines: LogLine[]): Segment[] {
  const out: Segment[] = [];
  let cur: Segment | null = null;
  for (const l of [...lines].sort((a, b) => a.timestamp - b.timestamp)) {
    const e = stateEvent(l.message);
    if (!e) continue;
    if (e === 'startStartup') {
      cur = { start: l.timestamp, checkAt: null, checkEnd: null, checkResult: null, downloadAt: null, downloadEnd: null, downloadResult: null, last: l.timestamp };
      out.push(cur);
      continue;
    }
    if (!cur) continue;
    cur.last = l.timestamp;
    if (e === 'check' && cur.checkAt === null) cur.checkAt = l.timestamp;
    else if (e in CHECK_END && cur.checkAt !== null && cur.checkEnd === null) { cur.checkEnd = l.timestamp; cur.checkResult = CHECK_END[e]; }
    else if (e === 'download' && cur.downloadAt === null) cur.downloadAt = l.timestamp;
    else if (e in DOWNLOAD_END && cur.downloadAt !== null && cur.downloadEnd === null) { cur.downloadEnd = l.timestamp; cur.downloadResult = DOWNLOAD_END[e]; }
  }
  return out;
}

/**
 * A past native start that never reached our code (no JS start recorded between it and the next native start):
 * the player left on the splash. Phase: where the wait was when the log stops.
 */
export function abandoned(seg: Segment, nextStart: number | null, jsStarts: number[]): null | { phase: 'check' | 'download' | 'other'; waited_ms: number } {
  const end = nextStart ?? Number.POSITIVE_INFINITY;
  if (jsStarts.some(t => t >= seg.start && t < end)) return null;
  const phase = seg.checkAt !== null && seg.checkEnd === null ? 'check'
    : seg.downloadAt !== null && seg.downloadEnd === null ? 'download' : 'other';
  return { phase, waited_ms: Math.max(0, seg.last - seg.start) };
}
