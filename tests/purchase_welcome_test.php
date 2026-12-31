<?php
// This file is part of Moodle - https://moodle.org/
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

use local_moderncommerce\api\order_api;
use local_moderncommerce\notifications\local\queue_manager;
use local_moderncommerce\services\enrolment_service;
use local_moderncommerce\services\program_progress_service;

/**
 * Store welcome ownership across Moodle enrolment methods and payment retries.
 *
 * @package local_moderncommerce
 * @copyright 2026 Adebare Showemimo
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(enrolment_service::class)]
final class purchase_welcome_test extends advanced_testcase {
    /** @var string Notification queue table. */
    private const QUEUE = 'local_moderncommerce_notify_queue';

    /**
     * Start with the Moodle bundled enrolment method and store confirmations enabled.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enrol_plugins_enabled', 'manual');
        set_config('enrollmentconfirmation_enabled', 1, 'local_moderncommerce');
        set_config('orderconfirmation_enabled', 0, 'local_moderncommerce');
        set_config('primary_currency', 'USD', 'local_moderncommerce');
    }

    /**
     * Create a pending order with normal course or bundle line items and native welcomes switched on.
     */
    private function purchase(string $type, int $templateid = 0): array {
        global $DB;
        $buyer = $this->getDataGenerator()->create_user();
        $productid = $DB->insert_record('local_moderncommerce_products', (object)[
            'producttype' => $type, 'name' => 'Welcome test', 'slug' => uniqid('welcome-'), 'sku' => uniqid('SKU-'),
            'status' => 'active', 'visible' => 1, 'welcometemplateid' => $templateid,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $courses = [];
        for ($i = 0; $i < ($type === 'course' ? 1 : 2); $i++) {
            $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
            $courses[] = $course;
            $DB->set_field('enrol', 'customint1', ENROL_SEND_EMAIL_FROM_COURSE_CONTACT, [
                'enrol' => 'manual', 'courseid' => $course->id,
            ]);
            $DB->insert_record('local_moderncommerce_product_courses', (object)[
                'productid' => $productid, 'courseid' => $course->id, 'relationtype' => 'included',
                'sortorder' => $i, 'required' => 1, 'timecreated' => time(),
            ]);
        }
        $order = order_api::create_snapshot_order(
            $buyer->id,
            'manual',
            ['email' => $buyer->email, 'firstname' => $buyer->firstname, 'lastname' => $buyer->lastname],
            [(object)[
                'productid' => $productid, 'courseid' => $type === 'course' ? $courses[0]->id : null,
                'itemtype' => $type, 'itemname' => 'Welcome test', 'quantity' => 1, 'unitprice' => 25,
            ]],
            ['subtotal' => 25, 'discount' => 0, 'tax' => 0, 'total' => 25, 'currency' => 'USD']
        );
        return [$order, $buyer, $productid, $courses];
    }

    /**
     * A second pass through fulfilment must never send another welcome or change a course setting.
     */
    public function test_paid_courses_bundles_and_programs_use_manual_once(): void {
        global $DB;
        foreach (['course', 'bundle', 'program'] as $type) {
            [$order, $buyer, $productid, $courses] = $this->purchase($type);
            $match = ['recipientuserid' => $buyer->id, 'eventkey' => 'enrolled'];
            $this->assertFalse($DB->record_exists(self::QUEUE, $match));
            $sink = $this->redirectMessages();
            order_api::update_order_status($order->id, 'paid');
            order_api::update_order_status($order->id, 'completed');
            if ($type === 'program') {
                program_progress_service::sync($buyer->id, $productid);
            }
            $messages = $sink->get_messages();
            $sink->close();
            foreach ($messages as $message) {
                $this->assertNotSame('enrolcoursewelcomemessage', $message->name ?? '');
            }
            foreach ($courses as $course) {
                $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
                $this->assertEquals(ENROL_SEND_EMAIL_FROM_COURSE_CONTACT, $instance->customint1);
                $this->assertTrue(is_enrolled(context_course::instance($course->id), $buyer->id, '', true));
                $ueid = $DB->get_field('user_enrolments', 'id', [
                    'enrolid' => $instance->id, 'userid' => $buyer->id,
                ], MUST_EXIST);
                $this->assertTrue(enrolment_service::owns_welcome($buyer->id, $course->id, $ueid));
                $this->assertFalse(enrolment_service::owns_welcome($buyer->id, $course->id, $ueid + 1000));
                $this->assertTrue($DB->record_exists('local_moderncommerce_entitlements', [
                    'userenrolmentid' => $ueid, 'orderid' => $order->id, 'productid' => $productid,
                ]));
                foreach (['email', 'inapp'] as $channel) {
                    $this->assertSame(1, $DB->count_records(self::QUEUE, $match + [
                        'channel' => $channel, 'relatedid' => $course->id,
                    ]));
                }
            }
        }
    }

    /**
     * Suppressing the email should not suppress course access or the product's in-app notice.
     */
    public function test_product_and_global_email_switches(): void {
        global $DB;
        [$order, $buyer, , $courses] = $this->purchase('course', -1);
        order_api::update_order_status($order->id, 'paid');
        $match = ['recipientuserid' => $buyer->id, 'eventkey' => 'enrolled'];
        $this->assertFalse($DB->record_exists(self::QUEUE, $match + ['channel' => 'email']));
        $this->assertTrue($DB->record_exists(self::QUEUE, $match + ['channel' => 'inapp']));
        $this->assertTrue(is_enrolled(context_course::instance($courses[0]->id), $buyer->id, '', true));

        set_config('enrollmentconfirmation_enabled', 0, 'local_moderncommerce');
        [$order, $buyer, , $courses] = $this->purchase('course');
        order_api::update_order_status($order->id, 'paid');
        $this->assertFalse($DB->record_exists(self::QUEUE, [
            'recipientuserid' => $buyer->id, 'eventkey' => 'enrolled', 'channel' => 'email',
        ]));
        $this->assertTrue(is_enrolled(context_course::instance($courses[0]->id), $buyer->id, '', true));
    }

    /**
     * A signed-in buyer goes straight to the course, even if Moodle has a separate password policy.
     */
    public function test_signed_in_welcome_links_to_course_without_password_setup(): void {
        global $CFG;
        [$order, $buyer, , $courses] = $this->purchase('course');
        set_user_preference('auth_forcepasswordchange', 1, $buyer);
        $sink = $this->redirectEmails();
        order_api::update_order_status($order->id, 'paid');
        queue_manager::process_pending();
        $sent = array_values(array_filter($sink->get_messages(), static fn($mail) => $mail->to === $buyer->email));
        $sink->close();
        $this->assertCount(1, $sent);
        $body = quoted_printable_decode($sent[0]->body);
        $this->assertStringContainsString($courses[0]->fullname, $body);
        $this->assertStringContainsString('Open Your Course', $body);
        $this->assertStringContainsString($CFG->wwwroot . '/course/view.php?id=' . $courses[0]->id, $body);
        $this->assertStringNotContainsString('password', strtolower($body));
    }

    /**
     * A product template must override the configured default without changing the store's template.
     */
    public function test_product_welcome_is_rendered_by_commerce(): void {
        global $DB;
        $templateid = $DB->insert_record('local_moderncommerce_emailtpl', (object)[
            'template_key' => 'custom_course_welcome', 'component' => 'local_moderncommerce',
            'name' => 'Custom welcome', 'template_type' => 'transactional', 'status' => 'active',
            'subject' => 'Start {course_name}', 'body' => '<p>Hi {firstname}, open {course_link}</p>',
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        set_config('enrollmentconfirmation_subject', 'Store default', 'local_moderncommerce');
        [$order, $buyer, , $courses] = $this->purchase('course', $templateid);
        $sink = $this->redirectEmails();
        order_api::update_order_status($order->id, 'paid');
        queue_manager::process_pending();
        $sent = array_values(array_filter($sink->get_messages(), static fn($mail) => $mail->to === $buyer->email));
        $sink->close();
        $this->assertCount(1, $sent);
        $this->assertSame('Start ' . $courses[0]->fullname, $sent[0]->subject);
        $this->assertSame('Store default', get_config('local_moderncommerce', 'enrollmentconfirmation_subject'));
    }
}
