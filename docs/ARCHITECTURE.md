# PeopleDisplay — Architecture

PeopleDisplay is a classic multi-page PHP application with vanilla JavaScript, built
for shared hosting: every request is a plain PHP file, state lives in MySQL/MariaDB
and the PHP session, and background work runs from cron scripts. There is no build
step, framework or package manager on the server; `tcpdf/` is vendored.

## Request flow

```
Browser / PWA / kiosk screen
   │
   ├─ page  (index.php, overzicht.php, inuitbord.php, admin/*.php …)
   │     includes/session_boot.php  → pd_session_start(): the one way to start the session (2.18.5)
   │     includes/db.php            → $db (PDO), session, environment, remember-me login
   │     includes/license_check.php → licence + tier limits (requireLicense / requireFeature)
   │     admin/auth_helper.php      → role checks for admin pages (the ONLY requireAdmin(); 2.23.1)
   │     includes/migrations.php    → schema upgrades (admin/superadmin page loads only)
   │
   └─ fetch() from app.js / overzicht.js / …  →  admin/api/*.php  or  api/*.php  → JSON
```

- `includes/db.php` reads credentials from `admin/db_config.php` (written by the installer,
  never in git) and exposes one PDO connection as `$db`.
- Roles (`users.role`): `user`, `employee_manager`, `user_manager`, `admin`, `superadmin`.
  SuperAdmin can restrict what an admin may do per feature.
- Per-user screen features are flags in the JSON column `users.features`
  (e.g. `inuitBord`, `sorteerFunctie`, `sorteerStandaard`, `zoomFunctie`, `zoomStandaard`),
  managed in `admin/users_manage.php` / `admin/features_manage.php`.

## Sessions and sign-in (2.18.4 / 2.18.5)

- **One way to start the session:** `pd_session_start()` in `includes/session_boot.php`. Every page and API
  calls it instead of `session_start()` (`includes/db.php` too). Cookie: Secure over HTTPS (also behind a
  proxy via `X-Forwarded-Proto`), HttpOnly, SameSite=Lax, path `/`, **never a Domain attribute**. With the
  cookies `remember_selector` + `remember_token` the cookie lasts 30 days and `gc_maxlifetime` is raised to match.
  A cookie with and one without a Domain attribute are two cookies for the browser and PHP reads the oldest
  (2.18.3: blank employee card although `index.php` worked).
- **Remember-me login** (`pd_try_remember_me_login()` in `includes/auth.php`) runs inside `includes/db.php`.
  A script that checks `$_SESSION['user_id']` *before* loading `db.php` never logs in again and answers 401:
  always `pd_session_start()`, then `require db.php`, then the login check (`tests/foundation.test.mjs` checks
  the scripts the app calls). `db.php` refreshes the 30-day cookie after the login (host-only) and removes
  an old Domain cookie once per device (marker cookie `pd_sc`).
- **Start-up of `app.js`** (2.18.2 – 2.18.5): `pdInit()` retries, `pdFetch()` gives every request a time limit,
  a watchdog checks the list after 8 and 20 s, `pdReloadOnce()` reloads at most once per minute, and an invalid
  session ("Not logged in", 401) causes one reload. The **diagnostic log** (`pdLog`, localStorage `pd_diag_log`,
  80 lines) opens with five quick taps on the footer text "Laatst ververst om …".

## Main screens

| File | Purpose |
|---|---|
| `login.php`, `logout.php` | sign-in (with remember-me tokens) |
| `kiosk_login.php` | automatic sign-in for kiosk screens via a kiosk token |
| `frontpage.php` | start screen with navigation buttons |
| `index.php` + `app.js`, `style.css` | the card check-in screen (IN/OUT, sub-status, location pin, filters, sort, zoom, BHV) |
| `inuitbord.php` | IN/UIT board display mode (two columns, auto-refresh) |
| `infoscherm.php` | Infoscreen: own messages, news slides, weather, clock and a headline ticker; `?embed=1` inside the idle overlay of `index.php`, combined mode shows Google Slides in the main area |
| `admin/media_manage.php` | Media (2.12.0): every uploaded file, where it is used, storage per location, removing unused files (scope per user) |
| `scherm.php` | pairing page for a screen without an account (2.11.0): shows a code, polls `api/screen_pair.php`, goes to `infoscherm.php` once paired |
| `infoscherm_berichten.php` | infoscreen messages for editors (users with the feature `infoscreenEditor`): only for their own locations; admins with *Infoscherm beheren* may use all |
| `overzicht.php` + `overzicht.js` | presence overview |
| `scan.php` | badge/QR scan check-in |
| `visitor_register.php`, `visitor_checkin.php`, `visitor_checkout.php` | visitor registration |
| `bhv-print/` | printable BHV (emergency response) overview |
| `user/profile.php` | own profile, photo, password |
| `admin/dashboard.php` | admin home: tiles, update banner, migrations |
| `admin/*_manage.php` | employees, users, locations, departments, visitors, kiosk tokens, badges (`badges_generate.php`), features, config, infoscreen (`infoscreen_manage.php`: messages, news feeds, weather, display settings, screen mode per user) |
| `admin/cron_manage.php` | "Automatische taken": cron commands, web links with the installation key, new key, switch off the old shared key |
| `admin/backup.php`, `restore.php` | backups; full restore to a new domain/host |
| `activate_license.php`, `admin/license_management.php` | licence and continuity-key activation |
| `install.php` (+ `install.sql`) | 8-step installer in the root |
| `install/` | 6-step installer wizard (uses `install/sql/install.sql`, a copy of `install.sql`) |

