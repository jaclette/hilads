<?php

declare(strict_types=1);

/**
 * What deleting an account really removes (security audit 2026-11-30, H7; privacy policy §07: "your personal data (name,
 * email, DM history, profile photo) will be permanently removed within 30 days"). DELETE /auth/me soft-deletes at once
 * (signed out everywhere, push tokens gone, hidden); this purge runs GRACE_DAYS later from the nightly job
 * (PrivacyRetention), once per account (users.purged_at), and can run again harmlessly.
 *
 * REMOVED: the DMs the account sent (and their text quoted in others' replies), its reactions in DMs, its DM threads
 * once nobody is left in them; its photos (Daily photos and selfies taken out of the app, chat photos, the profile
 * photo) with their files and every size of them in storage, when the file is the account's own; its comments
 * (emptied); its profile (name, username, email, password, Google id, birth year, bio, cities, ambassador texts, last
 * seen, consent answers, invite code); devices, sessions, push tokens and subscriptions, notifications and their
 * settings, friends and friend requests, blocks, presence, city memberships, vibes, waves, its sign-up record and guest
 * links, contest participations of seasons not ended, contest interest, open links (email confirmation, password reset).
 * ANONYMISED (policy: "public messages may be anonymised"): its public chat messages keep their text, under "Deleted user".
 * KEPT, tied to an account that no longer says who it was: points and likes it gave (other players' scores and
 * rankings stay right), reports by or about it and bans (moderation and abuse records), the back office's audit log,
 * a frozen contest result (prize records).
 */
final class AccountPurge
{
    public const GRACE_DAYS = 7;
    public const NAME = 'Deleted user';

