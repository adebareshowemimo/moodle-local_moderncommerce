<?php
// This file is part of Moodle and is licensed under the
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_moderncommerce\services;

/**
 * ModernCommerce enrolment helper.
 *
 * @package    local_moderncommerce
 * @copyright  2025 Adebare Showemimo | adebareshowemimo@gmail.com | support@agunfoninteractivity.com | www.agunfoninteractivity.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class enrolment_service {
    /**
     * Grant course access through Moodle's manual enrolment method.
     *
     * @param int $userid User ID.
     * @param int $courseid Course ID.
     * @param array $options Optional order/product/key lineage, duration, explicit timeend, role, method,
     *     sourcekey, and metadata. A sourcekey allows optional add-ons to use the shared entitlement ledger.
     * @return \stdClass Result data.
     */
    public static function enrol_user_in_course($userid, $courseid, array $options = []) {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $plugin = self::resolve_enrol_plugin();

        $instance = self::get_or_create_instance($plugin, $course);
        $times = self::calculate_enrolment_times($instance);
        $roleid = self::resolve_roleid($plugin, $instance);
        if (!empty($options['enrolduration'])) {
            $times->timeend = $times->timestart + (int) $options['enrolduration'];
        }
        if (array_key_exists('timeend', $options)) {
            $times->timeend = max(0, (int) $options['timeend']);
        }
        if (!empty($options['roleid'])) {
            $roleid = (int) $options['roleid'];
        }

        $ue = $DB->get_record('user_enrolments', [
            'enrolid' => $instance->id,
            'userid' => $userid,
        ]);

        $created = false;
        $newaccess = !$ue || (int)$ue->status !== ENROL_USER_ACTIVE || ($ue->timeend && $ue->timeend <= time());
        if (!$newaccess && $ue->timestart <= time()) {
            // Program sync and guest recovery can revisit a teacher's manual enrolment.
            // Never claim that enrolment for store notifications or a subsequent refund.
            if (!self::owns_welcome((int)$userid, (int)$courseid, (int)$ue->id)) {
                return (object)[
                    'course' => $course,
                    'instance' => $instance,
                    'userenrolment' => $ue,
                    'created' => false,
                ];
            }
            $times->timestart = (int)$ue->timestart;
        }
        if (!$ue) {
            // The manual enrolment hook reads the passed instance. Never change the
            // course setting for teachers or for concurrent non-store enrolments.
            $quietinstance = clone $instance;
            $quietinstance->customint1 = ENROL_DO_NOT_SEND_EMAIL;
            $plugin->enrol_user(
                $quietinstance,
                $userid,
                $roleid ?: null,
                $times->timestart,
                $times->timeend,
                ENROL_USER_ACTIVE
            );
            $ue = $DB->get_record('user_enrolments', [
                'enrolid' => $instance->id,
                'userid' => $userid,
            ], '*', MUST_EXIST);
            $created = true;
        } else {
            $resolvedtimeend = self::resolve_existing_timeend($ue, $times->timeend);
            $needsupdate = (int)$ue->status !== ENROL_USER_ACTIVE ||
                (int)$ue->timestart !== (int)$times->timestart ||
                (int)$ue->timeend !== (int)$resolvedtimeend;

            if ($needsupdate) {
                $plugin->update_user_enrol($instance, $userid, ENROL_USER_ACTIVE, $times->timestart, $resolvedtimeend);
                $ue = $DB->get_record('user_enrolments', ['id' => $ue->id], '*', MUST_EXIST);
            }
        }

        self::upsert_entitlement_record($userid, $courseid, $instance, $ue, $times, $options);
        if ($newaccess && !empty($options['orderid']) && empty($options['enrollkeyid'])) {
            self::notify_purchase((int)$userid, $course, (int)$ue->id, $options);
        }

        return (object)[
            'course' => $course,
            'instance' => $instance,
            'userenrolment' => $ue,
            'created' => $created,
        ];
    }

    /**
     * Send once for the new enrolment, including program courses and guest recovery.
     * A failed notification must not undo paid access.
     */
    private static function notify_purchase(int $userid, \stdClass $course, int $ueid, array $options): void {
        global $DB;

        try {
            $orderid = (int)$options['orderid'];
            $order = $DB->get_record('local_moderncommerce_orders', ['id' => $orderid, 'userid' => $userid]);
            if (!$order || !in_array($order->status, ['paid', 'completed'], true)) {
                return;
            }
            \local_moderncommerce\email_notifications::send_enrollment_confirmation(
                \core_user::get_user($userid, '*', MUST_EXIST),
                $course,
                $order->ordernumber,
                inapponly: guest_checkout_service::covers_enrolment_email($userid, (int)$course->id, $ueid, $orderid),
                productid: (int)($options['productid'] ?? 0),
                userenrolmentid: $ueid
            );
        } catch (\Throwable $e) {
            debugging('Commerce enrolment confirmation failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Return whether this exact Moodle enrolment belongs to the store.
     * Optional event listeners can check this after the enrolment is committed.
     */
    public static function owns_welcome(int $userid, int $courseid, int $userenrolmentid): bool {
        global $DB;

        if ($userenrolmentid <= 0) {
            return false;
        }
        $match = ['userid' => $userid, 'courseid' => $courseid, 'userenrolmentid' => $userenrolmentid];
        return $DB->record_exists('local_moderncommerce_entitlements', $match)
            || $DB->record_exists('local_moderncommerce_subscription_access', $match);
    }

    /**
     * Unenrol a user from a moderncommerce enrolment instance.
     *
     * @param int $userid User ID.
     * @param int $courseid Course ID.
     * @param int $orderid Optional order ID for tracking.
     * @return bool True when an enrolment instance was found.
     */
    public static function unenrol_user_from_course($userid, $courseid, $orderid = 0) {
        global $DB;

        $entitlement = null;
        if ($orderid) {
            $entitlement = $DB->get_record('local_moderncommerce_entitlements', [
                'userid' => $userid,
                'courseid' => $courseid,
                'orderid' => $orderid,
                'status' => 'active',
            ], '*', IGNORE_MULTIPLE);
        }

        if (!$entitlement) {
            return false;
        }

        $instance = null;
        if (!empty($entitlement->enrolinstanceid)) {
            $instance = $DB->get_record('enrol', ['id' => $entitlement->enrolinstanceid]);
        }

        if (!$instance) {
            return false;
        }

        $plugin = enrol_get_plugin($instance->enrol);
        if (!$plugin) {
            return false;
        }

        if (self::can_remove_enrolment($entitlement)) {
            $plugin->unenrol_user($instance, $userid);
        }

        $oldstatus = $entitlement->status;
        $entitlement->status = 'revoked';
        $entitlement->timerevoked = time();
        $entitlement->revokereason = 'unenrolled';
        $entitlement->timemodified = time();
        $DB->update_record('local_moderncommerce_entitlements', $entitlement);
        self::record_entitlement_event($entitlement, 'revoked', $oldstatus, 'unenrolled');

        return true;
    }

    /**
     * Revoke one entitlement using its stable source key.
     *
     * The Moodle enrolment is removed only when no other active entitlement
     * still grants the same course. This preserves purchases, keys,
     * subscriptions, and overlapping add-on access.
     *
     * @param string $sourcekey Stable entitlement source key.
     * @param string $reason Revocation reason.
     * @return bool True when a matching active entitlement was revoked.
     */
    public static function revoke_entitlement_by_sourcekey(string $sourcekey, string $reason = 'revoked'): bool {
        global $DB;

        $entitlement = $DB->get_record('local_moderncommerce_entitlements', [
            'sourcekey' => $sourcekey,
            'status' => 'active',
        ]);
        if (!$entitlement) {
            return false;
        }

        if (self::can_remove_enrolment($entitlement)) {
            $instance = empty($entitlement->enrolinstanceid)
                ? null
                : $DB->get_record('enrol', ['id' => $entitlement->enrolinstanceid]);
            if ($instance) {
                $plugin = enrol_get_plugin($instance->enrol);
                if ($plugin) {
                    $plugin->unenrol_user($instance, (int) $entitlement->userid);
                }
            }
        }

        $oldstatus = $entitlement->status;
        $entitlement->status = 'revoked';
        $entitlement->timerevoked = time();
        $entitlement->revokereason = clean_param($reason, PARAM_TEXT);
        $entitlement->timemodified = time();
        $DB->update_record('local_moderncommerce_entitlements', $entitlement);
        self::record_entitlement_event($entitlement, 'revoked', $oldstatus, $reason);
        return true;
    }

    /**
     * Resolve the enrolment plugin Modern Commerce should use for access grants.
     *
     * @return \enrol_plugin Enrolment plugin.
     */
    private static function resolve_enrol_plugin(): \enrol_plugin {
        $manual = enrol_get_plugin('manual');
        if ($manual && enrol_is_enabled('manual')) {
            return $manual;
        }

        throw new \moodle_exception('fulfillmentenrolpluginmissing', 'local_moderncommerce');
    }

    /**
     * Get or create the ModernCommerce enrolment instance for a course.
     *
     * @param \enrol_plugin $plugin Enrol plugin.
     * @param \stdClass $course Course record.
     * @return \stdClass Enrol instance.
     */
    private static function get_or_create_instance(\enrol_plugin $plugin, \stdClass $course) {
        global $DB;

        $name = $plugin->get_name();
        $instance = $DB->get_record('enrol', [
            'courseid' => $course->id,
            'enrol' => $name,
        ], '*', IGNORE_MULTIPLE);

        if ($instance) {
            if ((int)$instance->status !== ENROL_INSTANCE_ENABLED) {
                $instance->status = ENROL_INSTANCE_ENABLED;
                $instance->timemodified = time();
                $DB->update_record('enrol', $instance);
            }
            return $instance;
        }

        $instanceid = $plugin->add_instance($course, [
            'status' => ENROL_INSTANCE_ENABLED,
            'roleid' => self::resolve_default_roleid($plugin),
            'enrolperiod' => (int)$plugin->get_config('enrolperiod', 0),
            'expirynotify' => (int)$plugin->get_config('expirynotify', 0),
            'expirythreshold' => (int)$plugin->get_config('expirythreshold', 86400),
            'customint1' => (int)$plugin->get_config('sendcoursewelcomemessage', ENROL_SEND_EMAIL_FROM_COURSE_CONTACT),
        ]);

        if (!$instanceid) {
            throw new \moodle_exception('invaliddata', 'error', '', 'Could not create commerce enrolment instance.');
        }

        return $DB->get_record('enrol', ['id' => $instanceid], '*', MUST_EXIST);
    }

    /**
     * Never remove a replacement teacher enrolment or access still covered by a subscription.
     */
    private static function can_remove_enrolment(\stdClass $grant): bool {
        global $DB;
        return !empty($grant->userenrolmentid) && $DB->record_exists('user_enrolments', [
            'id' => $grant->userenrolmentid, 'enrolid' => $grant->enrolinstanceid, 'userid' => $grant->userid,
        ]) && !self::has_other_active_entitlements((int)$grant->userid, (int)$grant->courseid, (int)$grant->id)
            && !\local_moderncommerce\subscription\services\access_service::has_course_access(
                (int)$grant->userid,
                (int)$grant->courseid
            );
    }

    /**
     * Check whether another active commerce entitlement still grants this course.
     *
     * @param int $userid User ID.
     * @param int $courseid Course ID.
     * @param int $ignoredentitlementid Current entitlement ID.
     * @return bool True when another active grant exists.
     */
    private static function has_other_active_entitlements(int $userid, int $courseid, int $ignoredentitlementid): bool {
        global $DB;

        $sql = "SELECT COUNT(1)
                  FROM {local_moderncommerce_entitlements}
                 WHERE userid = :userid
                   AND courseid = :courseid
                   AND status = :status
                   AND id <> :entitlementid";

        return $DB->count_records_sql($sql, [
            'userid' => $userid,
            'courseid' => $courseid,
            'status' => 'active',
            'entitlementid' => $ignoredentitlementid,
        ]) > 0;
    }

    /**
     * Resolve role ID from instance/plugin/student role.
     *
     * @param \enrol_plugin $plugin Enrol plugin.
     * @param \stdClass $instance Enrol instance.
     * @return int Role ID.
     */
    private static function resolve_roleid(\enrol_plugin $plugin, \stdClass $instance) {
        if (!empty($instance->roleid)) {
            return (int)$instance->roleid;
        }

        return self::resolve_default_roleid($plugin);
    }

    /**
     * Resolve default role ID.
     *
     * @param \enrol_plugin $plugin Enrol plugin.
     * @return int Role ID.
     */
    private static function resolve_default_roleid(\enrol_plugin $plugin) {
        global $DB;

        $roleid = (int)$plugin->get_config('roleid', 0);
        if ($roleid) {
            return $roleid;
        }

        $studentrole = $DB->get_record('role', ['shortname' => 'student']);
        return $studentrole ? (int)$studentrole->id : 0;
    }

    /**
     * Calculate enrolment start and end dates from an enrol instance.
     *
     * @param \stdClass $instance Enrol instance.
     * @return \stdClass Time data.
     */
    private static function calculate_enrolment_times(\stdClass $instance) {
        $timestart = time();
        if (!empty($instance->enrolstartdate) && (int)$instance->enrolstartdate > $timestart) {
            $timestart = (int)$instance->enrolstartdate;
        }

        $timeend = 0;
        if (!empty($instance->enrolperiod)) {
            $timeend = $timestart + (int)$instance->enrolperiod;
        }

        if (!empty($instance->enrolenddate)) {
            $instanceend = (int)$instance->enrolenddate;
            $timeend = $timeend ? min($timeend, $instanceend) : $instanceend;
        }

        return (object)[
            'timestart' => $timestart,
            'timeend' => $timeend,
        ];
    }

    /**
     * Avoid shortening an existing unlimited or longer enrolment.
     *
     * @param \stdClass $ue User enrolment record.
     * @param int $newtimeend New calculated end date.
     * @return int Time end.
     */
    private static function resolve_existing_timeend(\stdClass $ue, $newtimeend) {
        if (empty($newtimeend) || empty($ue->timeend)) {
            return 0;
        }

        return max((int)$ue->timeend, (int)$newtimeend);
    }

    /**
     * Insert or update the commerce entitlement backing a Moodle enrolment.
     *
     * @param int $userid User ID.
     * @param int $courseid Course ID.
     * @param \stdClass $instance Enrol instance.
     * @param \stdClass $ue User enrolment.
     * @param \stdClass $times Time data.
     * @param array $options Tracking options.
     */
    private static function upsert_entitlement_record(
        $userid,
        $courseid,
        \stdClass $instance,
        \stdClass $ue,
        \stdClass $times,
        array $options
    ) {
        global $DB;

        $orderid = (int)($options['orderid'] ?? 0);
        $enrollkeyid = !empty($options['enrollkeyid']) ? (int)$options['enrollkeyid'] : 0;
        $explicitsourcekey = trim((string) ($options['sourcekey'] ?? ''));
        if ($orderid <= 0 && $enrollkeyid <= 0 && $explicitsourcekey === '') {
            return;
        }

        $lineage = self::resolve_entitlement_lineage(
            $orderid,
            $courseid,
            !empty($options['productid']) ? (int) $options['productid'] : 0
        );
        $source = $options['method'] ?? ($enrollkeyid ? 'enrollkey' : 'purchase');
        $sourcekey = $explicitsourcekey !== ''
            ? clean_param($explicitsourcekey, PARAM_TEXT)
            : self::make_entitlement_sourcekey($userid, $courseid, $orderid, $enrollkeyid, $lineage, $source);
        if ($sourcekey === '' || \core_text::strlen($sourcekey) > 190) {
            throw new \moodle_exception('invaliddata', 'error', '', 'Invalid entitlement source key.');
        }

        $record = $DB->get_record('local_moderncommerce_entitlements', ['sourcekey' => $sourcekey]);

        if (!$record) {
            $record = new \stdClass();
            $record->sourcekey = $sourcekey;
            $record->userid = $userid;
            $record->courseid = $courseid;
            $record->orderid = $orderid ?: null;
            $record->timecreated = time();
        }

        $oldstatus = $record->status ?? null;
        $record->productid = $lineage->productid;
        $record->orderitemid = $lineage->orderitemid;
        $record->enrollkeyid = $enrollkeyid ?: null;
        $record->userenrolmentid = $ue->id;
        $record->enrolinstanceid = $instance->id;
        $record->entitlementtype = 'course_access';
        $record->source = $source;
        $record->status = 'active';
        $record->grantreason = $source;
        $record->timestart = $times->timestart;
        $record->timeend = $times->timeend ?: null;
        $record->timegranted = !empty($record->timegranted) ? (int)$record->timegranted : time();
        $record->timerevoked = null;
        $record->timeexpired = null;
        $record->revokereason = null;
        $record->metadata = self::encode_metadata(array_merge([
            'method' => $source,
            'orderid' => $orderid ?: null,
            'orderitemid' => $lineage->orderitemid,
            'productid' => $lineage->productid,
            'enrollkeyid' => $enrollkeyid ?: null,
        ], is_array($options['metadata'] ?? null) ? $options['metadata'] : []));
        $record->timemodified = time();

        if (!empty($record->id)) {
            $DB->update_record('local_moderncommerce_entitlements', $record);
            if ($oldstatus !== 'active') {
                self::record_entitlement_event($record, 'reactivated', $oldstatus, $source);
            }
        } else {
            $record->id = $DB->insert_record('local_moderncommerce_entitlements', $record);
            self::record_entitlement_event($record, 'granted', null, $source);
        }
    }

    /**
     * Resolve product/order item lineage for a granted course entitlement.
     *
     * @param int $orderid Order ID.
     * @param int $courseid Course ID.
     * @param int $productid Explicit product ID for non-order grants.
     * @return \stdClass Lineage data.
     */
    private static function resolve_entitlement_lineage(int $orderid, int $courseid, int $productid = 0): \stdClass {
        global $DB;

        $lineage = (object)[
            'productid' => $productid > 0 ? $productid : null,
            'orderitemid' => null,
        ];

        if ($orderid <= 0) {
            return $lineage;
        }

        $match = $productid > 0 ? ['productid' => $productid] : ['courseid' => $courseid];
        $item = $DB->get_record(
            'local_moderncommerce_order_items',
            ['orderid' => $orderid] + $match,
            '*',
            IGNORE_MULTIPLE
        );

        if ($item) {
            if (!empty($item->productid)) {
                $lineage->productid = (int) $item->productid;
            }
            $lineage->orderitemid = (int)$item->id;
        }

        return $lineage;
    }

    /**
     * Build a stable idempotency key for one entitlement grant.
     *
     * @param int $userid User ID.
     * @param int $courseid Course ID.
     * @param int $orderid Order ID.
     * @param int $enrollkeyid Enrolment key ID.
     * @param \stdClass $lineage Order line lineage.
     * @param string $source Grant source.
     * @return string Source key.
     */
    private static function make_entitlement_sourcekey(
        int $userid,
        int $courseid,
        int $orderid,
        int $enrollkeyid,
        \stdClass $lineage,
        string $source
    ): string {
        if (!empty($lineage->orderitemid)) {
            return 'orderitem:' . $lineage->orderitemid . ':course:' . $courseid;
        }

        if ($orderid > 0) {
            return 'order:' . $orderid . ':course:' . $courseid . ':source:' . $source;
        }

        if ($enrollkeyid > 0) {
            return 'enrollkey:' . $enrollkeyid . ':user:' . $userid . ':course:' . $courseid;
        }

        return 'manual:' . $userid . ':course:' . $courseid . ':source:' . $source;
    }

    /**
     * Insert an entitlement lifecycle event.
     *
     * @param \stdClass $entitlement Entitlement record.
     * @param string $eventtype Event type.
     * @param string|null $oldstatus Previous status.
     * @param string|null $reason Event reason.
     */
    private static function record_entitlement_event(
        \stdClass $entitlement,
        string $eventtype,
        ?string $oldstatus,
        ?string $reason
    ): void {
        global $DB, $USER;

        $event = new \stdClass();
        $event->entitlementid = $entitlement->id;
        $event->eventuuid = bin2hex(random_bytes(16));
        $event->eventtype = $eventtype;
        $event->oldstatus = $oldstatus;
        $event->newstatus = $entitlement->status ?? null;
        $event->actoruserid = !empty($USER->id) ? (int)$USER->id : null;
        $event->source = 'system';
        $event->reason = $reason;
        $event->correlationid = $entitlement->sourcekey ?? null;
        $event->eventdata = self::encode_metadata([
            'userid' => $entitlement->userid ?? null,
            'courseid' => $entitlement->courseid ?? null,
            'productid' => $entitlement->productid ?? null,
            'orderid' => $entitlement->orderid ?? null,
            'orderitemid' => $entitlement->orderitemid ?? null,
        ]);
        $event->timecreated = time();

        $DB->insert_record('local_moderncommerce_entitlement_events', $event);
    }

    /**
     * Encode metadata without throwing from the commerce transaction path.
     *
     * @param array $metadata Metadata.
     * @return string|null Encoded metadata.
     */
    private static function encode_metadata(array $metadata): ?string {
        $json = json_encode($metadata, JSON_UNESCAPED_SLASHES);
        return $json === false ? null : $json;
    }
}
