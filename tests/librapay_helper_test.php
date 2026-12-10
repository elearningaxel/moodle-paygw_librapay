<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace paygw_librapay;

/**
 * Tests for completing and failing LibraPay orders.
 *
 * @package    paygw_librapay
 * @copyright  2026 Axel eLearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \paygw_librapay\librapay_helper
 */
final class librapay_helper_test extends \advanced_testcase {
    /** @var librapay_helper */
    private $helper;

    /** @var \stdClass */
    private $user;

    /** @var \stdClass */
    private $course;

    /** @var int */
    private $instanceid;

    /**
     * Create a course with a fee enrolment paid through a LibraPay account.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        \core\plugininfo\paygw::enable_plugin('librapay', 1);

        $generator = $this->getDataGenerator();
        $account = $generator->get_plugin_generator('core_payment')->create_payment_account(['gateways' => 'librapay']);
        $this->course = $generator->create_course();
        $this->user = $generator->create_user();
        $studentrole = $DB->get_record('role', ['shortname' => 'student']);
        $this->instanceid = enrol_get_plugin('fee')->add_instance($this->course, [
            'customint1' => $account->get('id'),
            'cost' => 100,
            'currency' => 'RON',
            'roleid' => $studentrole->id,
        ]);
        $this->helper = new librapay_helper((object) ['testmode' => 1]);
    }

    /**
     * Insert a pending transaction the way pay.php does.
     *
     * @param string $orderid
     * @return \stdClass
     */
    private function create_pending_transaction(string $orderid): \stdClass {
        global $DB;

        $transaction = (object) [
            'orderid' => $orderid,
            'userid' => $this->user->id,
            'component' => 'enrol_fee',
            'paymentarea' => 'fee',
            'itemid' => $this->instanceid,
            'amount' => 100,
            'currency' => 'RON',
            'timecreated' => time(),
            'status' => librapay_helper::STATUS_PENDING,
            'token' => str_repeat('a', 32),
        ];
        $transaction->id = $DB->insert_record('paygw_librapay_transactions', $transaction);
        return $transaction;
    }

    /**
     * Build a LibraPay answer for an order.
     *
     * @param string $orderid
     * @param bool $approved
     * @return array
     */
    private function response(string $orderid, bool $approved): array {
        return [
            'ORDER' => $orderid,
            'ACTION' => $approved ? '0' : '2',
            'RC' => $approved ? '00' : '05',
            'MESSAGE' => $approved ? 'Approved' : 'Declined',
            'RRN' => '123456789012',
            'INT_REF' => 'A1B2C3D4E5F6',
            'APPROVAL' => $approved ? '654321' : '',
            'DESC' => 'Course fee',
        ];
    }

    /**
     * Count LibraPay payments recorded for the fee instance.
     *
     * @return int
     */
    private function count_payments(): int {
        global $DB;

        return $DB->count_records('payments', [
            'component' => 'enrol_fee',
            'paymentarea' => 'fee',
            'itemid' => $this->instanceid,
            'gateway' => 'librapay',
        ]);
    }

    /**
     * Keep only the messages this plugin sent, by provider name.
     *
     * @param array $messages Messages from a message sink
     * @return string[]
     */
    private function plugin_message_names(array $messages): array {
        $names = [];
        foreach ($messages as $message) {
            if ($message->component === 'paygw_librapay') {
                $names[] = $message->eventtype;
            }
        }
        return $names;
    }

    /**
     * IPN and return page both report the approval: one payment, one delivery, one notification.
     */
    public function test_complete_order_delivers_once_when_both_callbacks_arrive(): void {
        global $DB;

        $transaction = $this->create_pending_transaction('100000000001');
        $response = $this->response('100000000001', true);
        $sink = $this->redirectMessages();

        $first = $this->helper->complete_order($transaction, $response);
        $second = $this->helper->complete_order($transaction, $response);

        $this->assertTrue($first);
        $this->assertFalse($second);
        $this->assertSame(1, $this->count_payments());
        $this->assertTrue(is_enrolled(\context_course::instance($this->course->id), $this->user));
        $stored = $DB->get_record('paygw_librapay_transactions', ['id' => $transaction->id]);
        $this->assertSame(librapay_helper::STATUS_COMPLETED, $stored->status);
        $this->assertSame('654321', $stored->approval);
        $this->assertSame(['payment_successful'], $this->plugin_message_names($sink->get_messages()));
    }

