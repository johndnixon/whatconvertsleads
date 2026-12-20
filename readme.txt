=== WhatConverts Lead Connector ===
Contributors: REPLACE_ME
Tags: whatconverts, leads, contact form, lead tracking, api
Requires at least: 6.4
Tested up to: 6.4
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See recent WhatConverts leads in WordPress, and send contact form submissions to WhatConverts as new leads.

== Description ==

Connects your site to your [WhatConverts](https://www.whatconverts.com/) account through the WhatConverts API. You need a WhatConverts account and an API key (a token and a secret) from your WhatConverts profile.

**Leads screen**

A WhatConverts item in the admin menu, with Leads and Settings links under it, lists your leads: date created, lead type, source and status. It shows the last 7 days by default and has a date range selector. Results are kept for 10 minutes so the screen does not ask WhatConverts on every visit, and a Refresh button fetches fresh results at once. Only administrators can see the screen.

**Contact form**

Put a contact form on any page with the shortcode or the block. Each submission is sent to WhatConverts as a new lead.

* Shortcode: `[whatconverts_form]`, or `[whatconverts_form form_name="Contact page" button_text="Get in touch"]`
* Block: "WhatConverts Form" in the block editor (Widgets category), with the same two settings in the sidebar.
* `form_name` is the name WhatConverts shows for the form, so leads from different pages can be told apart. The default is "Website form", and a longer name than 100 characters is cut.
* `button_text` is the label on the submit button. The default is "Send", and a longer label than 40 characters is cut.

The form has a fixed set of fields: name and email (required), phone and message (optional). The phone field accepts numbers from any country. Visitors see the form only after the API token and secret are saved.

If WhatConverts cannot be reached at the moment (for example it is down or rate limiting), the submission is kept on your site and sent again later. See "Privacy" below for what is kept and for how long.

**Settings**

The Settings screen (under WhatConverts in the admin menu, and also under Settings) is where an administrator saves the API token and secret and tests the connection. The secret is never shown again in full once saved, and it is never sent to the browser. "Disconnect" removes the saved credentials and everything the plugin cached or queued.

**Demo mode**

To try the plugin without a WhatConverts account, save the token `whatcleads_demo` with any secret. The plugin then shows sample leads and keeps the leads created by your form on your own site, with no request to WhatConverts. Tokens such as `whatcleads_demo_401`, `whatcleads_demo_429`, `whatcleads_demo_500`, `whatcleads_demo_timeout` and `whatcleads_demo_flaky` pretend that WhatConverts is failing, so you can see how the plugin copes.

**Not included**

This plugin does not add the WhatConverts tracking script to your site, does not send WhatConverts email notifications for the leads it creates, and has no form builder.

== External services ==

This plugin connects to the WhatConverts API, a service run by WhatConverts (Icon Digital, LLC), at `https://app.whatconverts.com/api/v1/`. It needs your WhatConverts account to work. The connection is always over HTTPS, and every request is signed in with the API token and secret you save in the plugin settings.

* WhatConverts Terms of Use: https://www.whatconverts.com/terms-of-use
* WhatConverts Privacy Policy: https://www.whatconverts.com/privacy-policy

The plugin contacts WhatConverts only in these situations:

1. **When an administrator opens the Leads screen** (or presses Refresh, or changes the date range) and the results are not already kept. The request asks for your leads in the chosen dates and carries the API token and secret. No visitor data is sent.
2. **When an administrator tests the connection** on the settings screen. A request for one lead is sent with the API token and secret. No visitor data is sent.
3. **When a visitor sends the contact form** (and again for each retry, if WhatConverts could not take it the first time). The request creates a lead and contains: the name, email address, phone number and message the visitor typed; the form name; and the address of the page the form was on, without any query string. It is sent as a "web form" lead with WhatConverts's email notification switched off. The visitor's IP address is not sent.

The plugin does not contact any other service. The phone number field's script and styles are included in the plugin and loaded from your own site, not from a CDN. Nothing is sent to anyone in demo mode.

== Privacy ==

**What the plugin stores on your site**

* The API token and secret you save, in the WordPress options table. Anyone who can read your database can read them, as with any plugin that keeps an API key.
* A copy of recent lead pages from WhatConverts (date, type, source and status of each lead) for 10 minutes, as a WordPress transient. It holds no names, emails or messages.
* Contact form submissions that WhatConverts could not take at once: name, email, phone, message, form name and page address, in a table of the plugin's own, until they are sent. A submission is tried again after 5 minutes, 30 minutes, 2 hours, 12 hours and 24 hours. After that, or if WhatConverts refuses it, it is marked failed. Failed and unsent submissions are deleted after 30 days. A submission that was sent is deleted straight away.
* A counter used to stop one visitor from sending too many forms (5 in 10 minutes). It is named after a salted hash of the visitor's IP address, not the address itself, and it expires after 10 minutes. The IP address is never stored or sent anywhere.
* A note that lasts one minute after the plugin is activated, so it can open its Settings screen. It holds no personal data.
* The plugin sets no cookies and has no tracking.
* In demo mode, sample leads you create are stored as an ID, time, type, status and source. Nothing the visitor typed is kept.

**Removing the data**

"Disconnect" in the settings removes the saved token and secret, the cached lead pages, the queued submissions and the demo data. Deleting the plugin from the Plugins screen (the plugin asks whether you want to deactivate it temporarily or remove it permanently) removes everything the plugin stored, including its table. Deactivating on its own removes nothing except the plugin's scheduled tasks.

Leads already in WhatConverts stay in WhatConverts. This plugin never deletes them.

Code you add with the `whatcleads_lead_payload` filter or the `whatcleads_lead_created` action can see, change and send on what visitors typed. Whoever adds that code is responsible for what it does with the data.

**What to tell your visitors**

If you use the contact form, your privacy policy should say that the details a visitor enters are sent to WhatConverts. WhatConverts's own policy is linked above.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install the plugin from the Plugins screen, and activate it. The plugin then opens its Settings screen. (It does not do this if an API token and secret are already saved.)
2. In WhatConverts, open your profile and create or copy an API key. It has a token and a secret.
3. On the Settings screen (WhatConverts, then Settings, in the admin menu) enter the token and secret, save, and press the test button.
4. Open WhatConverts in the admin menu to see your leads.
5. To add the contact form, insert the "WhatConverts Form" block, or put `[whatconverts_form]` in a page.

== Frequently Asked Questions ==

= Where do I find the API token and secret? =

In your WhatConverts account, in your profile's API key.

= Is my secret safe? =

It is kept in the WordPress options table, is only ever sent to WhatConverts over HTTPS, and is never sent to the browser. After you save it, only the last four characters are shown. The plugin never follows redirects with your credentials.

= Does the form send an email to my visitors or to me? =

No email is sent by this plugin. WhatConverts's own email notification is switched off for leads created by the form. Set up any notifications in WhatConverts.

= What happens if WhatConverts is down when someone sends the form? =

The visitor sees the same thank-you message, and the submission is kept and sent again later (see "Privacy"). Retries run through WordPress's scheduled tasks, which run when your site gets visitors, so a very quiet site may retry late. If WhatConverts refuses the API token and secret, the submission is kept too, because you can fix that: when you save working credentials on the Settings screen, everything that was waiting for them is sent again within a minute or so (on your site's next visit), even a submission that had used up its retries. A submission that WhatConverts refuses for a reason that waiting cannot fix, such as an email address it rejects, is not retried.

