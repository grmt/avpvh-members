<?php
declare(strict_types=1);

defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * Each login address can carry one independent link per provider. Deleting
 * the identity revokes both, and a member merge moves them with the row.
 */
final class AVPVH_OAuth_Links {
    private const COLUMNS = ['google' => 'google_subject', 'microsoft' => 'microsoft_subject'];

    public static function find(string $provider, string $subject): ?object {
        global $wpdb;
        $column = self::COLUMNS[$provider] ?? null;
        if (!$column || !preg_match('/\A[a-f0-9]{64}\z/', $subject)) {
            return null;
        }
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed column allowlist
        return $wpdb->get_row($wpdb->prepare(
            "SELECT id, member_id, email FROM {$wpdb->prefix}avm_member_identities
             WHERE {$column} = %s AND verified_at IS NOT NULL", $subject
        )) ?: null;
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /** Locate an existing registration, never an address suggested by a provider alone. */
    public static function target(string $email): ?object {
        global $wpdb;
        $email = strtolower(trim($email));
        if (!is_email($email) || str_ends_with($email, '@avpvh.local')) {
            return null;
        }
        $identity = AVPVH_DB::get_identity_by_email($email);
        // A shared contact mailbox cannot identify a single member.
        $directory = AVPVH_DB::identity_table();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- directory cache table
        $owners = $wpdb->get_results($wpdb->prepare(
            "SELECT m.id, u.email FROM {$directory} u
             JOIN {$wpdb->prefix}avm_members m ON m.lldap_user_id = u.user_id
             WHERE u.lowercase_email = %s LIMIT 2", $email
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if (!is_array($owners) || count($owners) > 1 || !empty($wpdb->last_error)) {
            return null;
        }
        $owner = $owners[0] ?? null;
        if ($identity && $owner && (int) $identity->member_id !== (int) $owner->id) {
            return null;
        }
        // A directory-only address has no local row until the first proof.
        if (!$identity && $owner) {
            $identity = (object) ['member_id' => $owner->id, 'id' => 0, 'email' => $owner->email];
        }
        return $identity && strtolower($identity->email) === $email ? $identity : null;
    }

    /**
     * Recheck the exact registration after the round trip. Only an independent
     * mailbox proof may verify an address or create a missing directory row.
     */
    public static function bind(string $provider, string $subject, int $member_id, int $identity_id, string $email, bool $mailbox_proven): bool {
        global $wpdb;
        $column = self::COLUMNS[$provider] ?? null;
        if (!$column || !preg_match('/\A[a-f0-9]{64}\z/', $subject) || $member_id < 1) {
            return false;
        }
        $row = self::target($email);
        if (!$row || (int) $row->member_id !== $member_id || (int) $row->id !== $identity_id
            || (!$mailbox_proven && empty($row->verified_at)) || !empty($row->$column)) {
            return false;
        }
        if (self::find($provider, $subject)) {
            return false;
        }
        // A unique nullable index prevents competing claims on the same
        // subject. Conditional updates also prevent replacing another login.
        $table = $wpdb->prefix . 'avm_member_identities';
        $data = [$column => $subject];
        if (empty($row->verified_at)) {
            $data['verified_at'] = current_time('mysql');
        }
        if ($identity_id === 0) {
            $existing = AVPVH_DB::get_member_identities($member_id);
            if (count(array_filter($existing, static fn($i) => empty($i->alias_of))) >= 3) {
                return false;
            }
            $saved = $wpdb->insert($table, $data + [
                'member_id' => $member_id, 'email' => $row->email, 'provider' => 'email',
                'is_primary' => (int) !array_filter(array_column($existing, 'is_primary')),
            ]);
        } else {
            $saved = $wpdb->update($table, $data, [
                'id' => $identity_id, 'member_id' => $member_id, 'email' => $row->email,
                $column => null, 'verified_at' => $row->verified_at,
            ]);
        }
        if ($saved === 1 && empty($row->verified_at)) {
            AVPVH_Login_Aliases::sync_after_change($member_id);
        }
        return $saved === 1;
    }

    public static function unlink(string $provider, int $member_id, int $identity_id, string $subject): bool {
        global $wpdb;
        $column = self::COLUMNS[$provider] ?? null;
        return $column && $subject !== '' && $wpdb->update(
            $wpdb->prefix . 'avm_member_identities', [$column => null],
            ['id' => $identity_id, 'member_id' => $member_id, $column => $subject]
        ) === 1;
    }
}
