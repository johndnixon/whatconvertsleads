# Decision log

Decisions that shape the code and are easy to forget the reason for. Newest first.
This file is for developers: it stays in the repository and is left out of the release zip (see `.distignore`).

## 2026-12-19: built files and the phone library are committed

**Decision.** `build/` (the compiled admin screens and form block) and `assets/vendor/intl-tel-input/` (the phone field's library) are committed, although both are generated. `.gitignore` leaves out only `vendor/`, `node_modules/`, `dist/` and zips.

**Why.** A reviewer who clones the repository can put it in `wp-content/plugins/` and activate it at once, with no Node, no network and no build. The release zip is unaffected: `bin/build.sh` rebuilds `build/` from `src/` every time and checks that the library is there.

**Things to know.**

- **Stale build.** Nothing stops a change in `src/` from being committed without its rebuilt `build/`. After `npm run build`, `git status` should show no change that is not yours. The release build always rebuilds, so a stale `build/` in the repository never reaches a zip.
- **The library** was fetched by `bin/vendor-intl-tel-input.sh`, which checks it against the checksum npm publishes. The committed files are the unchanged output of that script.

## 2026-12-19: JSX compiled to createElement, so no React runtime is bundled

**Decision.** The four files with JSX (`src/index.js`, `src/form-block/Edit.js`, `src/settings/SettingsScreen.js`, `src/leads/LeadsScreen.js`) start with the comments `@jsxRuntime classic`, `@jsx createElement` and `@jsxFrag Fragment` and import `createElement` (and `Fragment`) from `@wordpress/element`. `webpack.config.js` no longer changes the dependency list.

**Why.** Plugin Check (run on the release zip) failed `build/index.js` and `build/form-block/index.js` with `inlined_react_jsx_runtime`. The earlier setup bundled React's `jsx-runtime` into our scripts on purpose, because the alternative, listing the `react-jsx-runtime` script as a dependency, only works from WordPress 6.6 and this plugin supports 6.4. Compiling JSX to plain `createElement` calls needs neither: `wp-element` exists in every WordPress version.

**Things to know.**

- **New JSX files** need the same three comment lines and the import, or the build goes back to the automatic runtime and Plugin Check fails again. They are `/* */` comments on purpose: `/** */` comments trip the JSDoc lint rule.
- **Checked.** After the change `build/*.js` contain no `jsx-runtime`, and `build/index.asset.php` lists only `wp-api-fetch`, `wp-components`, `wp-element`, `wp-i18n`. The 138 JavaScript tests and the JS lint pass unchanged.

## 2026-12-18: uninstall removes everything, and a test notices new storage

**Decision.** `uninstall.php` (run by WordPress when the plugin is deleted, by any route) calls `Uninstaller::run()`, which removes every option, transient, scheduled task and table the plugin made. The Disconnect action removes data too, but only the credentials, cache, queue and demo data; uninstall also removes the table and the version option.

**What is removed.** `whatcleads_settings` (token and secret), the submissions table and `whatcleads_db_version`, the retry and sweep cron events, cached lead pages (by the `whatcleads_cache_keys` index and by the `whatcleads_leads_` prefix), rate-limit counters (`whatcleads_rl_` prefix), `whatcleads_demo_leads` and `whatcleads_demo_failures`. Leads already in WhatConverts are not touched.

**Things to know.**

- **Drift guard.** `UninstallerTest` scans `includes/` for constants named `*OPTION` or `*PREFIX` whose value starts with `whatcleads_` and fails if uninstall does not remove one. Anything new that is stored must be named that way or added to `Uninstaller` by hand.
- **Clean process.** `UninstallFileTest` runs `uninstall.php` in a separate PHP process without the test suite's class loader, because WordPress runs it without the main plugin file. It also checks that opening the file directly does nothing.
- **Multisite.** On a network the data of every site is removed (one site at a time, always switching back). The plugin is not otherwise built for network activation.
- **Object cache.** Transients that live in a persistent object cache cannot be found by name. The lead pages are removed through the index; the rate-limit counters expire by themselves within ten minutes.

## 2026-12-18: the deactivation prompt, and what deactivating does

**Decision.** Clicking Deactivate for this plugin on the Plugins screen opens a box with two choices. *Deactivate temporarily* is the ordinary link: nothing is deleted. *Remove permanently* goes to `admin-post.php?action=whatcleads_remove` (nonce and capability checked), which deactivates the plugin and calls WordPress's own `delete_plugins()`. Deleting runs `uninstall.php`, which removes everything the plugin stored. Data is removed at uninstall and nowhere else.

**Why.**

1. **One place for cleanup.** Uninstall is the one hook WordPress guarantees on deletion, whichever way the plugin is deleted (this box, the Delete link, WP-CLI). The box only makes the choice visible.
2. **No lost data by accident.** Deactivation is how people troubleshoot. It keeps the saved token and secret, the settings and any submissions still waiting to be sent.
3. **Nothing breaks if it fails.** The box is built by `assets/deactivate.js` and its two choices are plain links. If the script does not load, the normal Deactivate link works.

**Things to know.**

- The box is shown only to people who may both deactivate and delete plugins, and not in the network admin. The bulk "Deactivate" action skips it and keeps the data.
- If `delete_plugins()` cannot finish in one request (some hosts need FTP details), the person is sent to WordPress's own "Delete Plugin" screen. The plugin is already deactivated by then.
- Deactivation removes the plugin's cron events (`Queue::unschedule_all()`, hooked with `register_deactivation_hook` in the main file). Stored submissions stay. When the plugin is switched on again, `Queue::schedule_sweep()` schedules the daily sweep and the sweep schedules retries for what is still waiting. `Queue::unschedule_all()` is static so it can run without building the rest of the plugin.
- `MainFileTest` reads `whatconvertsleads.php` as text and checks that the deactivation hook and the `Plugin` start-up are there, since that file cannot be run in a test.

**Revisit when.** The plugin supports multisite network activation (the box is skipped there today).

## 2026-12-18: the form block is dynamic, with a stand-in in the editor

**Decision.** The "WhatConverts Form" block (`whatconvertsleads/form`) is a server-rendered block. The post stores only two settings (`formName`, `buttonText`); `FormBlock::render()` calls the same `FormRenderer` the shortcode uses. In the editor the block shows a simple stand-in with the two settings in the sidebar, not the real form.

**Why.**

1. **One form.** Shortcode and block cannot drift apart, and a change to the form's markup needs no change to saved posts.
2. **No second copy of the form's script in the editor.** The real form loads a script and a phone library and talks to the REST route. That has no place inside the editor.
3. **No extra dependency.** A live preview would need `@wordpress/server-side-render`.

**Things to know.**

- `src/form-block/block.json` is copied by the build to `build/form-block/`. `FormBlock` registers the block only if that file exists, so a checkout that has not been built still works (without the block).
- `@wordpress/scripts` drops `src/index.js` (the admin screens) as soon as it finds any `block.json`. `webpack.config.js` therefore names `index` as an entry itself.
- `@wordpress/blocks` and `@wordpress/block-editor` are not in `package.json`. WordPress supplies them in the editor (the build lists them as script dependencies), and the versions that match the pinned `@wordpress/components` do not exist as a set. Their two imports carry an `eslint-disable import/no-unresolved` comment, and the tests replace them with small stand-ins.
- `Plugin` gives the shortcode and the block the same `FormRenderer`, because the renderer numbers the forms on a page (`whatcleads-form-1`, `-2`, ...) to keep their ids unique.

**Revisit when.** Editors ask to see the real form in the editor.

## 2026-12-18: retry unsent submissions with our own table and WP-Cron, not Action Scheduler

**Decision.** A form submission that cannot be sent to WhatConverts right now (rate limit, server error, timeout, no connection) is stored in the plugin's own table and retried by WP-Cron events. Action Scheduler is not bundled or used. This replaces the earlier plan to bundle Action Scheduler 3.8.2.

**Why.**

1. **Version limit.** The plugin must work on WordPress 6.4. The newest Action Scheduler (4.2.0, released 2026-09-16) lists WordPress 6.9 as its minimum on its WordPress.org page, and its changelog says the minimum became 6.8 in 4.0.0. 3.8.2 is the last release that fits, and it is old: automatic purging of failed actions arrived in 4.0.0, so on 3.8.2 a failed job and its arguments are never removed on their own.
2. **A newer copy may win.** If another plugin on the site (WooCommerce, for example) bundles a newer Action Scheduler, the newest registered copy is the one that runs, so our code would run on a version we have not tested. (From knowledge of how Action Scheduler registers versions; not tested.)
3. **Data left behind.** Action Scheduler creates shared tables that this plugin must never drop. Uninstall would leave them in the database. With our own table, uninstall removes everything.
4. **Personal data.** Action Scheduler keeps a job's arguments and logs in shared tables. Names and emails must not go there.
5. **Third-party code.** One less bundled library to keep up to date and to review for the WordPress.org directory.

**What this costs.**

- WP-Cron only runs when the site gets a visit (or a real server cron calls `wp-cron.php`). A quiet site retries late. Action Scheduler starts its runner from WP-Cron too, so this is not a difference.
- WordPress removes a cron event before it runs it. If PHP dies partway through a retry, nothing is left to retry that row. A daily sweep (`Queue::sweep()`) finds pending rows with no scheduled event and schedules them again.
- Deactivating removes every cron event, the per-row retry events too (`register_deactivation_hook`). The rows stay. When the plugin is activated again, `Queue::schedule_sweep()` finds no daily sweep, schedules it and also schedules a one-off resume sweep 30 seconds later (`Queue::sweep( true )`). That sweep ignores the usual ten-minute grace and gives every pending row without an event a new one 30 seconds out. Found by hand on 2026-12-18: before this, a waiting submission stayed in the table for at least an hour after reactivation, because the only thing that rescued it was the daily sweep, which first ran an hour after activation and skipped rows touched in the last ten minutes.
- If PHP dies after WhatConverts accepted a lead but before the row is deleted, the retry sends the lead twice. WhatConverts marks duplicate leads. This is rare and accepted.
- No admin screen for retries. Counts come from the table (`Store::counts()`).

**Where it lives.** `includes/Submissions/Store.php` (table) and `includes/Submissions/Queue.php` (retry timing and cron).

**Revisit when.** The minimum WordPress version is raised to the oldest one the current Action Scheduler supports, or the plugin needs to handle volumes that WP-Cron cannot.

**Sources.** Action Scheduler on WordPress.org (<https://wordpress.org/plugins/action-scheduler/>), page copy dated 2026-12-15.

## 2026-12-18: open Settings after activation, and a Settings link under the top-level menu

**Decision.**

1. Activating the plugin sends the admin to the Settings screen, but only when no API token and secret are saved. Switching the plugin back on after a temporary deactivation (which keeps them) does not redirect. Neither does bulk activation, network activation, or a background request.
2. The top-level WhatConverts menu has two links: Leads and Settings. The Settings link is a plain link to the page that stays under Settings > WhatConverts. It is not a second copy of the page.

**How.**

- `register_activation_hook` can't redirect itself, so it only leaves a one-minute transient (`whatcleads_activated`). `ActivationRedirect::maybe_redirect()` on `admin_init` uses it up. Uninstall removes it too; the uninstall drift test now also looks for `*TRANSIENT` constants.
- The Settings link uses the page's wp-admin address as its menu slug (`options-general.php?page=whatconvertsleads-settings`). WordPress prints such a slug as a link. A "Leads" link with the top-level slug replaces the automatic first entry, which would otherwise repeat the name "WhatConverts".

**What this costs.**

- When the admin opens Settings from the new link, WordPress highlights Settings > WhatConverts, not the top-level item, because the page itself lives under Settings. Filtering `parent_file` and `submenu_file` could change that. It was left out to keep the change small.
- "First activation" means "activated while nothing is connected". Activating again after Disconnect redirects again.

**Revisit when.** The Settings screen moves under the top-level menu for good (then the link becomes the page, and the Settings menu entry can go).

## 2026-12-18: brand styling of the Leads and Settings screens (tried, parked)

**Status.** Built and checked, then put on hold the same day: the owner did not like the look. The screens are back to plain WordPress styling. The branded `src/style.scss` and `tests/Unit/BrandStyleTest.php` are kept outside the plugin, in `parked-brand-styling/`, so they can be brought back. The notes below describe that parked version.

**Decision.** The two screens use the WhatConverts brand colors and nothing else from the brand: blue `#2263de` (Mariner), navy `#2a2f4b` (Martinique) and light blue `#baecf9` (Charlotte), taken from <https://brandfetch.com/whatconverts.com> on 2026-12-18. No logo, no custom font.

**How.** Only `src/style.scss` changed, so no component or test in the React app did.

- The accent color: WordPress components read `--wp-admin-theme-color` (and its two darker shades) for primary buttons, links, focus rings and toggles. The plugin sets them on its own container, `#whatcleads-app`. Nothing outside the container changes, and the admin color scheme the person chose still applies everywhere else.
- The screen title is a navy band with a light blue edge. The Settings card has a blue top border. The Leads table heading row is navy text on light blue.
- `tests/Unit/BrandStyleTest.php` reads the color variables and checks the pairings against WCAG 4.5:1 (white on blue and navy, blue on white and on the admin page color, navy on light blue). It also fails if light blue (1.3:1 on white) is used as a text, border or outline color, or if a rule outside `#whatcleads-app` and the two screen classes restyles the admin.

**Why no logo.** The brand page is a third-party aggregator and its files could not be downloaded here. More important, a WhatConverts logo inside a plugin by another author suggests WhatConverts made or endorses it, and WordPress.org reviewers can ask about that. The plugin's name and slug already begin with the WhatConverts name (see the trademark note in the readme work). Add the logo only with WhatConverts's permission.

**What this costs.** Inside the two screens the person's admin color scheme no longer sets the accent color. The brand blue passes contrast on white, so it is readable, but it is a choice made for the person.

**Revisit when.** WhatConverts supplies approved brand assets, or the plugin is submitted under their name.

## 2026-12-18: the Settings API is used for registration and sanitizing, not for the form

**Decision.** The scope says to use the Settings API. The plugin does, in these ways: `register_setting()` registers the one option (`whatcleads_settings`) in a settings group, with a sanitize callback, a default, and `show_in_rest` off. WordPress runs that callback on every `update_option()`, so the callback runs on each save, whichever way the save arrives. Saving through `options.php` with the plugin's settings group would also work and is covered by tests.

The plugin does not draw the classic form (`settings_fields()`, `add_settings_section()`, `add_settings_field()`). The settings screen is a React form that saves over a REST route (`POST /whatconvertsleads/v1/settings`). That follows the earlier decision to drive the options screens with React.

**Why.** The screen never holds the real secret, shows a masked placeholder, keeps the saved secret when the field is left blank, marks the field the server rejected, and offers Save, Test connection and Disconnect on one page. A classic form posting to `options.php` could be built to do some of this, but it would need extra code for each part (keeping a blank secret, field-level errors, the test button) and would reload the page on each action.

**What this costs.** A reviewer who reads "use the Settings API" as "use the classic settings form" may ask. The answer is above. There is no form for browsers without JavaScript; the screen shows a notice that it needs JavaScript.

**Revisit when.** A reviewer asks for the classic form, or the screen needs to work without JavaScript. The cheapest step then is a `<noscript>` form posting to `options.php`.

## 2026-12-18: hooks for other developers

**Decision.** The scope asks for at least one filter and one action, documented in the README, so that other developers can change the lead payload or react to a sent lead. The plugin now has:

- a filter, `whatcleads_lead_payload`, that changes the lead before it is sent;
- an action, `whatcleads_lead_created( $lead_id, $fields, $is_demo_mode )`, that fires after a lead is accepted. It already existed, but carried nothing about the lead and was used only to clear the Leads cache. The cache listener ignores the extra arguments;
- the other six hooks it already had, now all documented in `readme.txt` under "Developer hooks": `whatcleads_api_base_url`, `whatcleads_leads_cache_ttl`, `whatcleads_retry_delays`, `whatcleads_submission_rate_limit`, `whatcleads_client_ip`, `whatcleads_submission_error`, `whatcleads_disconnected`.

**Where.** Both new things are in `Client::create_lead()`, the one place every lead goes through, whether it is a first try, a retry, or demo mode.

**Choices.**

- The filter gets the whole payload, defaults included, so a developer can change `lead_type` or `send_notification` if they really want to. The plugin's own default stays `send_notification => false`.
- The payload is filtered at the moment of sending and the filtered copy is not stored. A queued submission therefore keeps the payload as the form produced it, and a filter is applied again on each retry.
- A filter that returns something other than an array, or throws, is ignored. A listener on the action that throws is caught and ignored. Reason: by the time the action fires the lead already exists. An exception there would leave the queue row in place and the retry would send the same lead twice.
- The action carries personal data (what the visitor typed). The readme says so, and that the person who adds the code is responsible for it. `whatcleads_submission_error` carries only an error code.

**How it is kept true.** `tests/Unit/ReadmeTest.php` reads every `apply_filters()` and `do_action()` in `includes/` and fails if one is missing from the readme, or if the readme names one the plugin does not run. It also checks the documented arguments against the code, that the example code parses, and that the example only uses real hooks.

**Revisit when.** Someone needs to react to a lead that failed for good (not only the visitor-facing `whatcleads_submission_error`), or needs the queue row's ID.

## Checked against the WhatConverts API documentation (2026-12-18)

The brief gave the API summary and said the documentation is the source of truth. The pages were read again and compared with the code.

- **Dates.** The leads call now sends `start_date` and `end_date` as full UTC times (`T00:00:00Z` and `T23:59:59Z`). The documentation accepts a date or a date and time but does not say whether an `end_date` date alone includes that day. Times leave no doubt, and the longest range the screen allows is still under 400 days.
- **Name and message.** Sent as `additional_fields[Name]` and `additional_fields[Message]`. The documentation also lists `message` and `sender_name` for creating a lead, but the documentation marks them as for text message and email leads only (confirmed on the pasted Create New Lead page). It is written in the readme, and the `whatcleads_lead_payload` filter can change it.
- **Phone.** `phone_number` in E.164. The documentation does not say which format it expects; its examples use E.164.
- **Timeout on create.** A timeout is retried like any temporary failure, as the brief asks. A timeout can happen after the lead was created, so a retry can rarely create it twice. The documentation does not describe a way to make a create request safe to repeat. Written in the readme.
- **Page size.** The API allows 2,500 a page. The screen asks for 25 and allows at most 100.
- **Not done.** Nothing was run against the real API; see the to-do item for a real key.
- **Type and status words.** The documentation's table says `web_form` and `repeat`, but its example response shows `Phone Call` and `Repeat`. The Leads screen shows either: snake case becomes words (`web_form` becomes "Web form"), words are left alone. Source is shown as sent.
- **Pasted responses.** Both example responses (Get All Leads and Create New Lead) are now used in tests: the list example through `LeadsService`, the create example through `Client::create_lead`. The create page's table lists only `lead_id`, its example shows a whole lead; either works.

## Rejected credentials keep the submission (2026-12-18)

**Decision.** When WhatConverts answers 401 to a form submission, the submission is saved and retried like a temporary failure, and the visitor sees the normal thank-you message. When the admin saves working credentials, every submission held for them (waiting or already given up) gets a fresh set of retries, the first one 30 seconds later.

**Why.** "Submissions are never lost" was true for timeouts, 429 and 5xx, but a key that expired or was revoked lost every submission until someone noticed. Unlike a refused request, a 401 is fixed by the admin, and the same retry would then succeed.

**How.** `Queue::can_wait()` is the one place that decides what a saved submission waits for: temporary failures (`Client::is_retryable()`) and `whatcleads_auth_failed`. `Client::is_retryable()` itself is unchanged, so a 401 still reads as "bad credentials, not temporary" on the Leads and Settings screens. `Queue::retry_after_credentials_saved()` runs when the settings option changes and does nothing in demo mode or when the credentials were removed. `Store::with_last_error()` finds the held rows.

**Costs.** The visitor is thanked while the real problem is the admin's key, as with any outage. `whatcleads_submission_error` no longer fires for a 401 (it fires only when the visitor is told the message failed). There is still no admin screen for waiting or failed submissions, so the admin learns of a bad key from the Leads and Settings screens, not from a notice about the waiting submissions.

**Revisit when.** An admin notice for held submissions is added, or the retry ladder is changed.