= Can visitors see anything from my WhatConverts account? =

No. The public contact form route only accepts a submission and answers with a short message. Leads are only ever shown to administrators.

= Can I change the form's fields? =

Not in this version. The fields are fixed: name, email, phone and message.

= Does it work with phone numbers from other countries? =

Yes. The phone field has a country picker, and the number is sent in international form.

= Can I use this on multisite? =

It is built and tested for a single site. If you delete the plugin on a network, the data it stored on each site is removed.

= Can I change how long results are kept, the retry timing, or what is sent to WhatConverts? =

Yes. The plugin has filters and actions for this. They are listed, with examples, under "Developer hooks" below.

== How the form is sent to WhatConverts ==

The contact form creates a lead with `POST /leads`, sent form-encoded. This is how each part of the form is mapped, and what was assumed where the API documentation does not say.

**Mapping**

* `lead_type`: always `web_form`.
* `send_notification`: always `false`, so WhatConverts sends no email for these leads.
* Email: `email_address`.
* Phone: `phone_number`, in international (E.164) form such as `+12025550143`. If a number cannot be turned into that form, `phone_number` is left out and the number is sent as typed in `additional_fields[Phone (as entered)]`, so nothing the visitor typed is lost.
* Name: `additional_fields[Name]`.
* Message: `additional_fields[Message]`, only when the visitor wrote one.
* Form name: `form_name`.
* Page: `lead_url`, the address of the page the form was on, without any query string or fragment.