    /**
     * A second order for the same user and item is delivered (the old IPN check skipped it).
     */
    public function test_complete_order_delivers_a_repeat_purchase_of_the_same_item(): void {
        $first = $this->create_pending_transaction('100000000002');
        $this->helper->complete_order($first, $this->response('100000000002', true));
        $second = $this->create_pending_transaction('100000000003');

        $completed = $this->helper->complete_order($second, $this->response('100000000003', true));

        $this->assertTrue($completed);
        $this->assertSame(2, $this->count_payments());
    }

    /**
     * A failed delivery leaves no payment and keeps the order pending for the next IPN.
     */
    public function test_complete_order_keeps_the_order_open_when_delivery_fails(): void {
        global $DB;

        $this->preventResetByRollback();
        $transaction = $this->create_pending_transaction('100000000004');
        $DB->delete_records('enrol', ['id' => $this->instanceid]);
        $sink = $this->redirectMessages();

        try {
            $this->helper->complete_order($transaction, $this->response('100000000004', true));
            $this->fail('Delivery to a missing enrolment instance must throw');
        } catch (\moodle_exception $e) {
            $this->assertInstanceOf(\dml_missing_record_exception::class, $e);
        }

        $stored = $DB->get_record('paygw_librapay_transactions', ['id' => $transaction->id]);
        $this->assertSame(librapay_helper::STATUS_PENDING, $stored->status);
        $this->assertSame(0, $this->count_payments());
        $this->assertSame([], $this->plugin_message_names($sink->get_messages()));
    }

    /**
     * A declined answer reported by both callbacks is stored and notified once.
     */
    public function test_fail_order_records_and_notifies_once(): void {
        global $DB;

        $transaction = $this->create_pending_transaction('100000000005');
        $response = $this->response('100000000005', false);
        $sink = $this->redirectMessages();

        $first = $this->helper->fail_order($transaction, $response);
        $second = $this->helper->fail_order($transaction, $response);

        $this->assertTrue($first);
        $this->assertFalse($second);
        $stored = $DB->get_record('paygw_librapay_transactions', ['id' => $transaction->id]);
        $this->assertSame(librapay_helper::STATUS_FAILED, $stored->status);
        $this->assertSame('2', $stored->action);
        $this->assertSame(0, $this->count_payments());
        $this->assertSame(['payment_failed'], $this->plugin_message_names($sink->get_messages()));
    }

    /**
     * A late declined answer does not change a completed order.
     */
    public function test_fail_order_leaves_a_completed_order_untouched(): void {
        global $DB;

        $transaction = $this->create_pending_transaction('100000000006');
        $this->helper->complete_order($transaction, $this->response('100000000006', true));

        $failed = $this->helper->fail_order($transaction, $this->response('100000000006', false));

        $this->assertFalse($failed);
        $stored = $DB->get_record('paygw_librapay_transactions', ['id' => $transaction->id]);
        $this->assertSame(librapay_helper::STATUS_COMPLETED, $stored->status);
        $this->assertSame('0', $stored->action);
        $this->assertSame(1, $this->count_payments());
    }

    /**
     * An approval that follows a declined answer for the same order is still delivered.
     */
    public function test_complete_order_after_a_failed_answer_still_delivers(): void {
        $transaction = $this->create_pending_transaction('100000000007');
        $this->helper->fail_order($transaction, $this->response('100000000007', false));

        $completed = $this->helper->complete_order($transaction, $this->response('100000000007', true));

        $this->assertTrue($completed);
        $this->assertSame(1, $this->count_payments());
    }
}
