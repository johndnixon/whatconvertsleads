# WhatConverts Lead Connector

A WordPress plugin that connects a site to the WhatConverts API v1: a settings screen for the API token and secret, a leads screen, and a contact form (shortcode and block) that sends each submission to WhatConverts as a new lead.

This file has the setup steps, how to run the tests, the list of filters and actions, the assumptions, and the written answers. The WordPress.org description is in `readme.txt`, and the reasons behind the larger choices are in `DECISIONS.md` (in the repository, not in the release zip). The hook list and the assumptions here are the same text as in `readme.txt`, and a test fails if they drift apart or from the code.

## Install, run and test

**To try it** you need WordPress 6.4 or later and PHP 8.0 or later. The compiled admin screens and form block (`build/`) and the phone field's library (`assets/vendor/intl-tel-input/`) are committed, so a copy from the repository works as it is. The commands below are for working on the code.

```
composer install                          # test tools only; the plugin itself needs no packages
npm install
npm run build                             # after any change in src/: rebuilds build/. Commit the result with the change
bash bin/vendor-intl-tel-input.sh         # only to change the phone library's version (needs network)
```

Put the folder in `wp-content/plugins/whatconvertsleads` and activate it. Activation opens the Settings screen. With no WhatConverts account, save the token `whatcleads_demo` with any secret and the whole plugin works against sample data: the Leads screen lists sample leads and the form creates leads that stay on your site. The tokens `whatcleads_demo_401`, `_429`, `_500`, `_400`, `_timeout` and `_flaky` pretend that WhatConverts is failing, which is the way to watch the error messages and the retry queue. With a real profile API key (WhatConverts, Tracking, Integrations, API Keys), enter its token and secret and press "Test connection". To put the form on a page use `[whatconverts_form]` or the "WhatConverts Form" block.

**To test it** (Node 22.13 or later, npm 10 or later):

```
composer test        # PHPUnit: no network, the HTTP layer is replaced in every test
npm run test:js      # Jest: the admin screens and the form script
npm run lint:js      # JavaScript coding standards
```

The PHP tests never call a real API: `wp_remote_request` is replaced in each test, and the test base URL is `https://api.example.test/v1/`. Some tests also read `readme.txt`, `README.md` and the source, so a number that changes in one place and not the other fails.

**To build the release zip:** `bash bin/build.sh` writes `dist/whatconvertsleads-<version>.zip` (needs bash, rsync, zip, PHP and npm; Composer only if the plugin ever gets production packages, because it ships no `vendor/` folder today). Run the WordPress Plugin Check plugin on the unzipped copy before submitting.

## Using the form

Put the contact form on any page or post with the shortcode or the block. Each submission is sent to WhatConverts as a new lead.

```
[whatconverts_form]
[whatconverts_form form_name="Contact page" button_text="Get in touch"]
```

The block is "WhatConverts Form" in the block editor (Widgets category). Its sidebar has the same two settings.

| Option | What it does | Default | Longest |
| --- | --- | --- | --- |
| `form_name` | The name WhatConverts shows for the form, so leads from different pages can be told apart. It is sent as the lead's `form_name`. | `Website form` | 100 characters |
| `button_text` | The label on the submit button. | `Send` | 40 characters |

Longer values are cut, and any other shortcode attribute is ignored. The form has a fixed set of fields: name and email (required), phone and message (optional). Visitors see no form until the API token and secret are saved; an administrator sees a note with a link to the settings instead.

## Filters and actions

All hooks start with `whatcleads_`. Add them from your theme's `functions.php` or from a plugin of your own.

### Filters

* `whatcleads_lead_payload` (array `$fields`): change the lead before it is sent to WhatConverts. The array uses the WhatConverts API's own field names: `lead_type`, `send_notification`, `email_address`, `phone_number`, `form_name`, `lead_url` and `additional_fields` (an array of label and value). Return the changed array. A return value that is not an array is ignored, and so is an error thrown by your code; the lead is then sent as it was. It runs for every try, including retries, and in demo mode. Anything you add is sent to WhatConverts.
* `whatcleads_api_base_url` (string `$url`): the WhatConverts API address, `https://app.whatconverts.com/api/v1/` by default. It must be an https address, because the token and secret are sent with every request. You can also set the constant `WHATCLEADS_API_BASE_URL` in `wp-config.php`.
* `whatcleads_leads_cache_ttl` (int `$seconds`): how long the Leads screen keeps results. The default is 600. Return 0 to turn the saved results off.
* `whatcleads_retry_delays` (array `$seconds`): how long to wait before each retry of a submission that could not be sent. The default is `array( 300, 1800, 7200, 43200, 86400 )`, which is also the number of retries. An empty or invalid list falls back to the default.
* `whatcleads_submission_rate_limit` (array `$limit`): how many form submissions one visitor may send, as `array( 'limit' => 5, 'window' => 600 )` (a count, and a number of seconds). Values that are not whole numbers above zero fall back to the defaults.
* `whatcleads_client_ip` (string `$ip`): the address used to recognize a visitor for the rate limit. It is `REMOTE_ADDR` by default. Return the real address if your site is behind a proxy or CDN. An empty string means "unknown", and an unknown visitor is not limited. The address is only used to make a salted hash. It is never stored or sent anywhere.