Not sent: `profile_id` (a profile API key does not need it), `ip_address` (the visitor's address is not sent, see "Privacy"), `landing_url`, and the tracking and campaign fields.

**Assumptions**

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

== Developer hooks ==

All hooks start with `whatcleads_`. Add them from your theme's `functions.php` or from a plugin of your own.

**Filters**

* `whatcleads_lead_payload` (array `$fields`): change the lead before it is sent to WhatConverts. The array uses the WhatConverts API's own field names: `lead_type`, `send_notification`, `email_address`, `phone_number`, `form_name`, `lead_url` and `additional_fields` (an array of label and value). Return the changed array. A return value that is not an array is ignored, and so is an error thrown by your code; the lead is then sent as it was. It runs for every try, including retries, and in demo mode. Anything you add is sent to WhatConverts.
* `whatcleads_api_base_url` (string `$url`): the WhatConverts API address, `https://app.whatconverts.com/api/v1/` by default. It must be an https address, because the token and secret are sent with every request. You can also set the constant `WHATCLEADS_API_BASE_URL` in `wp-config.php`.
* `whatcleads_leads_cache_ttl` (int `$seconds`): how long the Leads screen keeps results. The default is 600. Return 0 to turn the saved results off.
* `whatcleads_retry_delays` (array `$seconds`): how long to wait before each retry of a submission that could not be sent. The default is `array( 300, 1800, 7200, 43200, 86400 )`, which is also the number of retries. An empty or invalid list falls back to the default.
* `whatcleads_submission_rate_limit` (array `$limit`): how many form submissions one visitor may send, as `array( 'limit' => 5, 'window' => 600 )` (a count, and a number of seconds). Values that are not whole numbers above zero fall back to the defaults.
* `whatcleads_client_ip` (string `$ip`): the address used to recognize a visitor for the rate limit. It is `REMOTE_ADDR` by default. Return the real address if your site is behind a proxy or CDN. An empty string means "unknown", and an unknown visitor is not limited. The address is only used to make a salted hash. It is never stored or sent anywhere.

**Actions**

* `whatcleads_lead_created` (int `$lead_id`, array `$fields`, bool `$is_demo_mode`): WhatConverts accepted a new lead. It runs once per lead, for the first try and for a retry that worked, after the lead exists. `$fields` is the payload that was sent, after the `whatcleads_lead_payload` filter. `$is_demo_mode` is true when nothing really left your site. An error thrown by your code is caught and ignored, so a bug in it cannot cause the same lead to be sent twice. Register it with an accepted-arguments count of 3 to receive all three values.
* `whatcleads_submission_error` (string `$reason`): a visitor was told their message could not be sent. `$reason` is an error code such as `whatcleads_request_rejected`. It holds nothing the visitor typed, so it is safe to log.
* `whatcleads_disconnected`: an administrator pressed Disconnect and the saved token and secret were removed. The plugin's own caches and queue use it to remove their data. If you store anything of your own that belongs with the connection, remove it here.

**Examples**

`$fields` holds what visitors typed. Treat it as personal data, and do not log it or send it elsewhere without a reason.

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

== Third-party code ==

* **intl-tel-input** 29.5.13 by Jack O'Connor, MIT license, https://github.com/jackocnr/intl-tel-input. It provides the phone field's country picker. Its files are in `assets/vendor/intl-tel-input/`, unchanged from the npm package (`bin/vendor-intl-tel-input.sh` fetches them and checks their checksum). Its `utils.js` contains rules from Google's libphonenumber and the Google Closure Library, both licensed under the Apache License 2.0 (the notice is at the top of that file). The package also supplies the flag images.
* WordPress's own scripts (React, components, API fetch, translations) are loaded from WordPress, not included. The compiled scripts in `build/` contain only this plugin's own code.

== Source code ==

The scripts in `build/` are compiled from the files in `src/` with `@wordpress/scripts`. To rebuild them, run `npm install` and then `npm run build` in the plugin folder. `assets/form.js` and `assets/deactivate.js` are written by hand and are not compiled. The only minified file that is not ours is `assets/vendor/intl-tel-input/js/intlTelInput.min.js`; its source is at the intl-tel-input address above.

== Changelog ==

= 0.1.0 =
* First version: settings screen, leads screen, contact form (shortcode and block), retry of unsent submissions, demo mode.