    /** Steps that failed (empty: done, users.purged_at set). Never throws. */
    public static function purge(string $userId): array
    {
        $failed = [];
        $step = static function (string $name, callable $fn) use (&$failed): void {
            try {
                $fn(Database::pdo());
            } catch (\Throwable $e) {
                $failed[] = $name;
                error_log("[account-purge] {$name}: " . $e->getMessage());
            }
        };
        $files = self::ownFiles($userId);

        $step('dm', static function (PDO $pdo) use ($userId): void {
            $pdo->prepare("UPDATE conversation_messages SET reply_to_content = NULL, reply_to_nickname = NULL
                           WHERE reply_to_id IN (SELECT id FROM conversation_messages WHERE sender_id = ?)")->execute([$userId]);
            $pdo->prepare("DELETE FROM conversation_message_reactions WHERE user_id = ?
                           OR message_id IN (SELECT id FROM conversation_messages WHERE sender_id = ?)")->execute([$userId, $userId]);
            $pdo->prepare("DELETE FROM conversation_messages WHERE sender_id = ?")->execute([$userId]);
            $pdo->prepare("DELETE FROM conversation_participants WHERE user_id = ?")->execute([$userId]);
            $pdo->exec("DELETE FROM conversation_messages m WHERE NOT EXISTS (SELECT 1 FROM conversation_participants p WHERE p.conversation_id = m.conversation_id)");
            $pdo->exec("DELETE FROM conversations c WHERE NOT EXISTS (SELECT 1 FROM conversation_participants p WHERE p.conversation_id = c.id)");
        });
        $step('photos', static function (PDO $pdo) use ($userId): void {
            $pdo->prepare("UPDATE daily_proofs SET moderation_status = 'removed', updated_at = now() WHERE user_id = ?")->execute([$userId]);
            $pdo->prepare("UPDATE photo_comments SET body = '', deleted_at = coalesce(deleted_at, now()) WHERE user_id = ?")->execute([$userId]);
            if (PhotoReactions::exists()) $pdo->prepare("DELETE FROM photo_reactions WHERE user_id = ?")->execute([$userId]);
        });
        $step('public_messages', static function (PDO $pdo) use ($userId): void {
            $pdo->prepare("UPDATE messages SET nickname = ?, ip_address = NULL,
                                  deleted_at = CASE WHEN image_url IS NOT NULL THEN coalesce(deleted_at, now()) ELSE deleted_at END,
                                  image_url = NULL
                           WHERE user_id = ?")->execute([self::NAME, $userId]);
        });
        foreach ([
            'devices'       => ["DELETE FROM user_devices WHERE user_id = ?", 1],
            'guest_links'   => ["DELETE FROM user_guest_links WHERE user_id = ?", 1],
            'signup'        => ["DELETE FROM user_signups WHERE user_id = ?", 1],
            'sessions'      => ["DELETE FROM user_sessions WHERE user_id = ?", 1],
            'push_tokens'   => ["DELETE FROM mobile_push_tokens WHERE user_id = ?", 1],
            'web_push'      => ["DELETE FROM push_subscriptions WHERE user_id = ?", 1],
            'notifications' => ["DELETE FROM notifications WHERE user_id = ?", 1],
            'notif_prefs'   => ["DELETE FROM notification_preferences WHERE user_id = ?", 1],
            'friends'       => ["DELETE FROM user_friends WHERE user_id = ? OR friend_id = ?", 2],
            'friend_reqs'   => ["DELETE FROM friend_requests WHERE sender_id = ? OR receiver_id = ?", 2],
            'blocks'        => ["DELETE FROM blocks WHERE blocker_user_id = ? OR blocked_user_id = ?", 2],
            'presence'      => ["DELETE FROM presence WHERE user_id = ?", 1],
            'memberships'   => ["DELETE FROM user_city_memberships WHERE user_id = ?", 1],
            'vibes'         => ["DELETE FROM user_vibes WHERE author_id = ? OR target_id = ?", 2],
            'waves'         => ["DELETE FROM waves WHERE from_user_id = ? OR to_user_id = ?", 2],
            'contest_interest' => ["DELETE FROM contest_interest WHERE user_id = ?", 1],
            'contest'       => ["DELETE FROM contest_participants WHERE user_id = ? AND season_id IN (SELECT id FROM contest_seasons WHERE status <> 'ended')", 1],
            'email_links'   => ["DELETE FROM email_verification_tokens WHERE user_id = ?", 1],
            'reset_links'   => ["DELETE FROM password_reset_tokens WHERE user_id = ?", 1],
        ] as $name => [$sql, $n]) {
            $step($name, static fn(PDO $pdo) => $pdo->prepare($sql)->execute(array_fill(0, $n, $userId)));
        }
        $step('files', static function (PDO $pdo) use ($files): void {
            foreach ($files as $name) {
                R2Uploader::deleteAllSizes($name);   // every size and map pin, not only the original
            }
        });
        // Photos a moderator removed are kept privately for a while (RemovedPhotos): erased with the account.
        $step('removed_photos', static fn(PDO $pdo) => class_exists('RemovedPhotos') ? RemovedPhotos::eraseForUser($userId) : 0);
        $step('uploads', static fn(PDO $pdo) => $pdo->prepare("UPDATE uploads SET owner_user_id = NULL WHERE owner_user_id = ?")->execute([$userId]));
        $step('profile', static function (PDO $pdo) use ($userId): void {
            $pdo->prepare("
                UPDATE users SET email = NULL, password_hash = NULL, google_id = NULL, display_name = ?, username = NULL,
                       birth_year = NULL, profile_photo_url = NULL, profile_thumb_photo_url = NULL, about_me = NULL, home_city = NULL,
                       interests = '', guest_id = NULL, ambassador_restaurant = NULL, ambassador_spot = NULL, ambassador_tip = NULL,
                       ambassador_story = NULL, current_city_id = NULL, current_city_set_at = NULL, current_city_last_confirmed_at = NULL,
                       pending_city_id = NULL, pending_city_first_seen_at = NULL, timezone = NULL, home_city_id = NULL, home_country = NULL,
                       home_city_name = NULL, current_city_source = NULL, promo_consent = NULL, promo_asked_at = NULL, invite_code = NULL,
                       invited_by_user_id = NULL, invited_via = NULL, invited_at = NULL, last_seen_at = NULL, last_seen_platform = NULL,
                       last_seen_app_version = NULL, last_seen_country = NULL, last_seen_city_id = NULL, email_verified_at = NULL,
                       first_install_id = NULL, show_in_members = false, allow_waves = false, hidden_from_rankings = true
                WHERE id = ? AND deleted_at IS NOT NULL
            ")->execute([self::NAME, $userId]);
        });
        if ($failed === []) {
            Database::pdo()->prepare("UPDATE users SET purged_at = now() WHERE id = ?")->execute([$userId]);
        }
        return $failed;
    }

    /**
     * The account's files in storage that are its own: uploads recorded as its (Uploads), or, from before that table,
     * files only its own rows reference (Daily photos and selfies, chat and DM photos, the profile photo).
     */
    public static function ownFiles(string $userId): array
    {
        $pdo = Database::pdo();
        $urls = [];
        foreach ([
            "SELECT photo_url FROM daily_proofs WHERE user_id = ?", "SELECT selfie_url FROM daily_proofs WHERE user_id = ? AND selfie_url IS NOT NULL",
            "SELECT image_url FROM messages WHERE user_id = ? AND image_url IS NOT NULL",
            "SELECT image_url FROM conversation_messages WHERE sender_id = ? AND image_url IS NOT NULL",
            "SELECT profile_photo_url FROM users WHERE id = ? AND profile_photo_url IS NOT NULL",
        ] as $sql) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$userId]);
            array_push($urls, ...$stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        $owned = $pdo->prepare("SELECT filename FROM uploads WHERE owner_user_id = ?");
        $owned->execute([$userId]);
        $names = array_flip($owned->fetchAll(PDO::FETCH_COLUMN));
        foreach (array_unique($urls) as $url) {
            $name = basename((string) parse_url((string) $url, PHP_URL_PATH));
            if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $name) || isset($names[$name])) continue;
            $row = $pdo->prepare("SELECT owner_user_id FROM uploads WHERE filename = ?");
            $row->execute([$name]);
            $owner = $row->fetchColumn();
            if ($owner === false && self::referencedByOthers($name, $userId) === 0) {
                $names[$name] = true;   // from before uploads were recorded, used only by this account
            }
        }
        return array_keys($names);
    }

    private static function referencedByOthers(string $filename, string $userId): int
    {
        $like = '%/' . $filename;
        $n = 0;
        foreach ([
            "SELECT count(*) FROM daily_proofs WHERE (photo_url LIKE :f OR selfie_url LIKE :f) AND user_id <> :u",
            "SELECT count(*) FROM messages WHERE image_url LIKE :f AND user_id IS DISTINCT FROM :u",
            "SELECT count(*) FROM conversation_messages WHERE image_url LIKE :f AND sender_id <> :u",
            "SELECT count(*) FROM channel_events WHERE image_url LIKE :f AND created_by IS DISTINCT FROM :u",
            "SELECT count(*) FROM users WHERE profile_photo_url LIKE :f AND id <> :u",
        ] as $sql) {
            $stmt = Database::pdo()->prepare($sql);
            $stmt->execute(['f' => $like, 'u' => $userId]);
            $n += (int) $stmt->fetchColumn();
        }
        return $n;
    }
}