PWA: `manifest.json`, `service-worker.js` (never caches PHP, `app.js` or `style.css`),
`pwa-init.js`, `pwa-installer.js`, `ios-install-prompt-fixed.js`, `offline.html`.
`api/app-version.php` lets open screens notice a new version and reload.

## API endpoints

All return JSON and check the session/role themselves.

### `admin/api/` — admin and management

| Endpoint | Purpose |
|---|---|
| `employees_api.php` | employee list and status changes (server-side checkout to `home_locatie`) |
| `import_employees_csv.php`, `export_employees_csv.php` | CSV import/export |
| `bulk_actions_api.php` | bulk status/field changes (2.23.1: right `manage_bulk_actions`, POST from the same site) |
| `force_logout_user.php`, `get_online_users.php` | online users and forced logout (2.23.0: POST from the same site, right `manage_users`, not above your own role; the IP address is `REMOTE_ADDR` only) |
| `features.php`, `features_update.php`, `user_features.php`, `get-user-features.php` | per-user feature flags |
| `afdelingen_api.php` | departments |
| `get_locations_ordered.php` | locations and their order |
| `kiosk_token_actions.php` | kiosk tokens |
| `inuitbord-api.php` | data for the IN/UIT board |
| `get-config.php` | configuration for screens |
| `change_password.php`, `update_profile.php` | own profile (photos: `user/profile.php`) |
| `changelog.php`, `dismiss_update.php` | update banner and changelog |
| `proxy.php` | server-side proxy for external requests |
| `infoscreen_web_preview.php` | infoscreen website source: fetch a page once and return the feeds it links to and the news lists it recognises (admins with `manage_infoscreen`, CSRF) |

### `api/` — screens, kiosk, visitors

| Endpoint | Purpose |
|---|---|
| `app-version.php` | current version for auto-reload |
| `heartbeat.php`, `check_session.php`, `check_session_status.php` | session liveness (2.23.0: a logged-out session is never made active again by the heartbeat). Audit log: every change goes through `pd_audit()` in `includes/audit_helper.php`; entities are `employee_id`, `USER_<id>`, `LOCATION_<id>`, `DEPARTMENT_<id>`; status changes are kept 90 days, the rest 2 years |
| `get_all_employees.php`, `get_employee.php`, `get_employees_by_location.php` | employee data for screens |
| `get_all_locations.php`, `get_sorted_filters.php` | filters |
| `update_employee_status.php`, `check_location_by_ip.php` | WiFi auto check-in (2.22.0): the server reads the IP address (`REMOTE_ADDR`, never from the request), matches it with `locations` (IPv4/IPv6, CIDR, range; `includes/wifi_helper.php`), and returns where the employee may check in. Both need a login; checking in needs a location match, checking out works like the normal OUT button |
| `update_sub_status_until.php`, `get_button_config_until.php` | sub-status with end date |
| `process_scan.php` | badge scans |
| `generate_badges.php` | badge PDF (POST, same origin, `manage_badges`; thin endpoint on top of `includes/badge_pdf.php`) |
| `get_user_presentation.php` | presentation mode settings (Slides ID, idle seconds, `screen_mode`) |
| `infoscreen_data.php` | everything the infoscreen shows, filtered for the screen account's locations; fetches due sources after the response. `?as=<user id>` (2.8.0): preview of another screen account, only with the admin feature `manage_infoscreen`; `?loc=<name>` (2.9.0): preview of one location, for managers and for users with an infoscreen right for that location. Without a session it accepts a paired device cookie (2.11.0); `?dev=<id>`: preview of a paired device, with the right Schermen within the own locations |
| `screen_pair.php` | pairing status (`pending`, `active`, `expired`, `none`) of this browser's own device cookie only; no input (2.11.0) |
| `infoscreen_push.php` | Berichten-API: other systems post, update, list or delete messages with a connection key (Bearer / X-Api-Key), no session |
| `infoscreen_teams.php` | Teams outgoing webhook (`?k=<id>`): HMAC-signed channel messages become infoscreen messages; replies in the channel |
| `get_todays_visitors.php`, `get_visitors_inside.php`, `visitor_checkin.php`, `visitor_checkout.php` | visitors |

