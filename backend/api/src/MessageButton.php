<?php

declare(strict_types=1);

/**
 * One action button under a private message from @jaclette's welcome or from @hilads (owner, 2026-12-26). The message
 * payload carries `button: {dest, proofId?, rightId?}`; the apps draw it with their own label for the destination, in
 * the reader's language (no free text, no links). An app that doesn't know `button` shows the message without it.
 *
 * Destinations: today (Today, the current challenge at the top), photo (the photo screen), profile_photo (the profile
 * editor on the photo), winner_form (the day's winner's form, rightId), friends, invite (the invite sheet),
 * photo_view (one photo, proofId), trip (the Trip tab), reply (the reply field of the chat).
 */
final class MessageButton
{
    /** dest => the English label the apps show (the Admin menus show it too). */
    public const DESTS = [
        'today'         => "Take today's photo",
        'photo'         => 'Take my photo',
        'profile_photo' => 'Add my photo',
        'winner_form'   => "Write tomorrow's challenge",
        'friends'       => 'See my friends',
        'invite'        => 'Invite friends',
        'photo_view'    => 'See the photo',
        'trip'          => 'Open the Trip',
        'reply'         => 'Write to Jacques',
    ];

    /** The destinations an admin can pick for @hilads (reply only makes sense for @jaclette's welcome). */
    public const HILADS_DESTS = ['today', 'photo', 'profile_photo', 'friends', 'invite', 'photo_view', 'trip'];

    /** A clean button or null: a known destination, a photo id for photo_view. */
    public static function make(string $dest, ?string $proofId = null, ?string $rightId = null): ?array
    {
        if (!isset(self::DESTS[$dest])) return null;
        $b = ['dest' => $dest];
        if ($dest === 'photo_view') {
            $proofId = trim((string) $proofId);
            if (!preg_match('/^[A-Za-z0-9_-]{6,64}$/', $proofId)) return null;
            $b['proofId'] = $proofId;
        }
        if ($dest === 'winner_form' && $rightId !== null) $b['rightId'] = $rightId;
        return $b;
    }

    /**
     * Mark each button the reader has already acted on: button.done = true (the apps then show a quiet "Done").
     * today / photo: a Daily photo posted after the message; profile_photo: a profile photo; reply: a message of the
     * reader after it. The others are never "done". A welcome button acted on after its tap is counted (Welcome::done).
     */
    public static function markDone(array &$messages, string $readerId): void
    {
        $has = false;
        foreach ($messages as $m) if (isset($m['payload']['button']['dest']) && (string) ($m['sender_id'] ?? '') !== $readerId) { $has = true; break; }
        if (!$has) return;
        $pdo = Database::pdo();
        $firstPhoto = null; $face = null; $lastReply = 0;
        foreach ($messages as &$m) {
            $dest = (string) ($m['payload']['button']['dest'] ?? '');
            if ($dest === '' || (string) ($m['sender_id'] ?? '') === $readerId) continue;
            $at = is_numeric($m['created_at'] ?? null) ? (int) $m['created_at'] : (int) strtotime((string) ($m['created_at'] ?? ''));
            $done = false;
            if ($dest === 'today' || $dest === 'photo') {
                if ($firstPhoto === null) {
                    $st = $pdo->prepare("SELECT coalesce(extract(epoch FROM max(created_at))::bigint, 0) FROM daily_proofs WHERE user_id = ? AND NOT coalesce(is_seed, false) AND NOT coalesce(is_demo, false)");
                    $st->execute([$readerId]); $firstPhoto = (int) $st->fetchColumn();
                }
                $done = $firstPhoto > $at;
            } elseif ($dest === 'profile_photo') {
                if ($face === null) {
                    $st = $pdo->prepare("SELECT coalesce(profile_photo_url, '') <> '' FROM users WHERE id = ?");
                    $st->execute([$readerId]); $face = (bool) $st->fetchColumn();
                }
                $done = $face;
            } elseif ($dest === 'reply') {
                foreach ($messages as $o) {
                    $oa = is_numeric($o['created_at'] ?? null) ? (int) $o['created_at'] : (int) strtotime((string) ($o['created_at'] ?? ''));
                    if ((string) ($o['sender_id'] ?? '') === $readerId && $oa > $at) { $done = true; break; }
                }
            }
            if ($done) {
                $m['payload']['button']['done'] = true;
                if (($m['payload']['kind'] ?? '') === 'welcome' && class_exists('Welcome')) { try { Welcome::done($readerId, $dest); } catch (\Throwable) {} }
            }
        }
        unset($m);
    }

    /** The <option>s of an Admin menu "Add a button" (first: none). */
    public static function options(array $dests, string $selected = ''): string
    {
        $h = '<option value="">No button</option>';
        foreach ($dests as $d) {
            $h .= '<option value="' . $d . '"' . ($selected === $d ? ' selected' : '') . '>' . htmlspecialchars(self::DESTS[$d], ENT_QUOTES) . '</option>';
        }
        return $h;
    }
}
