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

namespace local_moderncommerce;

use local_moderncommerce\email\demo_seed;
use local_moderncommerce\email\notification_catalog;
use local_moderncommerce\email\placeholder_engine;
use local_moderncommerce\email\renderer;
use local_moderncommerce\external\email_templates\admin_external;
use local_moderncommerce\subscription\services\notification_service;

/**
 * Regression tests for delivery and editor previews.
 *
 * @package local_moderncommerce
 * @category test
 * @copyright 2026 Adebare Showemimo
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(renderer::class)]
final class email_renderer_test extends \advanced_testcase {
    /**
     * Every built-in message must have sample values before substitution and usable HTML and text afterwards.
     */
    public function test_all_templates(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $sample = (new \ReflectionMethod(admin_external::class, 'sample_data'))->invoke(null);
        $templates = (new \ReflectionMethod(demo_seed::class, 'definitions'))->invoke(null);
        $this->assertGreaterThanOrEqual(83, count($templates));
        foreach (notification_service::get_all_template_types() as $type) {
            $key = 'subscriptiontpl_' . $type['key'];
            $templates[] = [
                'template_key' => $key,
                'subject' => get_string($key . '_subject', 'local_moderncommerce'),
                'body' => get_string($key . '_body', 'local_moderncommerce'),
            ];
        }
        foreach (notification_catalog::types() as $key => $type) {
            if ($key !== $type['templatekey']) {
                $templates[] = [
                    'template_key' => $key,
                    'subject' => $type['subjectdefault'],
                    'body' => $type['bodydefault'],
                ];
            }
        }
        $engine = new placeholder_engine();
        foreach ($templates as $template) {
            $key = $template['template_key'];
            $tokens = $engine->get_placeholders_used($template['subject'] . ' ' . $template['body']);
            $missing = array_diff($tokens, array_keys($sample), ['go_to_course_button']);
            $this->assertSame([], $missing, $key);
            $mail = renderer::render_record((object)$template, $sample);
            $this->assertNotEmpty($mail['subject'], $key);
            $this->assertNotEmpty(trim(strip_tags($mail['body'])), $key);
            $this->assertNotEmpty($mail['plain'], $key);
            $this->assertDoesNotMatchRegularExpression(
                '/\{\w+\}|&lt;\/?(?:table|td|li|a\b|br)/i',
                $mail['subject'] . $mail['html'] . $mail['plain'],
                $key
            );
            $this->assertDoesNotMatchRegularExpression('~(?:href|src)="(?:mailto:)?\"~i', $mail['html'], $key);
            $this->assertDoesNotMatchRegularExpression('~<(?:table|tr|td|li|a\b|br)\b~i', $mail['plain'], $key);
            $this->assertSame(1, substr_count($mail['html'], '<!doctype html>'), $key);
            if (str_contains($template['body'], 'class="mc-button"')) {
                $this->assertMatchesRegularExpression('~<a [^>]*style="[^"]*padding:~i', $mail['body'], $key);
            }
        }
    }

    /**
     * The new-account preview uses course names only and never creates a real password token.
     */
    public function test_guest_welcome_preview_uses_courses_without_receipt_prices(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $template = notification_catalog::seeded_record(\local_moderncommerce\email\commerce_seed::GUEST_WELCOME);
        $preview = admin_external::preview_template($template->subject, $template->body);
        $this->assertStringContainsString('<li>Introduction to Project Management</li>', $preview['body']);
        $this->assertStringNotContainsString('$39.99', $preview['body']);
        $this->assertStringNotContainsString('?token=', $preview['body']);
        $this->assertStringContainsString('Set Your Password', $preview['body']);
    }

    /**
     * An unconfigured coupon must not produce an empty discount code or overwrite a custom offer.
     */
    public function test_optional_promotions(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $sample = (new \ReflectionMethod(admin_external::class, 'sample_data'))->invoke(null);
        $sample['coupon_code'] = '';
        $sample['winback_coupon'] = '';
        foreach (['moderncommerce_cart_abandoned_72h', 'modernsubscription_winback'] as $key) {
            $record = notification_catalog::seeded_record($key);
            $mail = renderer::render_record($record, $sample);
            $this->assertSame(get_string('emailtpl_' . $key . '_nocode_subject', 'local_moderncommerce'), $mail['subject']);
            $this->assertStringContainsString('class="mc-button"', $mail['body']);
            $this->assertDoesNotMatchRegularExpression('/\{\w+\}|Use code|20%/', $mail['html']);
            $record->body = '<p>Custom notice</p>';
            $this->assertSame($record->body, renderer::render_record($record, $sample)['body']);
        }
    }

    /**
     * Cron must address the subscriber and provide real amounts, dates and action links.
     */
    public function test_subscription_delivery(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user(['firstname' => 'Alexis', 'mailformat' => 1]);
        $sink = $this->redirectEmails();
        $data = [
            'plan_name' => 'Professional',
            'amount' => '39.00',
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'subscription_url' => 'https://example.invalid/manage',
            'billing_date' => '12 September',
            'next_date' => '12 September',
        ];
        foreach (['upcoming_billing', 'recurring_renewal_success'] as $type) {
            $this->assertTrue(\local_moderncommerce\subscription\services\email_service::send($type, $user, $data));
        }
        $messages = $sink->get_messages();
        $sink->close();
        $this->assertCount(2, $messages);
        foreach ($messages as $message) {
            $body = quoted_printable_decode($message->body);
            $this->assertStringContainsString('Hi Alexis', $body);
            $this->assertStringContainsString('USD 39.00', $body);
            $this->assertStringContainsString('monthly', $body);
            $this->assertStringContainsString('12 September', $body);
            $this->assertStringContainsString('https://example.invalid/manage', $body);
            $this->assertStringNotContainsString('href=""', $body);
            $this->assertStringNotContainsString('View receipt', $body);
        }
    }

    /**
     * Queued HTML is read as text cells, never passed through as arbitrary markup.
     */
    public function test_old_and_new_line_items(): void {
        $this->resetAfterTest();
        $name = 'Tax & Law <img src=x> {email}';
        $legacy = '<table onclick="x"><tr><td>' . s($name) . '</td><td>$64.99</td></tr></table>';
        foreach ([$legacy, [['name' => $name, 'price' => '$64.99']]] as $items) {
            $mail = renderer::render_subject_body(
                'Order',
                '<p>Items<br>{courses_list}</p><p>Total ({payment_method})</p>',
                ['courses_list' => $items]
            );
            $this->assertStringContainsString('</p><table', $mail['body']);
            $this->assertStringContainsString(s($name), $mail['body']);
            $this->assertStringContainsString('$64.99', $mail['plain']);
            $this->assertStringNotContainsString('<img', $mail['body']);
            $this->assertStringNotContainsString('onclick', $mail['body']);
            $this->assertStringNotContainsString('()', $mail['body']);
        }
        $mail = renderer::render_subject_body('Cart', '<ul>{cart_items}</ul><ol>{courses_list}</ol>', [
            'cart_items' => '<li onclick="x">A &amp; B</li><li>C</li>',
            'courses_list' => "- One\n- Two\n",
        ]);
        $this->assertSame('<ul><li>A &amp; B</li><li>C</li></ul><ol><li>One</li><li>Two</li></ol>', $mail['body']);
    }

    /**
     * Double braces, missing optional links, shell fragments and user-supplied tokens are handled exactly once.
     */
    public function test_text_and_shell(): void {
        $this->resetAfterTest();
        $mail = renderer::render_subject_body(
            'Hello {{firstname}} &amp; team',
            '<p>{message}</p><a href="{invoice_url}">Receipt</a>{go_to_course_button}',
            [
                'firstname' => "O'Neill\r\nTest",
                'message' => "A & B {firstname}\n{unsubscribe_html}<script>bad</script>",
                'course_link' => 'javascript:bad',
                'content_html' => 'wrong',
            ],
            ['shell' => '<div>{content_html}</div>']
        );
        $this->assertSame("Hello O'Neill Test & team", $mail['subject']);
        $this->assertSame('<div>' . $mail['body'] . '</div>', $mail['html']);
        $this->assertStringContainsString('A &amp; B {firstname}<br', $mail['body']);
        $this->assertStringContainsString('{unsubscribe_html}&lt;script&gt;', $mail['body']);
        $this->assertStringNotContainsString('<a ', $mail['body']);
    }
}