Root endpoints: `email-proxy.php` (BHV overview e-mail), `cron_endpoint.php` (external cron).

## Background jobs (`cron/`)

| Script | Job |
|---|---|
| `daily_reset_cron.php` | daily status reset |
| `cron_auto_checkout.php` | automatic checkout |
| `cron_reset_expired_sub_status.php` | clear expired sub-statuses |
| `cron_auto_delete.php` | delete old data |
| `cleanup_tokens_cron.php` | remove expired tokens |
| `cron_infoscreen.php` | fetch infoscreen news feeds and weather (every 15 min; also `cron_endpoint.php?action=infoscreen_refresh`) |

Run from the hosting panel (CLI) or via `cron_endpoint.php?action=…&key=…` / `cron/<script>.php?key=…` from cron-job.org.
Since 2.6.0 the key is per installation (`includes/cron_key.php`, stored in `data/cron_key.php`, shown
in `admin/cron_manage.php`). Every web entry calls `pd_cron_require_key()`. The old shared key from
2.5 and earlier keeps working for 30 days on installations that existed before the update; each such
call is recorded in `data/cron_legacy_used.json` and the dashboard warns. CLI calls need no key.

## Database

41 tables, defined in `install.sql` (the single schema file). Core ones:

| Table | Holds |
|---|---|
| `config` | one row (`id = 1`) with site settings, licence data and continuity flags |
| `users`, `user_groups`, `user_sessions`, `remember_tokens` | accounts, groups, sessions |
| `employees` | employees; `locatie`/`afdeling` are plain text; `home_locatie` = permanent location |
| `locations`, `afdelingen` | locations and departments |
| `visitors` | visitor registrations |
| `kiosk_tokens` | kiosk sign-in tokens |
| `employee_audit`, `feature_audit` | audit logs (migrations log here too) |
| `license_tiers`, `license_log` | licence tiers and licence events |
| `button_config`, `user_button_names`, `filters`, `user_filters`, `user_locations`, `user_afdelingen` | screen configuration per user |
| `infoscreen_messages`, `infoscreen_sources`, `infoscreen_items`, `infoscreen_events`, `infoscreen_settings`, `infoscreen_api_keys` | infoscreen: messages, news feeds, weather places and iCal agendas (with cached items and expanded appointments), settings, connections (API keys, Teams webhooks); `users.screen_mode` picks Slides / infoscreen / combined |

Schema changes: `includes/migrations.php` upgrades existing installs (idempotent,
runs on admin page load) and `install.sql` gets the same change for new installs —
`npm test` and `tests/db_smoke.php` check they agree.

## Licensing

`includes/license.php`: six tiers (Starter free; Professional, Business, Enterprise,
Corporate, Unlimited), limits per tier (`canAddUser/Employee/Location/Department`),
features per tier (`hasFeature`), domain-locked activation against peopledisplay.nl and
continuity keys (Unlimited/Corporate) that permanently lift the domain lock.

## Updates and releases

- `includes/update_check.php` reads `https://admin.peopledisplay.nl/updates/version.json`
  (cached 12 h) and shows the banner on the admin dashboard. Installing is done by uploading
  the update ZIP yourself (the old `admin/update_install.php` self-installer was removed in 2.24.2).
- `build_update.php` (on admin.peopledisplay.nl, not in this repo) zips the golden master
  in `admin.peopledisplay.nl/install/`, writes `version.json`, `includes/version.php` and
  `CHANGELOG.md`, and builds the delta ZIP from `update_files.txt`.
- From this repo: `npm run deploy -- --target=golden` fills the golden master and
  `update_files.txt`. See `CLAUDE.md` → Release flow.