### Actions

* `whatcleads_lead_created` (int `$lead_id`, array `$fields`, bool `$is_demo_mode`): WhatConverts accepted a new lead. It runs once per lead, for the first try and for a retry that worked, after the lead exists. `$fields` is the payload that was sent, after the `whatcleads_lead_payload` filter. `$is_demo_mode` is true when nothing really left your site. An error thrown by your code is caught and ignored, so a bug in it cannot cause the same lead to be sent twice. Register it with an accepted-arguments count of 3 to receive all three values.
* `whatcleads_submission_error` (string `$reason`): a visitor was told their message could not be sent. `$reason` is an error code such as `whatcleads_request_rejected`. It holds nothing the visitor typed, so it is safe to log.
* `whatcleads_disconnected`: an administrator pressed Disconnect and the saved token and secret were removed. The plugin's own caches and queue use it to remove their data. If you store anything of your own that belongs with the connection, remove it here.

### Examples

`$fields` holds what visitors typed. Treat it as personal data, and do not log it or send it elsewhere without a reason.

```php
add_filter(
    'whatcleads_lead_payload',
    function ( array $fields ): array {
        $fields['additional_fields']['Campaign'] = 'Winter sale';

        return $fields;
    }
);

add_action(
    'whatcleads_lead_created',
    function ( int $lead_id, array $fields, bool $is_demo_mode ): void {
        if ( ! $is_demo_mode ) {
            do_action( 'my_site_lead_sent', $lead_id );
        }
    },
    10,
    3
);

// Keep results for one hour.
add_filter( 'whatcleads_leads_cache_ttl', fn() => HOUR_IN_SECONDS );
```

## How the form is sent to WhatConverts

The contact form creates a lead with `POST /leads`, sent form-encoded. This is how each part of the form is mapped, and what was assumed where the API documentation does not say.

### Mapping

* `lead_type`: always `web_form`.
* `send_notification`: always `false`, so WhatConverts sends no email for these leads.
* Email: `email_address`.
* Phone: `phone_number`, in international (E.164) form such as `+12025550143`. If a number cannot be turned into that form, `phone_number` is left out and the number is sent as typed in `additional_fields[Phone (as entered)]`, so nothing the visitor typed is lost.
* Name: `additional_fields[Name]`.
* Message: `additional_fields[Message]`, only when the visitor wrote one.
* Form name: `form_name`.
* Page: `lead_url`, the address of the page the form was on, without any query string or fragment.

