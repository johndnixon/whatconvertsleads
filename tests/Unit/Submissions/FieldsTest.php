<?php

/**
 * Tests for the form's fixed fields.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Submissions;

use Brain\Monkey\Functions;
use WHATCLEADS\Api\Client;
use WHATCLEADS\Settings;
use WHATCLEADS\Submissions\Fields;
use WHATCLEADS\Tests\Unit\TestCase;

/**
 * @covers \WHATCLEADS\Submissions\Fields
 */
final class FieldsTest extends TestCase
{

    protected function setUp(): void
    {
        parent::setUp();

        // Closer to WordPress than the shared stub: runs of white space are collapsed.
        Functions\when('sanitize_text_field')->alias(
            static fn($value): string => trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $value)))
        );
        Functions\when('sanitize_textarea_field')->alias(
            static fn($value): string => trim(strip_tags((string) $value))
        );
        Functions\when('esc_url_raw')->alias(
            static function ($url, $protocols = null): string {
                $scheme = strtolower((string) parse_url((string) $url, PHP_URL_SCHEME));

                return in_array($scheme, (array) $protocols, true) ? (string) $url : '';
            }
        );
    }

    /**
     * @param array<string, mixed> $over Values to change.
     * @return array<string, mixed>
     */
    private function valid(array $over = array()): array
    {
        return array_merge(
            array(
                'name'    => 'Ada Lovelace',
                'email'   => 'ada@example.com',
                'phone'   => '+44 20 7946 0958',
                'message' => 'Hello there',
            ),
            $over
        );
    }

    /**
     * @param array<string, mixed> $over Values to change.
     * @return array<string, string>
     */
    private function clean(array $over = array()): array
    {
        $result = Fields::sanitize($this->valid($over));
        $this->assertIsArray($result, 'Expected the input to be valid.');

        return $result;
    }

    /**
     * @param array<string, mixed> $over Values to change.
     * @return array<string, string> Field => message.
     */
    private function errors(array $over): array
    {
        $result = Fields::sanitize($this->valid($over));
        $this->assertInstanceOf(\WP_Error::class, $result, 'Expected the input to be invalid.');
        $this->assertSame(Fields::ERROR_INVALID, $result->get_error_code());
        $this->assertSame(400, $result->get_error_data()['status']);

        return $result->get_error_data()['fields'];
    }

    // ---- sanitize: valid input -------------------------------------------------

    public function test_valid_input_gives_clean_values(): void
    {
        $clean = $this->clean(array('form_name' => 'Contact page', 'page_url' => 'https://example.com/contact/'));

        $this->assertSame('Ada Lovelace', $clean['name']);
        $this->assertSame('ada@example.com', $clean['email']);
        $this->assertSame('+44 20 7946 0958', $clean['phone']);
        $this->assertSame('+442079460958', $clean['phone_e164']);
        $this->assertSame('Hello there', $clean['message']);
        $this->assertSame('Contact page', $clean['form_name']);
        $this->assertSame('https://example.com/contact/', $clean['page_url']);
    }

    public function test_phone_and_message_are_optional(): void
    {
        $clean = $this->clean(array('phone' => '', 'message' => ''));

        $this->assertSame('', $clean['phone']);
        $this->assertSame('', $clean['phone_e164']);
        $this->assertSame('', $clean['message']);
    }

    public function test_missing_keys_count_as_empty(): void
    {
        $result = Fields::sanitize(array());

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame(array('name', 'email'), array_keys($result->get_error_data()['fields']));
    }

    public function test_tags_and_extra_spaces_are_removed_from_single_line_fields(): void
    {
        $clean = $this->clean(array('name' => "  <b>Ada</b>\n  Lovelace  "));

        $this->assertSame('Ada Lovelace', $clean['name']);
    }

    public function test_message_keeps_its_line_breaks_but_loses_tags(): void
    {
        $clean = $this->clean(array('message' => "Line one\n<script>x</script>Line two"));

        $this->assertSame("Line one\nxLine two", $clean['message']);
    }

    public function test_form_name_defaults_when_missing_or_blank(): void
    {
        $this->assertSame(Fields::DEFAULT_FORM_NAME, $this->clean()['form_name']);
        $this->assertSame(Fields::DEFAULT_FORM_NAME, $this->clean(array('form_name' => '   '))['form_name']);
    }

    public function test_a_long_form_name_is_cut_not_rejected(): void
    {
        $clean = $this->clean(array('form_name' => str_repeat('é', 150)));

        $this->assertSame(Fields::MAX_FORM_NAME, mb_strlen($clean['form_name'], 'UTF-8'));
    }

    /**
     * @dataProvider provide_bad_page_urls
     *
     * @param mixed $value The page_url the browser sent.
     */
    public function test_only_web_addresses_are_kept_as_the_page_url($value): void
    {
        $this->assertSame('', $this->clean(array('page_url' => $value))['page_url']);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function provide_bad_page_urls(): array
    {
        return array(
            'javascript' => array('javascript:alert(1)'),
            'ftp'        => array('ftp://example.com/file'),
            'not a url'  => array('hello'),
            'too long'   => array('https://example.com/' . str_repeat('a', 2000)),
            'array'      => array(array('https://example.com/')),
            'empty'      => array(''),
        );
    }

    // ---- sanitize: invalid input -----------------------------------------------

    public function test_name_is_required(): void
    {
        $this->assertSame(array('name'), array_keys($this->errors(array('name' => '   '))));
    }

    public function test_email_is_required(): void
    {
        $this->assertSame(array('email'), array_keys($this->errors(array('email' => ''))));
    }

    /**
     * @dataProvider provide_bad_emails
     *
     * @param string $email The address.
     */
    public function test_a_bad_email_is_rejected(string $email): void
    {
        $this->assertSame(array('email'), array_keys($this->errors(array('email' => $email))));
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function provide_bad_emails(): array
    {
        return array(
            'no at sign' => array('ada.example.com'),
            'no domain'  => array('ada@'),
            'spaces'     => array('ada lovelace@example.com'),
            'too long'   => array(str_repeat('a', 250) . '@example.com'),
        );
    }

    public function test_fields_over_their_limit_are_rejected_counting_characters_not_bytes(): void
    {
        // 100 accented letters are 200 bytes, and still fit.
        $this->assertSame(str_repeat('é', 100), $this->clean(array('name' => str_repeat('é', 100)))['name']);

        $this->assertSame(array('name'), array_keys($this->errors(array('name' => str_repeat('é', 101)))));
        $this->assertSame(array('phone'), array_keys($this->errors(array('phone' => '+' . str_repeat('1', 40)))));
        $this->assertSame(array('message'), array_keys($this->errors(array('message' => str_repeat('x', 2001)))));
        $this->assertSame(str_repeat('x', 2000), $this->clean(array('message' => str_repeat('x', 2000)))['message']);
    }

    public function test_every_problem_is_reported_at_once(): void
    {
        $errors = $this->errors(array('name' => '', 'email' => 'nope', 'message' => str_repeat('x', 2001)));

        $this->assertSame(array('name', 'email', 'message'), array_keys($errors));
        $this->assertContainsOnly('string', $errors);
    }

    public function test_values_that_are_not_text_count_as_empty(): void
    {
        // A request like name[]=x must not become the word "Array" or crash.
        $errors = $this->errors(array('name' => array('x'), 'email' => array('a@example.com')));

        $this->assertSame(array('name', 'email'), array_keys($errors));

        $clean = $this->clean(array('phone' => array('1'), 'message' => new \stdClass()));
        $this->assertSame('', $clean['phone']);
        $this->assertSame('', $clean['message']);
    }

	// ---- normalize_phone -------------------------------------------------------

    /**
     * @dataProvider provide_phones
     *
     * @param string $typed    What the visitor typed.
     * @param string $expected The E.164 number, or ''.
     */
    public function test_normalize_phone(string $typed, string $expected): void
    {
        $this->assertSame($expected, Fields::normalize_phone($typed));
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function provide_phones(): array
    {
        return array(
            'already E.164'            => array('+12025550143', '+12025550143'),
            'spaces'                   => array('+1 202 555 0143', '+12025550143'),
            'dashes and brackets'      => array('+1 (202) 555-0143', '+12025550143'),
            'dots'                     => array('+1.202.555.0143', '+12025550143'),
            'unicode dash'             => array("+1 202\u{2011}555\u{2013}0143", '+12025550143'),
            'non-breaking space'       => array("+44\u{00A0}20\u{00A0}7946\u{00A0}0958", '+442079460958'),
            'surrounding space'        => array('  +33 1 23 45 67 89  ', '+33123456789'),
            '00 for plus'              => array('0044 20 7946 0958', '+442079460958'),
            'shortest allowed (7)'     => array('+1234567', '+1234567'),
            'longest allowed (15)'     => array('+123456789012345', '+123456789012345'),
            'no country code'          => array('(202) 555-0143', ''),
            'local format'             => array('020 7946 0958', ''),
            'too short'                => array('+123456', ''),
            'too long'                 => array('+1234567890123456', ''),
            'country code starts at 0' => array('+0123456789', ''),
            'letters'                  => array('+1 202 555 CALL', ''),
            'extension'                => array('+1 202 555 0143 ext 5', ''),
            'plus in the middle'       => array('1+2025550143', ''),
            'only a plus'              => array('+', ''),
            'empty'                    => array('', ''),
            'blank'                    => array('   ', ''),
        );
    }

    // ---- to_lead_fields --------------------------------------------------------

    public function test_lead_fields_use_the_documented_api_fields(): void
    {
        $fields = Fields::to_lead_fields($this->clean(array('form_name' => 'Contact page', 'page_url' => 'https://example.com/contact/')));

        $this->assertSame(
            array(
                'lead_type'         => 'web_form',
                'send_notification' => false,
                'email_address'     => 'ada@example.com',
                'phone_number'      => '+442079460958',
                'form_name'         => 'Contact page',
                'lead_url'          => 'https://example.com/contact/',
                'additional_fields' => array(
                    'Name'    => 'Ada Lovelace',
                    'Message' => 'Hello there',
                ),
            ),
            $fields
        );
    }

    public function test_notifications_are_always_off(): void
    {
        $this->assertFalse(Fields::to_lead_fields($this->clean())['send_notification']);
    }

    public function test_an_empty_message_is_not_sent(): void
    {
        $fields = Fields::to_lead_fields($this->clean(array('message' => '')));

        $this->assertSame(array('Name' => 'Ada Lovelace'), $fields['additional_fields']);
    }

    public function test_a_phone_number_that_cannot_be_converted_is_kept_as_typed(): void
    {
        $fields = Fields::to_lead_fields($this->clean(array('phone' => '(202) 555-0143')));

        $this->assertSame('', $fields['phone_number']);
        $this->assertSame('(202) 555-0143', $fields['additional_fields']['Phone (as entered)']);
    }

    public function test_a_converted_phone_number_is_not_repeated_in_additional_fields(): void
    {
        $fields = Fields::to_lead_fields($this->clean());

        $this->assertArrayNotHasKey('Phone (as entered)', $fields['additional_fields']);
    }

    public function test_no_phone_at_all_adds_nothing(): void
    {
        $fields = Fields::to_lead_fields($this->clean(array('phone' => '')));

        $this->assertSame('', $fields['phone_number']);
        $this->assertArrayNotHasKey('Phone (as entered)', $fields['additional_fields']);
    }

    public function test_the_labels_are_not_translated(): void
    {
        // Even if a translation plugin changes every string, WhatConverts gets stable labels.
        Functions\when('__')->alias(static fn($text) => 'XX ' . $text);

        $fields = Fields::to_lead_fields($this->clean(array('phone' => '(202) 555-0143')));

        $this->assertSame(array('Name', 'Message', 'Phone (as entered)'), array_keys($fields['additional_fields']));
    }

    public function test_a_lead_made_here_is_accepted_by_the_demo_api(): void
    {
        // The demo responder checks what the real API documents: lead_type,
        // send_notification, the email format and E.164 phone numbers.
        $settings = new Settings();
        $this->assertTrue($settings->update(array('api_token' => Settings::DEMO_TOKEN, 'api_secret' => 'anything')));

        $result = (new Client($settings))->create_lead(Fields::to_lead_fields($this->clean()));

        $this->assertIsArray($result, is_wp_error($result) ? $result->get_error_message() : '');
        $this->assertArrayHasKey('lead_id', $result);
        $this->assertSame('ada@example.com', $result['contact_email_address']);
        $this->assertSame('+442079460958', $result['contact_phone_number']);
    }
}