- New customers download from GitHub: pushing a tag `vX.Y.Z` runs `.github/workflows/release.yml`,
  which builds `peopledisplay-starter.zip` (same content as build_update.php's installation ZIP)
  and publishes it as a GitHub release; `website/download.php` on peopledisplay.nl points to the
  latest release.

## Developer tooling (never on a server)

| Path | Purpose |
|---|---|
| `package.json` | npm scripts: `test`, `lint`, `changelog`, `sync-sql`, `deploy` |
| `scripts/lib/files.mjs` | which files go to which server (site / golden profile) |
| `scripts/deploy.mjs` | FTP upload of changed files |
| `scripts/changelog.mjs` | CHANGELOG.md from version.json |
| `scripts/build-release.mjs` | installation ZIP + release notes into `dist/` |
| `.github/workflows/release.yml` | GitHub release on every version tag |
| `website/download.php` | download page on peopledisplay.nl (not part of the app) |
| `docs/tools/` | manual screenshots (demo seed + Playwright) and PDF/Word build — see `docs/README.md` |
| `scripts/sync-sql.mjs`, `scripts/lint.mjs` | schema copy, PHP syntax check |
| `tests/foundation.test.mjs` | project checks (`npm test`) |
| `tests/db_smoke.php` | optional database check against a throw-away MariaDB |
| `tools/` | user-manual generator (docx) |

## Infoscreen (2.4.0)

`includes/infoscreen.php` holds everything: the schema (`pd_infoscreen_ensure_schema()`, also
called by the infoscreen pages so a screen works before an admin visits the dashboard), the
fetchers and parsers, and `pd_infoscreen_screen_data()` for the screen.

- **Sources.** RSS 2.0, RSS 1.0/RDF and Atom (images from enclosures, Media RSS, or the first
  `<img>` in the text); weather from MET Norway (default since 2.17.0: Locationforecast 2.0
  compact, free incl. commercial use under CC BY 4.0, identifying User-Agent with a contact
  address, fetched at most every 3 hours; 36 hourly steps are stored and
  `pd_infoscreen_weather_now()` picks the current hour for the screen), Buienradar (nearest
  station with a temperature, 5-day forecast, weather report) or Open-Meteo. Buienradar and
  Open-Meteo are free for non-commercial use only. The screen always shows the source. News
  images are hot-linked, never copied.
- **Fetching.** At most every 15 minutes per source (MET Norway: 3 hours), one run at a time (MySQL `GET_LOCK`), from
  `cron/cron_infoscreen.php`, `cron_endpoint.php?action=infoscreen_refresh`, or after a screen
  request (`fastcgi_finish_request()`, otherwise briefly before the answer). Outgoing requests
  only go to public addresses (no loopback/private/link-local, also after redirects), with a
  timeout and a 3 MB cap.
- **Screen.** `infoscherm.php` polls `api/infoscreen_data.php` every 5 minutes, keeps the last
  answer in `localStorage` for outages, reloads itself after a version change or after 24 hours,
  and reports touches to the parent page (`postMessage`) when shown in the idle overlay.
- **BHV and birthdays (2.8.0).** `pd_infoscreen_bhv_present()` counts `employees` with `bhv = 'Ja'`,
  `status = 'IN'` and no `sub_status` (the extra buttons also set IN) at the screen's locations
  (`locatie`); with the block on, the screen polls every 2 minutes. `employees.verjaardag` is
  `CHAR(5)` "MM-DD" (no year; filling it in is the opt-in), helpers in `includes/birthday.php`;
  `pd_infoscreen_birthdays()` matches today in Europe/Amsterdam (29-02 on 28-02 in other years)
  against the home location (`COALESCE(home_locatie, locatie)`). Settings `bhv_card`, `bhv_names`,
  `birthday_slide` (all in `infoscreen_settings`), off by default.
  Per screen (2.8.1): `users.features.infoscreenParts` = `{"birthdays": "on"|"off", "bhv": "on"|"off"}`
  (missing = the global setting), set on the Schermen tab; `users_manage.php` keeps the key when it
  rebuilds `features`.
- **Huisstijl (2.9.0).** `includes/infoscreen_branding.php`, table `infoscreen_branding` (one row per
  location, `location_name` '' = organisation; created by `pd_infoscreen_ensure_schema()`, which also
  moves the old `infoscreen_settings.title` into the organisation row). Empty fields of a location
  follow the organisation; colours go as one group (`use_colors`). A screen with one location uses
  that location, with more locations the organisation, unless `users.features.infoscreenBrand` says
  otherwise ('' = organisation, or a location; set on the Schermen tab). `pd_branding_resolve()` sends
  colours, the derived text colours (WCAG contrast, white or #10213a) and a system font stack;
  nothing is loaded from the internet. Logos: PNG/JPG/GIF/WEBP only (no SVG: it could carry script).
  Message colours `huisstijl` and `accent` follow the screen's huisstijl.
- **Infoscreen rights (2.10.0).** `includes/infoscreen_rights.php`. Per user (any role) in `users.features`:
  `infoscreenRights` (messages, news, weather, agenda, branding, screens, display, connections),
  `infoscreenAllLocations`, `infoscreenLocations`. `display` and `connections` only count with all
  locations. Users without `infoscreenRights` (before 2.10.0) are derived from the old settings
  (admin right `manage_infoscreen` = everything; `infoscreenEditor`/`infoscreenBranding` for their
  locations) until they are saved again. `pd_infoscreen_scope()` drives `admin/infoscreen_manage.php`
  for every user: tabs per right, lists filtered to what can reach the user's screens, items editable
  only when all their locations are within the user's locations, screen accounts only when their
  locations are (accounts without locations = all, only for all-location users). The admin right
  `manage_infoscreen` is gone from the Rechten tab; `infoscherm_berichten.php` redirects.
  `pd_infoscreen_screen_accounts()` / `pd_infoscreen_screens_showing()` give the 📺 counts.
- **Screens as devices (2.11.0).** `includes/infoscreen_devices.php`, table `infoscreen_devices`. A tv opens
  `scherm.php`: `pd_dev_start()` creates a pending row with a random token (cookie `pd_screen`, httponly,
  5 years; only its SHA-256 is stored) and a 6-character code (no 0/O/1/I, valid 15 minutes, at most 20
  pending codes per IP per hour). On the Schermen tab a user with the right `screens` enters the code
  (`pd_dev_pair()`), a name and locations within their own scope. `api/infoscreen_data.php` then serves
  the device (`pd_dev_active()`, `pd_dev_screen_args()`: `locations` NULL = all, `brand` NULL = automatic,
  `parts` like `infoscreenParts`) and records `last_seen_at` (online = seen in the last 12 minutes).
  Unpairing deletes the row; the screen gets a 401, goes to `scherm.php` and shows a new code.
  Devices count in the 📺 numbers (`pd_infoscreen_screen_accounts()`, key `dev<id>`).
- **Media (2.12.0).** `includes/media.php`, tables `media` (one row per file: kind, bytes, locations at upload,
  uploader) and `media_quotas` (MB per location, `*` = default, '' = organisation; default 1024). Files stay in
  `uploads/infoscreen`, `uploads/profiles` and `images/emp_*`; `pd_media_sync()` registers files that are not in
  the table yet. Whether a file is used is always computed live (`pd_media_usage()`: messages, logos, news items
  with a local picture, users.profile_photo, employees.foto_url — also full URLs of an old domain), so nothing
  that is shown can be offered for removal. A file counts for the locations where it is used, otherwise those it
  was uploaded for. `pd_media_check_quota()` runs before every infoscreen upload (form, Berichten-API, logo);
  `pd_media_shrink()` scales images down with GD (1920 px, logos 1200, photos 500). `pd_media_forget()` deletes a
  replaced photo or logo when nothing else uses it. Removing from the Media page is only for unused files older
  than 10 minutes, within the user's scope (`pd_media_scope()`), after a confirmation.
- **Posters, video and schedule (2.13.0).** `infoscreen_messages.kind` (message, poster, video), `video_url`
  (YouTube/Vimeo link or `uploads/media/…`), `days` ('1,2,3,4,5', NULL = every day), `time_from`/`time_to`.
  `pd_infoscreen_video()` only accepts YouTube, Vimeo and uploaded files and builds muted autoplay embeds
  (youtube-nocookie, Vimeo dnt). Uploaded videos (MP4/WEBM, max 50 MB) go to `uploads/media/` with its own
  `.htaccess` (the uploads/.htaccess only allows images), count for the media quota and are left out of
  `admin/backup.php`. The screen checks the schedule itself (`onNow()` in infoscherm.php) so a message appears
  and disappears on time between fetches; `pd_infoscreen_schedule_now()` gives the status in the list.
  `infoscherm.php?preview=1&msg=<id>` (API `?msg=`) shows one message, also outside its period and schedule,
  for users with the right Berichten for its locations.
- **Playlists, parts, QR, opening hours (2.14.0).** `infoscreen_playlists` + `infoscreen_playlist_items` (ordered);
  a screen uses one through `infoscreen_devices.playlist_id` or `users.features.infoscreenPlaylist` and then gets the
  playlist's messages in their own order instead of the messages of its locations (`pd_infoscreen_screen_data()`
  `$playlistId`). `PD_IS_SCREEN_PARTS` now also has news, weather, agenda and ticker per screen. `qr_url`/`qr_label`
  on a message: `pd_infoscreen_qr_image()` makes the QR code with TCPDF as an SVG data URI (no outside service).
  `infoscreen_hours` (per location, '' = organisation, JSON weekday => "08:00-17:30"); `pd_infoscreen_screen_hours()`
  merges a screen's locations (open when one is open, a location without hours = always), the screen checks it every
  minute and shows `#rest` (clock that moves a little, logo) outside the hours; not in the kiosk overlay or previews.
- **Only infoscreen per user (2.19.0).** `users.features.onlyInfoscreen`, only for the role `user`
  (checkbox on the 📺 Infoscherm tab of `admin/users_manage.php`). `pd_user_only_infoscreen()` and
  `pd_block_if_only_infoscreen($db, $json)` in `includes/edition.php`: the check-in pages (`index.php`,
  `overzicht.php`, `scan.php`, `inuitbord.php`) redirect, the employee APIs (`admin/api/employees_api.php`,
  `inuitbord-api.php`, `api/get_all_employees.php`, `get_employee.php`,
  `update_employee_status.php`, `update_sub_status_until.php`) answer 403, `frontpage.php` hides the tiles and
  `pd_post_login_target()` skips `index.php`. The infoscreen rights stay separate. `api/get_employees_by_location.php`
  stays public on purpose (visitor registration). Do not confuse with the edition below (whole installation).
- **Edition (2.11.0).** `includes/edition.php`, `config.edition` = `full` (default, every existing install)
  or `infoscreen`. Chosen in `install.php` step 6, changed by a SuperAdmin in `config_manage.php`.
  `pd_infoscreen_only()` hides check-in, overview, employees, badges, bulk, visitors, departments,
  kiosk tokens, substatus and the extra buttons in `admin/dashboard.php` and `frontpage.php`;
  `index.php` and `pd_post_login_target()` never send anyone to the check-in screen; BHV and
  birthdays are off on every screen. Nothing is deleted, so switching back is safe.
- **Image placement (2.9.0).** `infoscreen_messages.image_layout` (left, right, top, full),
  `image_fit` (cover, contain) and `image_size` (30-70 %); a message without text always shows its
  image across the whole slide.
- **Preview per screen (2.8.0).** `infoscherm.php?preview=1&as=<id>` loads the data of that account
  (checked again in the API) and keeps its own `localStorage` cache key, so a preview never
  overwrites the cache of a real screen in the same browser.
- **Agenda (2.5.0).** `includes/infoscreen_ical.php` reads an .ics (Outlook published calendar, Google
  secret address), expands repeating appointments (RRULE subset, EXDATE, RECURRENCE-ID, Windows
  time zone names) and stores 60 days ahead in `infoscreen_events`; private appointments are skipped.
- **Connections (2.5.0).** `includes/infoscreen_api.php`: Berichten-API keys (only the SHA-256 is
  stored, shown once) and Teams outgoing webhooks (security token encrypted with the 2FA key file,
  HMAC-SHA256 checked in constant time). 120 requests per hour per connection; a connection only
  changes its own messages. `api/.htaccess` passes the Authorization header on FastCGI hosting.
- **Locations (2.6.0).** Messages, sources and connections have `locations` (JSON list of
  `locations.location_name`, NULL = all locations); the old single `location` column is kept but no
  longer used (backfilled on migration). `pd_infoscreen_locs_match()` filters in PHP for the screen
  account's `features.locations`. Renaming a location (`admin/locations_manage.php`) calls
  `pd_infoscreen_rename_location()`.
- **Editors (2.6.0).** `pd_infoscreen_editor_scope()` gives `all` for SuperAdmin and admins with
  `manage_infoscreen`, otherwise the user's `features.locations` when `features.infoscreenEditor` is
  set. An editor may only create, change, switch off or delete messages whose locations are all
  within that scope (`pd_infoscreen_scope_allows()`); messages for all locations are read-only.
- **Website sources (2.7.0).** `includes/infoscreen_web.php`: a news source with `provider = 'web'`
  (type stays `rss`) and its settings in `data_json` (`mode` auto / feed / list / css). Feed discovery
  (`<link rel=alternate>`, WordPress `/feed/`), list recognition (repeated siblings around links, `<article>`,
  menus/headers/footers/social rows skipped, scored on count, title length, images, dates, text), the chosen
  list stored as an XPath, and simple CSS selectors converted to XPath. Same SSRF-guarded HTTP fetch and item
  storage (`pd_infoscreen_store_items()`) as feeds. No JavaScript is run: script-built pages give no items.
  The demo/screenshot server loads `docs/tools/http-fixtures.php` so `*.voorbeeld.test` pages come from fixtures.
- **Tests.** `tests/infoscreen_test.php` (fixtures in `tests/fixtures/infoscreen/`), run by `npm test`.

## Badge generator

One badge design lives in two mirrored implementations, both defined in millimetres on a credit-card size (85.6 × 54 mm):

- `admin/badge_render.js` (`window.PDBadge`) — canvas renderer for the live preview and the 300 dpi PNG export (ZIP via JSZip).
- `includes/badge_pdf.php` — TCPDF renderer used by `api/generate_badges.php` (10 per A4 with crop marks, or 1 per page; optional back side, mirrored per row for duplex).

Any change to a measurement, colour or default must be made in both; `tests/foundation.test.mjs` checks the shared constants and `tests/badge_pdf_test.php` tests options, logo validation, photo loading (own disk with realpath check, public IPs only for remote photos, 4 s timeout, 6 MB) and page counts. Browser libraries (JSZip, qrcode-generator, JsBarcode) are local in `admin/vendor/` (see `LICENSES.txt`) — the page loads nothing from a CDN. Settings are kept in `localStorage` (`pd_badge_settings_v2`); nothing about badges is logged or written to the web folder (logos are not stored; temporary photos in `tmp/badge_photos` are cleaned after 24 hours).

## Visitors

The rules live in `includes/visitor_helper.php`, so the registration form, the mail links, the check-in screen, the management page and the cron jobs agree:

- **Status**: `AANGEMELD` → `BINNEN` → `VERTROKKEN` (or `GEANNULEERD`). For a multi-day visit `VERTROKKEN` means "left for today": the next day the visitor is expected again (`PD_VISITOR_CAN_CHECKIN_SQL` + `PD_VISITOR_TODAY_SQL`) until the end date. Check-in and check-out always write `checked_in_at` / `checked_out_at`; `tijd` stays the expected time.
- **Check-in via link** (`visitor_checkin.php`): only on a day of the visit, once (the `UPDATE` carries the allowed-from condition, so a double click sends no second mail). **Check-out via link** (`visitor_checkout.php`): a GET only asks for confirmation, the POST checks out (mail scanners open links).
- **Screen APIs** (`api/visitor_checkin.php`, `api/visitor_checkout.php`): same-site POST (`pd_require_post_same_origin()`), login, licence feature and edition (`pd_visitor_available()`), no database text in the answer. A screen check-in also notifies the contact person.
- **Registration form**: `pd_visitor_validate_registration()` (location and contact person must exist, dates, lengths), `pd_visitor_throttle()` (5 per e-mail address per 24 h, 200 per hour), honeypot field and minimum fill-in time, redirect after saving (no double registrations). `bezoek_datum` of a multi-day visit is its first day.
- **E-mails** (`includes/email_helper.php`): links built by `pd_visitor_base_url()`, contact person looked up on "Voornaam Achternaam", `config.visitor_notification_fallback_email` when that person has no address. Visitor mails are built by `pd_email_render()` (in `visitor_helper.php`): one HTML version with a real button and one plain-text version, sent as `multipart/alternative` (`sendEmail()` option `text`, PHPMailer `AltBody`); multi-day visits get a notice box. The organisation details for `privacy.php` and the mail signature come from `config.privacy_org_name/_address/_contact_email/_contact_phone` (`pd_visitor_org()`; columns in `install.sql` and `migrations.php`; filled in at Bezoeker Emails). `sendEmail()` makes the subject one line and MIME-encodes it; `email_log` keeps only recipient, subject and status (cleaned after 7 days).
- **Cron**: `cron_auto_checkout.php` checks out everyone still `BINNEN` (single-day visits up to today, every multi-day visit); `cron_auto_delete.php` deletes 7 days after the last day of the visit.
- Tests: `tests/visitor_test.php` (rules, validation) and the static checks in `tests/foundation.test.mjs`.

## Demo mode (2.24.8)

For the public demo only. On when `admin/db_config.php` of that server defines `PD_DEMO_MODE` as `true` (the file is never delivered, restored or deployed, so no customer installation can end up in demo mode). `includes/demo_mode.php` is loaded by `includes/db.php` right after the configuration and before the database connection.

- **Gate** (`pd_demo_gate()`): one rule list (`pd_demo_rules()`) of scripts blocked for every request, for POST only, for specific POST actions (`admin/infoscreen_manage.php`), plus every request that carries a picked file except the CSV import. Fetch/XHR and `api/` scripts get JSON (`{"success":false,"demo":true,"message":…}`), pages get a small 403 page. `tests/demo_test.php` and the tests in `tests/foundation.test.mjs` keep the list and the code in step.
- **Mail**: `sendEmail()` logs and returns `true` without sending. It is the only sender; a test fails when another file calls `mail()` or PHPMailer.
- **Privacy**: IP addresses in the audit log are masked (`pd_demo_ip()`); the online-users page and API are blocked.
- **Banner**: an output filter adds a small bar ("Demo · wordt elk uur hersteld · andere rol") to HTML pages, not to `scherm.php`.
- **Start page** (`demo_start.php`): choice page with four cards; `?rol=medewerker|infoscherm|redacteur|beheerder` logs in directly as a fixed account (same session steps as `kiosk_login.php`, no tokens). Accounts can be overridden with `$PD_DEMO_ACCOUNTS` in `admin/db_config.php`. The Beheerder card refuses a superadmin, the others refuse any admin. At most 20 starts per 10 minutes per IP.
- The demo is reset hourly by `reset_demo.php` (outside the repository); no data in the golden master is needed for this feature.

## Kiosk tokens, back-up and sub status hardening (2.24.2)

- A kiosk token (`kiosk_login.php`) is a login without password and 2FA, so it is as powerful as the account behind it.
  `admin/api/kiosk_token_actions.php` therefore needs `manage_kiosk_tokens` (+ licence feature `kiosk_mode`) and applies
  `pd_can_manage_role()` to every action: `create` checks the target account's role, `delete` / `toggle_status` / `update` go
  through `$pdTokenOwner()`, and `list` / `get_users` filter out tokens and users of a higher role. Never show or log a token value.
- `requireAdminFeature()` calls `pd_auth_deny(403, ...)`, so API scripts (path contains `/api/`) get JSON, pages get a redirect.
- Audit entities for non-record actions: `BACKUP`, `SUBSTATUS`, `REMEMBER_TOKENS` (labels in `admin/audit_log.php`).
- `admin/backup.php` streams the dump to a 0600 temp file (`writeSqlDump()`, unbuffered query) and removes ZIP and SQL in a shutdown function.
- `api/update_sub_status_until.php` accepts `Y-m-d H:i:s`, `Y-m-d H:i` or `Y-m-d`, 1 hour in the past to 2 years ahead; the cron reset logs with `by = null` (Systeem).
- `admin/update_install.php` is gone (on `includes/obsolete_files.php`, list version 2.24.2).

## Employee CSV export/import (2.24.1)

- Helpers (no database, tested by `tests/csv_test.php`): `includes/employee_csv.php`. Export: `admin/api/export_employees_csv.php`
  (semicolon, BOM, `PD_CSV_EXPORT_COLUMNS`). Import: `admin/api/import_employees_csv.php`.
- The import matches on `employee_id` first, then on a unique active `naam`. It only changes columns that are in the file
  (`PD_CSV_IMPORT_FIELDS`), an empty cell keeps the current value, `status` and `actief` are never touched, SQL column names come
  from constants (never from the file), the real run is one transaction, and `dry_run=1` shows the changes without saving.
- New employees respect the licence limit (`getTierLimits()`); the old import did not.
- `admin/users_manage.php` action `bulk_email_domain` replaces `@old` by `@new` for user accounts (dry run by default, role rank
  rule, audit log).

## Forgot password (2.24.0)

- Files: `forgot_password.php` (request), `password_reset.php` (new password) and `includes/password_reset.php` (all logic).
  Tables `password_resets` and `pd_trusted_hosts` are created on demand by `pd_reset_ensure_schema()`.
- The token is 32 random bytes; only its SHA-256 is stored. It is claimed with one atomic `UPDATE ... WHERE used_at IS NULL
  AND expires_at > NOW()`, valid 60 minutes, at most 3 per user and 10 per IP per hour, earlier links are invalidated.
- The link in the mail must never be built from an unverified `Host` header. `pd_reset_available()` only allows hosts in
  `pd_trusted_hosts` (learned from admin/superadmin logins in `requireAdmin()` and `pd_complete_login()`) or literal
  `localhost` / `127.0.0.1`. Do not use `pd_is_development()` for this (it also trusts `*.dev` and `*.local`).
- The answer is always the same for known, unknown, inactive and mail-less accounts. All sessions of the account end,
  `pd_password_changed()` clears remember-me tokens and trusted 2FA devices; 2FA itself is never bypassed.
- Tests can set `$GLOBALS['pd_reset_mailer']` (callable) to catch mails; see `tests/db_smoke.php`.

## Access rules for admin files (2.23.1)

- `requireAdmin()` lives only in `admin/auth_helper.php` and stops the request itself (redirect for pages, JSON
  401/403 for files under `/api/`). Never define a second function with that name: `includes/db.php` loads
  `includes/auth.php` first, and a version that only returned `false` once made several admin pages public.
  `tests/foundation.test.mjs` checks this.
- Every file that changes data accepts POST from the same site only (`pd_require_post_same_origin()` in
  `includes/request_guard.php`); never a GET link.
- Files that are no longer called by anything are deleted *and* listed in `includes/obsolete_files.php`
  (change `PD_OBSOLETE_FILES_VERSION` so existing servers clean up once).
- Show error text to a visitor with `pd_public_error($e)` (`includes/environment.php`), never `$e->getMessage()`.