Not sent: `profile_id` (a profile API key does not need it), `ip_address` (the visitor's address is not sent, see "Privacy"), `landing_url`, and the tracking and campaign fields.

### Assumptions

* The API has no plain "name" field for a web form lead. The documentation lists `message` and `sender_name`, but marks them as for text message and email leads only, so the plugin uses `additional_fields` for the name and message instead. The `whatcleads_lead_payload` filter can change this if you prefer other fields.
* The documentation says lead types and statuses are written like `web_form` and `repeat`, but its own example shows `Phone Call` and `Repeat`. The Leads screen accepts both and shows the first kind as "Web form" and "Repeat".
* The documentation does not say which format `phone_number` expects. Its examples use E.164, so that is what is sent.
* `start_date` and `end_date` are sent as UTC times: the first second of the first day to the last second of the last day. The documentation says a date alone is accepted but not whether an `end_date` date alone includes that day, so the plugin does not depend on it. The Leads screen's "last 7 days" means today and the six days before it, by the UTC calendar. A range may span up to 400 days, as the API allows.
* The Leads screen asks for 25 leads a page by default and at most 100. The API allows more.
* Errors are read from the `error_message` in the JSON body. The documentation does not publish a list of status codes, so the plugin goes by the kind of status only: 401 means the credentials were refused: the admin is told to check the token and secret, and a form submission is kept and retried like a temporary failure, since saving working credentials fixes it; 429, any 5xx status, a timeout and a connection failure are temporary; any other status that is not a success is shown as a failure, with the API's message.
* A temporary failure when a visitor sends the form is retried up to five more times, after 5 minutes, 30 minutes, 2 hours, 12 hours and 24 hours. After that, or on any other failure, the submission is not retried. The exception is a submission held for rejected credentials: saving working credentials gives it a new set of retries, starting 30 seconds later.
* A timeout can happen after WhatConverts has already created the lead. The documentation does not describe a way to make a create request safe to repeat, so a retry after a timeout can, rarely, create the same lead twice.
* The limits in the documentation (10,000 requests a day and 20 at the same time for each key) are far above what this plugin needs: one request when an administrator loads or refreshes the Leads screen (results are kept for 10 minutes) and one for each form submission or retry. It does not count requests or limit how many run at once.
* The base URL is `https://app.whatconverts.com/api/v1/`. It can be changed with the `WHATCLEADS_API_BASE_URL` constant or the `whatcleads_api_base_url` filter, and must be an https address.

## Security: secrets and untrusted input

**The API secret.** It is saved in the plugin's option and is only ever sent to WhatConverts. The settings route never returns it: the browser gets a masked form (bullets and the last four characters, and only when the secret is long enough that four characters give nothing away). The setting is not exposed through the REST settings index, and every settings, test and leads route needs the `manage_options` capability and the REST nonce. Credentials are only sent over https (a base URL that is not https is refused) and redirects are never followed, so a redirect cannot carry them somewhere else. It is stored as plain text in the options table, as WordPress stores most API keys: anyone who can read the database can read it, and the plugin does not pretend otherwise.

**Visitor input.** The contact form's route is public, so it is the main place untrusted input arrives. Each field is sanitized, checked and length-limited on the server whatever the browser did; only the form's own fields are used, and any other parameter is ignored. It has no nonce on purpose (cached pages would carry a stale one); a honeypot field and a rate limit of 5 submissions per 10 minutes per visitor hold abuse back. The rate limit keys on a salted hash of the IP address, which is never stored or sent to WhatConverts. The page address sent with a lead has its query string and fragment removed.

**Data from the API.** Lead values are reduced to four text columns and sanitized before they are cached or sent to the browser, and error messages from the API are sanitized and shortened. The browser draws them as text, not HTML. Database queries that take a value use `$wpdb->prepare`.

## Failure: the API is slow or down

Every request has a 15 second timeout. On the Leads screen the admin gets a plain message for bad credentials, a timeout, rate limiting or a server error, and a failed fetch is never cached, so the next try asks again; results already cached stay until they expire or are refreshed.

For the form, a visitor can wait up to 15 seconds on the first attempt. If WhatConverts then fails in a way that may pass (a timeout, a dropped connection, 429 or any 5xx), or rejects the API credentials, which only the admin can fix, the submission is saved on the site and the visitor sees the normal thank-you message. WP-Cron sends it again after 5 minutes, 30 minutes, 2 hours, 12 hours and 24 hours, then gives up; saved submissions are deleted after 30 days. When the admin saves working credentials, everything held for rejected credentials, even what already gave up, gets a new set of retries and the first one comes 30 seconds later. A failure that waiting cannot fix (a value WhatConverts rejects, or no credentials saved at all) is not retried, and the visitor is told the form could not be sent. Known limits: a timeout can happen after WhatConverts created the lead, so a retry can rarely create a duplicate; and there is no admin screen yet for waiting or failed submissions.

## AI: how it was used, and one thing it got wrong

I used Claude to scope the plugin and write it one file at a time. I decided the scope and the choices in `DECISIONS.md`, read each file, and ran the tests, linting and Plugin Check on my own machine and clicked through the result in WordPress before the next step. Claude also wrote the PHPUnit tests, and I had it break the code on purpose to confirm the tests noticed.

One thing it got wrong, found by hand and not by its tests: after a form submission had been saved for retry, I deactivated and reactivated the plugin and the submission sat in the queue and was never sent. Deactivation removes every scheduled task, including the one that retries each saved submission, and reactivation only put back the daily sweep, which did not run for an hour and then skipped recent rows. Every test passed because each piece worked alone; none ran that sequence. The fix schedules a one-off sweep 30 seconds after reactivation that gives waiting submissions a new retry, and the tests now reproduce my exact steps.