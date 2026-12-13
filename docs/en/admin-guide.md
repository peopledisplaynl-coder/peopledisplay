---
title: "PeopleDisplay — Administrator Guide"
subtitle: "Version 2.3.0"
lang: en-GB
---

# Introduction

This guide is for PeopleDisplay administrators: the people who manage staff, users, locations and settings. How the check-in screen itself works is described in the **User Guide**. Installing and updating PeopleDisplay on your own hosting is covered in the **Installation Guide**.

> **About the screen labels** — The PeopleDisplay interface is in Dutch. This guide shows the Dutch label in **bold**, with its meaning where that helps.

> **About the examples** — The screenshots were taken in a demo environment with fictional names, locations and an Unlimited licence. With a Starter licence some parts are not available (see [Licence](#licence)).

## Staff members and users

PeopleDisplay has two kinds of people. It helps to know the difference:

| | **Staff member** (*medewerker*) | **User** (*gebruiker*) |
|---|---|---|
| What is it? | Someone with a card on the check-in screen | An account someone logs in with |
| Managed under | **Medewerkers** | **Gebruikers** |
| Example | Teacher Anna, caretaker Daan | The reception account, the screen in the hall, the administrator |

A shared screen in the hall is therefore one *user* showing the cards of many *staff members*.

## Roles

| Role | May |
|---|---|
| **User** | Use the check-in screen, overview and own profile |
| **Medewerker Beheerder** (staff manager) | Additionally manage staff members, make badges and use bulk actions |
| **Gebruiker Beheerder** (user manager) | Additionally manage staff members and users (only users with the same or a lower role) |
| **Admin** | Use the admin dashboard; a SuperAdmin can restrict per function what an admin may do |
| **SuperAdmin** | Everything, including backups, the licence and other administrators |

The roles Medewerker Beheerder and Gebruiker Beheerder have no Rights tab: what they may do is fixed in the table above. Only for an Admin can a SuperAdmin restrict per function what is allowed. An Admin can manage other Admins but never a SuperAdmin; a Gebruiker Beheerder cannot create or change an Admin or SuperAdmin.

# The admin dashboard

Administrators arrive at the admin dashboard right after logging in. From the check-in screen you get there with the **Admin Dashboard** button at the bottom, or via **Beheer** on the welcome screen.

![The admin dashboard](../images/dashboard.png)

The dashboard has four groups:

- **Navigatie** (navigation) — to the welcome screen, the check-in screen and the overview.
- **Personeelsbeheer** (staff management) — staff, users, the badge generator and bulk actions.
- **Bezoekers & Locaties** (visitors & locations) — visitors, visitor emails, the registration form, locations and departments (and their order).
- **Systeem Configuratie** (system configuration) — online users, system configuration, kiosk tokens, infoscreen, audit log, sub-status dates, licence management and backup.

At the top right you see your role and **Migraties toegepast** (migrations applied) or **Database schema gecontroleerd** (database schema checked): every time the dashboard opens, PeopleDisplay checks that the database matches the installed version and updates it itself if needed. The version is shown at the bottom.

When a new version is available, an update notice appears at the top (see [Updates](#updates)).

# Staff members

Under **Medewerkers** you manage every card on the check-in screen.

![Managing staff members](../images/medewerkers.png)

Above the list you search and filter by name, location, department, emergency responder (BHV) and photo. **Toon inactief** (show inactive) also lists staff members that were deleted. On the right you see how many are shown. Click a column header to sort.

## Adding a staff member

Click **Nieuwe Medewerker Toevoegen** (add new staff member). The form is laid out in clear blocks: Basic details, Organisation and Photo side by side, with Visibility at locations below.

![Adding a staff member](../images/medewerker-nieuw.png)

1. Under **Basisgegevens** (basic details) enter **first name** and **last name** (required), and optionally email, phone, **birthday** (*Verjaardag*) and job title. The birthday (day and month only, for example *14-03*; the year is not stored) is only filled in when the staff member wants to appear under *Vandaag jarig* (birthdays today) on the infoscreen. The email address is used for visitor notifications. Tick **BHV'er** for staff with an emergency-response role.
2. Under **Organisatie** (organisation) choose **department** and **location** (required).
3. Under **Foto** (photo) add a photo with **Foto kiezen** (choose photo) — PeopleDisplay compresses it automatically — or paste a photo URL.
4. Under **Zichtbaarheid op locaties** (visibility at locations) decide where the card appears. With **Zichtbaar op ALLE locaties** (visible at ALL locations) the card appears everywhere, regardless of the current location; also tick **Mag handmatig locatie kiezen bij check-in** (may choose location manually at check-in) if this staff member should be able to use the "Pion" (📍) to check in at another location themselves.
5. Click **Opslaan** (save).

## Editing a staff member

Click **Bewerken** (edit) on the staff member's row. The form opens directly below that row, in the same blocks as when adding a staff member.

![Editing a staff member](../images/medewerker-bewerken.png)

This is also where you change the photo — upload a new one (compressed automatically) or paste a photo URL — and set whether the staff member may check in at another location with the **"Pion" (📍)**: under **Zichtbaarheid op locaties** (visibility at locations) tick **Zichtbaar op ALLE locaties** (visible at ALL locations) first, then **Mag handmatig locatie kiezen bij check-in** (may choose location manually at check-in).

## Deleting and restoring

**Verwijderen** (delete) makes a staff member inactive: the card disappears from all screens, but the data and history are kept. Tick **Toon inactief** and click **♻️ Herstellen** (restore) to bring someone back.

## Import and export (CSV)

- **Export** downloads all active staff members as a CSV file, with columns such as `employee_id`, `voornaam` (first name), `achternaam` (last name), `functie`, `afdeling`, `locatie`, `bhv`, `email`, `telefoon` (phone), `verjaardag` (birthday), `foto_url`, `notities` and `status`. The columns are separated by a semicolon, so Dutch Excel shows them in separate columns straight away. (In an English Excel, use *Data* → *From Text/CSV* and choose the semicolon as delimiter.)
- **Import** updates or adds staff members. This is how it works:
  - **Which staff member?** A row belongs to a staff member through the column `employee_id`. If that column is missing, or the ID is unknown, the import looks for first name plus last name (only if that name belongs to exactly one active staff member). If nobody is found and the file has first and last name, a new staff member is created (within your licence limit).
  - **Only what is in the file.** Only columns that are in your file are changed. An empty cell keeps the current value, so nothing is blanked. Recognised columns are `voornaam`, `achternaam`, `functie`, `afdeling`, `locatie`, `bhv` (Ja/Nee), `email`, `telefoon`, `verjaardag` (day-month), `foto_url` and `notities`. Other columns, such as `naam` and `status`, are ignored. An import never changes the status or whether someone is active.
  - **Check first.** Choose the file and click **Controleren** (Check). PeopleDisplay shows how many staff members will be updated, what changes per person and which rows are wrong (for example an invalid email address). Nothing is saved yet. If it looks right, click **Importeren** (Import); everything is then saved in one go, or nothing if something goes wrong.
  - **Excel.** Files with a semicolon, comma or tab are recognised, also when Excel saved them as "CSV" in the old Windows character set.
  - **Log.** Each updated staff member gets one line in the audit log (*bijgewerkt via CSV: e-mailadres*); the value of email and phone is not stored there.

![Importing staff members: check first](../images/medewerkers-importeren.png)

### Example: change all email addresses

If your organisation has a new name and with it a new email domain, change the addresses of all staff members like this:

1. Click **Export** and open the file in Excel.
2. Keep only the columns `employee_id` and `email` (and `naam`, if you like, for your own overview): delete the other columns. That way nothing else can change by accident; Excel can, for example, drop the leading zero of a phone number or rewrite a birthday.
3. Replace the old domain with the new one using *Find and Replace* (Ctrl+H), for example `@oldcompany.nl` with `@newcompany.nl`.
4. Save the file as **CSV** (list-separator delimited, or CSV UTF-8).
5. In PeopleDisplay click **Import**, choose the file and click **Controleren**. Look through the examples.
6. Click **Importeren**.

> **Tip** — The email addresses of user accounts (under *Gebruikers*) are separate from those of staff members. Change them all at once with **E-maildomein vervangen** (see *Users*).

# Users

Under **Gebruikers** you manage all accounts.

![Managing users](../images/gebruikers.png)

Search by name, username or email, or filter by role. **+ Nieuwe Gebruiker** creates an account; **Groepen beheren** (manage groups) creates groups to organise users (for example per location). The filter bar shows how many users are displayed. By default only active users are shown; untick **Alleen actieve users** (active users only) to see inactive accounts too. Your filters are remembered.

**Replace email domain.** If your organisation has been renamed, you can change the email addresses of all user accounts to the new domain in one go. Click **✉️ E-maildomein vervangen**, enter the old and the new domain (for example `oldcompany.nl` and `newcompany.nl`) and click **Controleren** (Check). You see how many accounts change and some examples; nothing is saved yet. Then click **Doorvoeren** (Apply). Only addresses that end exactly in the old domain are changed (the part before the @ stays), accounts with a higher role than yours are skipped, and every change is written to the audit log. This also matters for *Forgot password*, which sends its email to the account's address.

**On a phone or tablet** every user is shown as a compact card that fits the screen, with no sideways scrolling. Use the sort list above the cards to sort. This lets you make a quick change on the go.

## Editing a user

Click the pencil (✏️) behind a user. The edit panel has four tabs. The bar at the top with **Annuleren** (cancel) and **💾 Opslaan** (save) stays in view when you scroll down, even on a long tab and on a phone.

![A user's account details](../images/gebruiker-bewerken.png)

- **Account** — display name, email, role, group, **gekoppelde medewerker** (linked staff member — optional: links this account to one staff card, so the user sees that own card right after logging in instead of the location view or the admin dashboard — works for every role), a new password (leave empty to keep the current one; at least 10 characters), the checkbox **Gebruiker moet bij de eerstvolgende inlog een nieuw wachtwoord kiezen** (user must choose a new password at next login) and whether the account is active. This is also where the checkbox **Tweestapsverificatie (2FA) verplicht voor deze gebruiker** is, and (if the user has 2FA) the button **🔄 2FA resetten (telefoon kwijt)**; see *Two-step verification (2FA)* below.
- **Features** — what this user sees and may do on the check-in screen (see below).
- **Presentatie** (presentation) — what the screen shows after it has not been touched for a while: a Google Slides presentation, the [Infoscreen](#infoscreen) or both, with the number of seconds to wait. Handy for a screen in the hall.
- **Scanner** — whether the user may scan badges to check staff in and out.

Click **Opslaan** (save) to keep the changes.

## Passwords and logging in

- **Forced new password.** With the checkbox *Gebruiker moet bij de eerstvolgende inlog een nieuw wachtwoord kiezen* ticked, that person can only continue after choosing a new password themselves. The box is ticked by default when you set a password or create a user, so only the user knows the password. The overview shows who still has to change (🔑 *nieuw ww*) and when someone last logged in.
- **Everyone at once.** The button **Wachtwoord wijzigen verplichten** at the top lets you pick roles and switch the requirement on (or off) for all active accounts with those roles. Kiosk and tablet accounts (accounts with a kiosk token) are skipped. People who are already logged in are sent to the change page within 5 minutes.
- **Password policy.** A new password has at least 10 characters. A phrase of three or four words is strong and easy to remember.
- **Too many failed attempts.** After 5 failed attempts with the same username from the same address, logging in is blocked for 15 minutes; repeat offences wait longer (up to 24 hours). Even the correct password does not work until the wait is over. Other users on the same address can still log in. All attempts are kept for 90 days (table `login_attempts`). Wrong two-step verification codes count here too.

## Forgot password

The login screen shows **Wachtwoord vergeten?** (Forgot password?) below the password field. The user enters a username or email address and receives an email with a button **Nieuw wachtwoord kiezen** (Choose a new password). They then choose a new password themselves (at least 10 characters, the same policy as everywhere).

![Forgot password](../images/wachtwoord-vergeten.png)

How it works, and what you need to know:

- **The account needs an email address.** It is stored in the account (*Editing a user* → *Account* → email). An account without an email address, an inactive account and an account that does not exist get no email. The screen always gives the same answer (an email has been sent if the account exists and has an email address), so nobody can find out which usernames exist. If several accounts share one email address, that address gets a separate email for each account.
- **The link works once and for one hour.** A new request makes earlier links invalid. At most 3 requests per account per hour and 10 per address (IP) per hour are possible.
- **After the change the user is logged out everywhere.** All sessions, *Blijf ingelogd* (stay logged in) and trusted 2FA devices of the account end, and a wait caused by failed attempts is lifted. The user receives a confirmation email, so an unexpected change is noticed.
- **2FA still applies.** If the user has two-step verification, PeopleDisplay still asks for the code after logging in with the new password. The mailbox alone is not enough to get in.
- **It is in the audit log.** The request ("link per e-mail aangevraagd") and the change are logged for the user.
- **Only on a known domain name.** The link in the email uses the domain name PeopleDisplay runs on. To stop someone with a forged domain name from having a link to their own site sent out, the function only works on a domain name an Admin or SuperAdmin has logged in with before (this is remembered automatically). **After a move to another domain name an administrator must therefore log in there once**; until then **Wachtwoord vergeten?** is not shown on the login screen.
- **Email must work.** The link only appears when PeopleDisplay can send email (see *Visitor emails* and the Installation Guide) and the email test mode is off. If no emails arrive, check the spam folder.
- **An administrator can still do it.** Set a new password via **Editing a user**; that remains the way for accounts without an email address, such as kiosk and tablet accounts.

## Two-step verification (2FA)

With two-step verification a user enters, besides the password, a 6-digit code from an authenticator app on their phone (Google Authenticator, Microsoft Authenticator, Authy, 1Password and the like) when logging in. A stolen or spied-on password is then not enough to get in. Users set it up themselves under **Mijn Profiel** → **Tweestapsverificatie** → **Instellen** (see the User Guide). It takes about two minutes and needs no extra subscription or service: the QR code is made on your own server. Users who only have PeopleDisplay on their phone can set it up on that same phone: instead of the QR code they see an **Open in je authenticator-app** button and a **Sleutel kopiëren** button (see the User Guide). Mention this in your announcement, so nobody thinks a computer is needed.

- **Recommended or required.** Every user can switch 2FA on themselves. To enforce it, make it required, per user or for whole roles (see below). We recommend making 2FA required for at least all administrator roles.
- **Required per user.** Open the user with ✏️ and tick **Tweestapsverificatie (2FA) verplicht voor deze gebruiker** (two-step verification required for this user) on the *Account* tab.
- **Required for roles at once.** The button **🔐 2FA verplichten** at the top lets you pick roles and click **✓ Verplichten** (or **Verplichting opheffen** to lift it). Note: all roles are ticked by default. To require it for administrators only, untick **User**. You are included yourself if your role is ticked. Only active accounts are affected.
- **7 days of grace.** Someone who is required to use 2FA but has not set it up yet may postpone it for 7 days. At login that person sees the setup screen with a **Later instellen** (set up later) button and the number of days left (at most once per 24 hours per session). After those 7 days the user can only continue once 2FA is set up. The grace period starts the moment you make it required and is not extended if you switch it on again later. Users who ticked *Blijf ingelogd* also have to set up 2FA after the 7 days.
- **Kiosk and tablet accounts never take part.** An account with a kiosk token is never asked for 2FA, even if the box is ticked; such a screen has no phone. The list shows **📺 kiosk: geen 2FA** for these accounts.
- **Status in the list.** A badge **🔐 2FA aan** (on) shows who has set it up; **🔐 2FA verplicht** (required) means required but not set up yet (hover for the end date of the grace period).
- **Lost phone or new phone.** A user who lost their phone logs in with one of the 10 **recovery codes** received at setup. Each recovery code works once. If the recovery codes are gone too, you reset 2FA: open the user with ✏️ and click **🔄 2FA resetten (telefoon kwijt)** (reset 2FA, phone lost). The user can then log in with just the password and sets up 2FA again (with a new 7 days of grace if it is required). An ordinary administrator cannot do this for a SuperAdmin; only a SuperAdmin can.
- **Locked out yourself.** If you cannot get in and no other administrator can reset your 2FA, create a file `twofa_uit.txt` (empty is fine) in the root folder of the site via FTP. As long as that file exists nobody needs a code, and the login screen shows an orange warning. Log in with your password, reset 2FA where needed and **delete the file again**.
- **Trusting a device.** When entering the code a user can tick *Dit apparaat 30 dagen vertrouwen* (trust this device for 30 days); on that device no code is needed for 30 days. *Blijf ingelogd* is something else and does not bypass 2FA: someone with 2FA must enter a code again after logging out (or when the session expires), unless the device is trusted. Users can sign out all trusted devices themselves; a password change also signs them all out.
- **Wrong codes.** A wrong code counts towards the automatic block (5 attempts, then 15 minutes and longer). In addition there is a limit of 10 wrong codes per 15 minutes per user, from any address.
- **The phone's clock must be right.** A code only works if the phone's time is correct (automatic time on). If the clock is off, the user gets a message while setting up.

> **Important for the administrator (backup and moving)** — The secret keys of the authenticator apps are stored encrypted in the database. The key used for that is in the file `data/twofa_key.php` on the server. It is created automatically, is never part of updates and cannot be reached through the browser. A **Volledige backup** (full backup) includes the folder `data/` automatically (so keep that ZIP file safe: the key is in it) and `restore.php` puts it back when you move. If you back up or move by hand via FTP, copy the folder `data/` yourself, together with the database. If the file is lost, 2FA stops working for everybody until you reset 2FA per user (or temporarily create `twofa_uit.txt`).

## Features per user

![A user's features and permissions](../images/gebruiker-features.png)

- **Zichtbare Velden** (visible fields) — which details are on the cards: photo, first name, last name, job title, department, location, status, emergency responder and time.
- **Extra Knoppen** (extra buttons) — which of the three extra status buttons the user sees.
- **Sorteer Toggle Knop** — shows the sort button (A) so the user can switch between first and last name.
- **Standaard sorteervolgorde** (default sort order) — always applies, also without the sort button: *first name A→Z, status IN first*, *first name* or *last name*.
- **Zoomknop tonen** (show zoom buttons) and **Standaard zoomniveau** (default zoom, 50–150%).
- **IN/UIT Bord weergave** — the user sees the IN/OUT board instead of the cards. Suitable for a large screen.
- **Zichtbare Locaties** and **Zichtbare Afdelingen** (visible locations and departments) — which cards this user sees. No department ticked means: all departments.

## An admin's permissions

When the user has the role **Admin**, there is an extra tab **🔐 Rechten** (permissions). There you tick which management functions this admin may use: locations, departments, kiosk tokens, visitors, badges, bulk actions, audit log, system configuration, sub-status dates, users and backup. The infoscreen permissions are on the **📺 Infoscherm** tab (see [Infoscreen permissions](#infoscreen-permissions)). **Alles aan** and **Alles uit** (all on / all off) set them in one go. A SuperAdmin may always do everything. The tab appears once you have saved the role Admin.

![The Rechten tab of an admin](../images/gebruiker-rechten.png)

# Locations

Under **Locaties** you manage your sites.

![Managing locations](../images/locaties.png)

- **Nieuwe Locatie Toevoegen** — name, short code and address.
- **Bewerken** — change a location. A new name is automatically applied to all staff at that location.
- **IP configuration and Auto Check-in** — enter the location's external IP address (and optionally a backup IP or IP range) and switch on **Auto Check-in**. Staff who installed PeopleDisplay as an app on their phone are then offered an automatic check-in as soon as they are on that location's network. At the top of the page, **Uw IP-adres nu** (your IP address now) shows the address as PeopleDisplay sees it, and which location it belongs to. If you are on the location's network, click **Gebruik mijn huidige IP** (use my current IP) under the field.

## Setting up Wi-Fi check-in

- **What you can enter** — an IPv4 address (`82.123.45.1`), a network (`82.123.45.0/24`), an IPv6 network (`2001:db8:1:2::/64`) or a range with a start and an end. PeopleDisplay checks this when you save and refuses anything that is not valid.
- **The server decides the IP address** — the phone reports nothing itself and nothing is sent to an outside service, so nobody can pretend to be on a location.
- **IPv6** — if the network also has IPv6 (many fibre and mobile connections), enter the IPv6 network too (the page suggests the `/64` network). If nothing is entered for a kind of address, the app does nothing, so nobody is ever checked out by mistake.
- **Does the location's IP address change?** Then use a network or range, and check the address again when it has changed.
- **Several locations with the same IP** — allowed, but PeopleDisplay warns you. With an equal address a person is checked in at their own location if it is one of them, otherwise at the first one in the order.
- **At which location is someone checked in?** At their own location. Only if **Locatie wisselen** (switch location) is allowed for the person and the location is in their list (or **Alle**), they are checked in at the location they are at now.

## Location order

Under **Locatie Volgorde** (location order) you set the order of locations in the menu and filters. Drag the locations into the order you want and save.

![The order of locations](../images/locatie-volgorde.png)

# Departments

Under **Afdelingen** you manage departments or teams. The check-in screen can be filtered by department. A new name is automatically applied to all staff. **Afdelingen Volgorde** sets their order.

![Managing departments](../images/afdelingen.png)

# Visitors

## Managing visitors

Under **Bezoekers** you see who registered today, who is inside and who has left.

![Managing visitors](../images/bezoekers-beheer.png)

Filter by date, status and location. A multi-day visit is listed on every day of its period. The buttons in the **Acties** column check a visitor in (✓) or out (→), or cancel a visit that is not going ahead (✕, the status becomes **Geannuleerd**).

An orange notice above the list means some visitors are still **BINNEN** (inside) from an earlier day. Click **Bekijk** (view), check them out and make sure the *cron_auto_checkout* task is running (see [Scheduled tasks](#scheduled-tasks)).

### How a visit works

1. The visitor registers with the form and receives an email with an **Inchecken** (check in) button. The contact person is notified.
2. The link only works **on the day of the visit**: the visitor accepts the privacy statement and is checked in. You can also check a visitor in yourself with the **Check In** button on the check-in screen (Verwachte Bezoekers) or here in the management page. The contact person is notified.
3. After checking in the visitor receives an email with an **Uitchecken** (check out) button. It first asks for a confirmation ("Ja, ik vertrek"), so a mail program that opens the link in advance does not check anyone out.
4. Every evening (23:55) the cron job checks out everyone who is still inside.
5. With a **multi-day visit** the visitor checks in and out again every day with the same button from the confirmation email (this is stated clearly in the email, on the form and on the pages after checking in and out); after checking out they are back among the expected visitors the next day, up to and including the end date.
6. Visitor data is deleted automatically **7 days after the visit** (for a multi-day visit: after the last day).

## The registration form

**Registratieformulier** opens the form visitors use to register themselves (`/visitor_register.php`). Put the link on your website or a QR code with that link at the entrance. The form is described in the User Guide. It checks the input (valid email address, date not in the past, location and contact person from the list) and limits abuse: a hidden field for robots, at most 5 registrations per email address per 24 hours and at most 200 per hour for the whole installation.

## Visitor emails

When a visitor registers and when they check in, the contact person receives an email. Under **Bezoeker Emails** you set a **fallback address** (for example reception) that receives the notification when the contact person has no email address. The message says who the visitor is for.

The emails to visitors have a clear green button (**Inchecken** or **Uitchecken**) instead of a long link. The link is repeated below the button in case the button does not work, and a mail program that cannot show formatted mail displays the same text with the link. The email is signed with the name of your organisation (see below).

### Privacy statement: your organisation's details

Visitors read the privacy statement (`/privacy.php`) before checking in. You fill in **your organisation's** details there yourself under **Bezoeker Emails**: the **organisation name**, an **address** (optional), an **email address for privacy questions** and a **phone number** (optional). The statement names the organisation as the party responsible for the processing; PeopleDisplay is only the software. Fill in at least the name and an email address or phone number. As long as they are missing, visitors see no contact details and you, as administrator, see a notice on the privacy statement and on the Visitors page. Have the text checked by your data protection officer or a lawyer if needed.

![Email settings for visitors](../images/bezoeker-emails.png)

> **Note** — PeopleDisplay sends email through your hosting's mail function. If emails do not arrive, check the spam folder and ask your hosting provider whether outgoing mail is allowed.

# Badge generator

The **Badge Generator** creates name badges in credit-card size (85.6 × 54 mm) with a QR code or barcode, for example for the scanner. You see a preview of the badge exactly as it will be printed.

![The badge generator](../images/badges.png)

1. **Select the staff** on the left. Filter by location or department, search by name, or use **Alles in de lijst** (all in the list), **Niets** (none) and **Alleen BHV'ers** (emergency responders only). The preview on the right shows the first selected person; the arrows page through the rest.
2. **Choose a template** under **Ontwerp** (design): **Professional** (coloured band), **Colorful** (bright, for childcare and schools), **Minimalist** (black and white) or **Emergency** (red, for emergency responders; the badge says *BHV-HULPVERLENER* or *MEDEWERKER*, depending on the person).
3. **Choose a colour.** Every template has its own default colour. With the colour picker or one of the suggested colours you can use your organisation's colour; **Standaard** (default) restores the original. Emergency always stays red. The text colour adjusts automatically so a light colour stays readable.
4. **Optionally add a logo** (PNG, JPEG or GIF, up to 1.5 MB). A PNG with a transparent background looks best.
5. **Choose the code**: **QR-code**, **Streepjescode** (barcode, Code 128) or **Allebei** (both). PeopleDisplay's camera scanner only reads QR codes; a barcode works with a hand scanner (USB or Bluetooth).
6. Decide what goes **on the badge**: the department and the employee ID as readable text next to the code (handy when a code will not scan). Name, job title, photo and location are always there. Long names are shrunk automatically or split over two lines. Staff without a photo get their initials.
7. Choose the **paper**: **10 badges per A4** (with crop marks, neatly centred) or **1 badge per page** (85.6 × 54 mm, for a card printer).
8. Optionally switch on a **back side** with a title and a text (for example a phone number, or "Found? Please return this badge to reception") and the logo. With 10 per A4 the backs are on separate pages in mirrored order; print double-sided with **flip on long edge** and each back lands exactly behind its front.
9. Click **PDF maken om te printen** (make PDF) or **PNG's downloaden (ZIP)**. The PNGs have the same design as the PDF at 300 dpi, suitable for a card printer. With a back side, the ZIP also contains `achterkant.png`.

The page remembers your choices (template, colour, code, paper and back-side text) in your browser, including the logo. A PDF can hold up to 500 badges.

> **Tip** — Print the PDF at **100%** (not "fit to page") and with margins set to "none" or "default", otherwise the size will be off. Do a test print on plain paper first.

> **Note** — The Badge Generator is visible to admins with the **Badges** permission (see [An admin's permissions](#an-admins-permissions)). It does not exist in the "Alleen infoscherm" edition.

# Bulk actions

**Bulk Acties** resets statuses in one go.

![Bulk actions](../images/bulk-acties.png)

- **Zet Alles op OUT** (set everything to OUT) — all staff out and all extra statuses cleared. This also happens automatically every evening at 23:00 when the cron job is set up (see the Installation Guide).
- **Sub-Status Reset** — clear only the extra status of button 1, 2 or 3, without changing IN/OUT.
- **Bezoekers Reset** — set all visitors to departed.

The current numbers are shown at the top.

# System configuration

## Extra buttons and display

Under **Systeemconfiguratie** you name the three extra buttons (by default PAUZE, THUISWERKEN and VAKANTIE — break, working from home, holiday). Tick **Gebruikers mogen eigen button namen instellen** if users may choose their own names in their profile. **Auto-fullscreen toestaan** lets kiosk screens open in full screen automatically.

![System configuration](../images/systeemconfiguratie.png)

## Edition

At the top of **Systeemconfiguratie** the **SuperAdmin** chooses the edition of PeopleDisplay:

- **PeopleDisplay (aanmelden + infoscherm)** — everything: check-in screen, overview, staff, visitors, badges, emergency responders and the infoscreen. Every installation from before version 2.11 has this edition.
- **Alleen infoscherm** (infoscreen only) — narrowcasting for, for example, a practice, shop or restaurant. The check-in screen, staff, visitors, badges, departments, kiosk tokens, extra buttons, emergency responders and birthdays disappear from the menus. Users, locations, the infoscreen and system management stay.

You can switch at any time: nothing is deleted, only shown or hidden. The choice is also asked during installation.

**Showing a screen with Alleen infoscherm.** There are two ways:

1. **Pair a screen (recommended for a TV).** Open `/scherm.php` on the screen and enter the code at **Infoscherm › Schermen**. The screen needs no user account.
2. **A screen account.** Create an ordinary user at **Gebruikers** (role User) and on the Features tab choose the screen's locations at **Zichtbare locaties** (none ticked = all locations). After logging in, such a user goes straight to the infoscreen. The **☰ Menu** button (appears when you move the mouse or touch the screen) takes it to the welcome page, with the tile **Infoscherm tonen** (show infoscreen). A user with infoscreen rights (an editor) lands on the welcome page after logging in, also with that tile.

## Date and time for extra buttons

Under **Sub-Status Datum Settings** you decide per extra button whether PeopleDisplay asks **until when** the status applies. At that moment the status is reset automatically (by the cron job). The top shows how many statuses have an end date, are still active or have expired. The end date must be a real date and time in the future (at most two years ahead); otherwise you get a message and nothing changes. Switching this setting on or off, and the automatic reset of an expired status, are written to the **Audit log** (the reset by *Systeem*).

![Date and time per extra button](../images/substatus-datums.png)

## Name display

Under **Naam Weergave Configuratie** you choose how names appear on the cards: full name, first name only, last name only, or initial + last name.

![Name display](../images/naamweergave.png)

# Kiosk tokens

A kiosk token is a permanent login link for a screen without a keyboard, such as a tablet at the entrance. With it the screen opens PeopleDisplay automatically, also after a restart.

![Managing kiosk tokens](../images/kiosk-tokens.png)

## Creating a kiosk token

1. First create a **user** for the screen, with the right locations and features.
2. Click **Nieuwe Kiosk Token**.
3. Choose that user, add a description (for example *Reception tablet*), and optionally an **IP restriction** and an expiry.
4. Click **Kopieer URL** (copy URL) or **Toon QR-Code** (show QR code) and open that link on the screen.

**Deactiveren** (deactivate) or **Verwijderen** (delete) stops the link working immediately, for example when a tablet is lost.

> **Note: a kiosk token logs in without a password and without 2FA.** That is why only a SuperAdmin, or an Admin with the right **Kiosk tokens**, can open this page. You only see and manage tokens of accounts with the same role as yours or a lower one: an Admin cannot create a token for a SuperAdmin or read one. Every change is written to the **Audit log** (on the account, without the token itself). Tokens that already existed keep working; check the list and remove tokens you no longer need.

> **Tip for a fixed kiosk PC** — Start Chrome with `--kiosk` followed by the token URL. Chrome then opens full screen, without an address bar. The emergency overview has its own **Venster sluiten** (close window) button, so you can also get back in kiosk mode.

# Infoscreen

The infoscreen shows **your own messages, news, the weather and the agenda** on a screen, with the date and time. Colleagues can also post a message from **Teams**. You use it instead of the Google Slides presentation, or together with it. It is available in every package, Starter included. You manage it under **Infoscherm** on the dashboard (group *Systeem Configuratie*); who may do so, and for which locations, is described under [Infoscreen permissions](#infoscreen-permissions).

![The infoscreen with an own message, the weather in the sidebar and the news ticker](../images/infoscherm-scherm.png)

The screen has three parts:

- **Slides in the middle** — your own messages, news with an image as a large slide, and once per round a weather slide with the five-day forecast. With several news sources they take turns, and every round shows the next items.
- **The sidebar** — the current weather and the coming days, and the agenda when one is connected. Without a weather place it shows a large clock.
- **The news ticker at the bottom** — all news headlines scroll by, with the name of the source. Important messages are in it too.

## Messages

![Managing infoscreen messages](../images/infoscherm-berichten.png)

Click **Nieuw bericht** (new message), **Poster**, **Video** or **Fotoreportage** (photo report). At the top of the form you choose the **kind**:

- **📝 Bericht** (message) — title, text and optionally an image (see below).
- **🖼️ Poster** — one image as a slide, for example a flyer. The whole poster is visible, portrait or landscape; the space around it is filled with a blurred version of the poster. The title is not on the slide: it is for the overview.
- **🎬 Video** — a link from **YouTube** or **Vimeo**, or a **short video of your own** (MP4 or WEBM, at most 50 MB). The screen always plays videos without sound. An uploaded video plays to the end, a YouTube or Vimeo video stays 60 seconds by default (set it with *Tijd in beeld*).
- **📸 Fotoreportage** (photo report) — a series of photos shown one after the other, for example of a trip, a party or sports day. Choose up to **20 photos** at once (hold Ctrl or Shift), set the **seconds per photo** (*Seconden per foto*, 6 by default) and whether the **title is on the photos** (*Titel op de foto's tonen*). The photos fade into each other with a slow zoom; the title is at the bottom left with *1 / 4*. When editing, tick photos to remove them (*weghalen*); new photos are added at the end. Removed photos are deleted from the server at once.

For a poster, video and photo report you can tick **🖥️ Over het hele scherm** (across the whole screen). The slide then covers the whole screen, including the top bar with the clock, the sidebar and the news ticker. They come back by themselves with the next slide.

> **Photos of people** — only show photos of people who have agreed to it (GDPR), especially children. The screen often hangs where visitors pass by too.

> **Keep videos short and small.** An uploaded video counts for the [storage](#media) of the location and is **not** in the backup: remove it when it is no longer needed. Put longer videos on YouTube (as *Unlisted* if you like) or Vimeo and paste the link. That saves storage and the screen loads faster.

![Adding a video with a YouTube link](../images/infoscherm-nieuw-video.png)

For a message you fill in:

- **Titel** (title) and a short **Tekst** (text). A message with only an image and no text shows the image large, for example a poster. Below the text you see how many characters you used and the advice (about 250 with an image, about 450 without). When a message does not fit the screen, the screen makes the text smaller by itself, so the title and *Belangrijk* always stay visible.
- **Afbeelding** (image: JPG, PNG, GIF or WEBP, at most 15 MB; PeopleDisplay scales it down to at most 1920 pixels), with its **place** (left, right, top, or across the whole slide with the text on top), whether it **fills** the space or is shown **completely**, and its **size** (30 to 70% of the slide). A landscape photo that is cut off at the sides: choose *Boven* (top) or *Helemaal tonen* (show completely). A small sketch on the right of the form shows the result right away.
- **Achtergrondkleur** (background colour) — a fixed colour, or **Huisstijl** or **Accent**: then every screen shows the message in the colours of its own [huisstijl](#huisstijl-house-style). New messages get *Huisstijl* by default.
- **Tonen vanaf** and **Tonen tot en met** (show from / until; empty = now and indefinitely) and **Tijd in beeld** (time on screen).
- **Planning** (schedule) — on which **days** and between which **times** the message is shown, for example the lunch menu only Mon–Fri from 11:00 to 14:00. All days ticked and no times = always (within the period). The screen keeps track of the schedule itself, so the message appears and disappears on time. This also works for posters and videos.
- **Locaties** (locations) — tick **🌐 Alle locaties** (all locations) for a message that must be everywhere, or tick one or more locations. A screen shows the messages of the locations set for its user account.
- **Belangrijk** (important) — the message gets a red label, appears more often and is also shown in the news ticker.
- **QR-code op de dia** (QR code on the slide, message, poster and photo report) — enter a web address, for example the menu or a sign-up form, and optionally a short text (default *Scan mij*, scan me). The QR code is shown at the bottom right of the slide and is made on your own server.
- **Afspeellijsten** (playlists) — put the message in one or more [playlists](#playlists) right away.

![A new message for two locations](../images/infoscherm-nieuw-bericht.png)

![Place, fill and size of the image, with a sketch](../images/infoscherm-afbeelding.png)

The list shows for each message its locations, the schedule (🕒) and whether it is **Op het scherm** (on screen), **Gepland** (scheduled), **Nu niet (planning)** (not now, schedule), **Verlopen** (expired) or **Uit** (off). **Uitzetten** (switch off) removes a message from the screens without deleting it. **👁️** shows only that message on a preview screen, also outside its period and schedule; useful to check a poster or video.

![Preview of a poster](../images/infoscherm-poster.png)

![Editing a photo report](../images/infoscherm-fotoreportage-formulier.png)

![A photo report across the whole screen](../images/infoscherm-fotoreportage.png)

After each message and source, **📺** shows how many infoscreens show it; point at it to see their names. When choosing locations, that number is shown per location. News sources, weather places, agendas and connections can also be linked to one, several or all locations. When you rename a location, messages, sources and connections follow automatically.

## Infoscreen permissions

Who may do what on the infoscreen is set per user in one place: **Gebruikers** (users) › ✏️ › tab **📺 Infoscherm**. This works for every role, also for a plain *User*. For example, the head teacher of one school can manage the messages, news and house style of that school, without access to the other schools and without other management rights.

![Infoscreen permissions per user](../images/gebruiker-infoscherm.png)

**📺 Alleen infoscherm (infoscreen only; only for the role *User*).** If a location uses the infoscreen separately from check-in, in the same installation, tick **Alleen infoscherm** at the top of the tab. That user does not see the staff cards: the tiles *Aanmeldscherm*, *Overzicht* and *QR/Barcode Scanner* are missing, the check-in screen, overview, scanner and IN/UIT board are closed to them, and the staff data itself is closed too. After logging in they land on the welcome screen or straight on the infoscreen. What they may do on the infoscreen is set by the permissions below: with **🖥️ Schermen** (screens), for example, they pair screens at their own locations with the pairing code. This tick box is different from the edition *Alleen infoscherm* of the whole installation (see *Uitvoering*, the edition). Admins and SuperAdmins do not have the tick box; set their management rights on the *Rechten* tab.

1. **Voor welke locaties?** (for which locations?) Choose *Alleen de aangevinkte locaties* (only the ticked locations) and tick them, or *🌐 Alle locaties* (all locations). These locations are separate from the *Zichtbare locaties* (visible locations) on the Features tab.
2. **Wat mag deze gebruiker?** (what may this user do?) Tick the parts, or use a quick choice and adjust it if needed:

| Part | What it covers |
|---|---|
| 📝 Berichten (messages) | post, edit, switch off and delete messages |
| 📰 Nieuws (news) | link news sources and websites |
| 🌤️ Weer (weather) | choose a weather place |
| 📅 Agenda | link agendas |
| 🖌️ Huisstijl (house style) | logo, title, colours and font |
| 🖥️ Schermen (screens) | choose per screen what it shows, its house style, birthdays and emergency responders, with a preview; the locations of a screen stay with the administrator |
| 🎨 Weergave (display) | settings for all screens (only with all locations) |
| 🔗 Koppelingen (connections) | Teams and the Berichten-API (only with all locations) |

| Quick choice | Permissions |
|---|---|
| **Redacteur** (editor) | messages only, for the own locations |
| **Hoofdredacteur** (chief editor) | everything for the own locations (messages, news, weather, agenda, house style, screens) |
| **Beheerder infoscherm** (infoscreen administrator) | everything, for all locations |

At the bottom, one sentence sums up what the user may do and for which locations. Click **Opslaan** (save).

On the welcome screen the user gets the button **📝 Infoscherm** (an admin also the tile on the dashboard) and only sees the tabs they have permissions for. The top shows for which locations. Everything that also applies to other locations, or to all locations, is marked **🔒 Alleen lezen** (read only). A SuperAdmin may always do everything.

![The infoscreen for a chief editor of two locations](../images/infoscherm-redacteur.png)

Editors have a short guide of their own: the **Editor guide**. You can pass it on to anyone who only puts messages on the infoscreen.

From before version 2.10.0: an admin with the old permission *Infoscherm beheren* now has *Beheerder infoscherm, all locations*, and an editor keeps their rights and locations. The tab shows this; it is stored as soon as you save the user.

## Playlists

A **playlist** is a fixed series of messages, posters and videos for a certain screen, for example *Kantine* (canteen) or *Wachtkamer* (waiting room). On the **📋 Afspeellijsten** tab you create a list with a name and the locations (who may change it). **➕ Toevoegen** (add) puts messages in the list, ▲ and ▼ put them in the right order and ✕ removes one. Then click **Opslaan** (save). You can also put a message in a list from the message form.

![A playlist for the canteen](../images/infoscherm-afspeellijst.png)

Under **Schermen** you choose a playlist per screen under **Inhoud** (content). That screen then shows only what is in the list, in that order. The period and schedule of each message still apply. Screens without a playlist show everything of their locations, as always. If you do not want news, weather or agenda in between on such a screen, switch them off under **Onderdelen** (parts) for that screen.

## News

On the **Nieuws** tab you add RSS or Atom feeds: a name, the address of the feed, the locations, the number of items and whether images are shown. The feed is fetched as soon as you save it, so you see right away whether it works. Feeds of your own organisation are handy: a WordPress website has one at `https://yourwebsite.com/feed/`, even when the site does not show it anywhere.

### A website without an RSS feed

If a website has no feed, click **➕ Website zonder feed** (website without a feed). PeopleDisplay then fetches the news page itself and takes the title, a short text, the image, the date and the link of each item.

1. Fill in a name and the address of the **overview page** with all items, for example the page *Nieuws* or *Actueel*. Do not use the address of a single item.
2. Click **🔍 Zoek berichten** (find items). You see what PeopleDisplay finds on the page:
   - **📡 Feed gevonden (aanbevolen)** — the site does have a feed after all. That is the most reliable.
   - **📋 Lijst 1, Lijst 2 …** — lists of items on the page, with their first titles. Choose the list with the news.
3. Choose the locations and click **Opslaan en ophalen** (save and fetch).

![Adding a website without a feed: PeopleDisplay finds a list of items](../images/infoscherm-website.png)

Does PeopleDisplay not find the right items? Open **Geavanceerd: zelf aanwijzen met CSS-selectors** (advanced: CSS selectors) and fill in what one item is (for example `.nieuws-item` or `ul.news > li`). PeopleDisplay looks for the title, link, image and date inside it; you can also point them out. Click **Testen met deze selectors** (test) to see the result. If you do not know a page's selectors, find them with *Inspect* in the browser (right-click an item), or ask the website's maker.

This does not work for pages behind a login (such as Social Schools or Parro), for Facebook, Instagram, X and LinkedIn, or for sites that build their items with JavaScript in the browser. In that last case **Zoek berichten** says so. If a website later changes its layout, PeopleDisplay picks the best matching list itself; if that fails too, the source shows an error and you choose again.

> **Mind the terms of a news source** — Many news sites only allow their feed for personal, non-commercial use, sometimes only the headlines, and always with credit to the source. The infoscreen shows the source with every item. Check the terms before you add a source and switch off **Afbeeldingen tonen** (show images) when needed. Images are never copied to your own server.

## Weather

On the **Weer** tab you add a place. Type its name and click **Zoek plaats** (find place); the coordinates are filled in (places in the Netherlands through PDOK, elsewhere through OpenStreetMap). Then choose the weather source:

- **MET Norway (Yr)** — the default. The hourly and five-day forecast, with the expected precipitation in millimetres, for any place. Free, **commercial use included**, with credit to the source. As its terms ask, PeopleDisplay fetches the weather every 3 hours; the screen still shows the forecast for the current hour.
- **Buienradar** — current measurements from the nearest KNMI weather station, the five-day forecast and the weather report. The Netherlands only.
- **Open-Meteo** — works for any place, without a weather report.

Buienradar and Open-Meteo are only free for **non-commercial** use. If your organisation uses PeopleDisplay commercially (a company, or a childcare centre or school that uses the infoscreen for customers or parents), choose MET Norway. The source is always shown on the screen. You can set one place for all screens, or a place per location (or group of locations).

## Agenda

On the **Agenda** tab you connect a calendar through an iCal link (.ics). Today's and the coming days' appointments then show in the sidebar, and once per round an agenda slide appears. Repeating, moved and cancelled appointments are shown correctly; **private appointments are not shown**.

- **Outlook / Microsoft 365** — Outlook on the web → **Settings** → **Calendar** → **Shared calendars** → *Publish a calendar*. Choose the calendar and *Can view titles and locations*, click **Publish** and copy the **ICS** link.
- **Google Calendar** — **Settings** → choose the calendar → *Secret address in iCal format* → copy.

Fill in a name and the link and click **Opslaan en ophalen** (save and fetch): you see right away how many appointments were found. Anyone with the link can read the calendar, so do not pass it on. How many days ahead the screen shows (default 7) is set under **Weergave**. An agenda can also be linked to one or more locations.

## Connections: Teams and other systems

![Connections for Teams and the Berichten-API](../images/infoscherm-koppelingen.png)

With a connection, colleagues or other systems put a message on the infoscreen themselves. Such a message gets the connection's default locations, colour and duration (default 7 days), and appears under **Berichten** with *Teams* or *API* and the sender's name. You can change, switch off or delete it there. Each connection can post at most 120 messages per hour.

**Teams (free, no extra licence)**

1. Click **➕ Teams-koppeling**, keep the name *Infoscherm* (or choose another short name) and click **Aanmaken** (create).
2. In Teams open the team → **⋯** → **Manage team** → **Apps** → **Create an outgoing webhook**. Enter the same name and the **callback URL** PeopleDisplay shows, and click **Create**. If the button is missing, the Microsoft 365 administrator must allow custom apps.
3. Teams shows a **security token**. Paste it in PeopleDisplay and click **Token opslaan** (save token).

After that, someone types in a channel of that team, for example:

```
@Infoscherm Schoolreis groep 6
Vertrek 8:15 bij de bus.
tot vrijdag
belangrijk
```

The first line becomes the title, the rest the text. `tot …` (e.g. *tot vrijdag*, *tot 12-12*, *tot morgen 16:00*) is the end date, `belangrijk` makes it an important message, and `kleur rood` or `locatie Hoofdgebouw` (or `locaties Hoofdgebouw, BSO De Vlinder`) work too. Teams replies right away with the message number. `@Infoscherm lijst` shows what is on the screen now, `@Infoscherm stop 12` removes message 12 and `@Infoscherm help` shows the instructions. It works in public channels of that team, not in chats or private channels; images from Teams are not taken along.

**Berichten-API (for own systems and scripts)**

Click **➕ API-koppeling**. You see a key once: copy and keep it. A system then sends a POST to `/api/infoscreen_push.php` with the header `Authorization: Bearer <key>` and JSON with at least a `title`, and optionally `"locations": ["Hoofdgebouw"]`. The tab shows a complete example, also for PowerShell. The same `external_id` updates a message, `"action": "delete"` removes it. Power Automate can do this too, but its HTTP action needs a Premium licence.

## Display

On the **Weergave** tab you set the colour scheme (dark or light; used when no own colours are set under [Huisstijl](#huisstijl-house-style)), the time per slide, the **order of the slides**, the number of news slides per round, the speed of the news ticker, how many days ahead the agenda goes and which parts are shown (sidebar, news ticker, news slides, weather slide, agenda in the sidebar, agenda slide). **Voorbeeld** (preview) opens the result in a new window. Open screens pick up changes within 5 minutes.

Under **Volgorde van de dia's** (order of the slides) choose *Op volgorde* (in order): the screen continues where it was last time, also when a kiosk opens the infoscreen again and again (after every check-in). That way all slides get their turn, not just the first ones. *Willekeurig* (random) shows each round in a different order.

Under **BHV en verjaardagen** (emergency response and birthdays) there are two extra parts. Both are off by default. What you choose here is the default for all screens; per screen you switch them on or off under [Screens](#screens).

- **BHV aanwezig** (emergency responders present) — a block in the sidebar with the number of emergency responders (BHV'ers) checked in at the screen's location(s), optionally with their first name and the initial of their last name. It counts staff with BHV = Ja and status IN. Anyone with an extra status (for example Pauze, Thuiswerken or Vakantie) is not counted: the screen would rather show too few than too many. When nobody is there, the block turns red with *Geen BHV'er ingecheckt*. A screen with this block refreshes every 2 minutes. Without a sidebar the notice goes into the news ticker. The block is an aid and does not replace the BHV overview.
- **Vandaag jarig** (birthdays today) — once per round a festive slide with the names, and a notice in the news ticker (also in *Slides + infoscherm*). Only staff with a birthday filled in take part. For privacy, fill it in only with the staff member's consent; clearing it takes them off again. A screen shows only the birthdays of its own location(s) (the staff member's home location).

![Birthdays today on the infoscreen](../images/infoscherm-jarig.png)

## Huisstijl (house style)

On the **🖌️ Huisstijl** tab you put the infoscreen in the house style of the organisation, and optionally per location, for example per school within a foundation.

![The house style of a location, with a preview and the readability check](../images/infoscherm-huisstijl.png)

1. At the top, choose **🌐 Hele organisatie** (whole organisation) or a location. A ✓ means: it has its own house style.
2. **Titel bovenaan** (title at the top) — for example *Welkom op OBS De Linde*.
3. **Logo** — preferably a PNG with a transparent background, at most 2 MB (save an SVG as PNG first). Under **Bovenbalk** (top bar) choose *Logo en titel* (logo and title), *Alleen logo* (logo only) or *Alleen titel* (title only). **Logo op een wit vlak** (logo on a white panel) keeps a dark logo visible on a dark background.
4. **Lettertype** (font) — one of the standard fonts (Segoe UI, Arial, Calibri, Verdana, Tahoma, Trebuchet MS or Georgia). Nothing is loaded from the internet; a Chromebook or Android screen shows a similar font.
5. **Eigen kleuren gebruiken** (use own colours) — the **main colour** (messages in the house style, the news ticker and headings), the **accent colour** (a second message colour, for example for important messages) and two **background colours** (a gradient; the same colour twice is plain). On a light background the text turns dark by itself, on a dark background white.
6. Below the colours is the **readability check**: ✓ easy to read, ⚠ fair or ✗ hard to read. A **preview** on the right updates right away. Click **Opslaan** (save); **Bekijk op het scherm** (view on screen) shows the real screen of that location.

Empty fields of a location follow the organisation: without its own title or logo it shows those of the organisation, and without *Eigen kleuren* the colours of the organisation. **↺ Volg de organisatie** (follow the organisation) removes the own house style of a location.

Which house style a screen uses: a screen with **one location** gets the house style of that location, a screen with **more locations** that of the organisation. Under [Screens](#screens) you choose another one per screen.

![The infoscreen in the house style of a location, with a message in the house colour](../images/infoscherm-huisstijl-scherm.png)

## Screens

There are two kinds of screens:

- **📺 Paired screen** — a TV, media player, Raspberry Pi or tablet that only shows the infoscreen. It has no account and no password: you pair it with a code.
- **🖥️ Screen account** — a kiosk or check-in screen with a user account, as before. Existing screen accounts keep working.

### Pairing a screen

1. On the screen, open `https://<your-domain>/scherm.php` in the browser. A large six-character code appears, for example `6SB-REM`. The code is valid for 15 minutes and renews itself.
2. On a computer or phone, go to **Infoscherm › Schermen**. Under **📺 Gekoppelde schermen** (paired screens) enter the code, give the screen a name (for example *Tv hal* or *Waiting room*) and choose the locations.
3. Click **🔗 Scherm koppelen** (pair screen). Within a few seconds the screen shows the infoscreen. It stays paired, also after the screen restarts.

![A screen shows its pairing code](../images/scherm-koppelcode.png)

The list shows for each paired screen its locations, whether it is **🟢 Online** (fetched data in the last 12 minutes), when it was last seen and what kind of player it runs on. Per screen you choose the **Huisstijl** (house style) and (in the full edition) **Vandaag jarig** and **BHV aanwezig**; then click **Opslaan** (save). **✏️ Bewerken** (edit) changes the name and locations, **👁️ Voorbeeld** (preview) shows what the screen shows and **🔌 Ontkoppelen** (unpair) removes the screen: it then shows a new pairing code.

![Paired screens on the Schermen tab](../images/infoscherm-apparaten.png)

Someone with the permission *Schermen* can pair screens for their own locations and only sees the paired screens of those locations.

> **Tip** — Put the screen's browser in full screen (F11 or the player's kiosk mode) and set it to open `scherm.php` at start-up. A paired screen then carries on by itself after a power cut.

### Which player?

Any device with a modern browser can be a screen. What works well:

| Player | Good for | Note |
|---|---|---|
| **Raspberry Pi 4 or 5** with Raspberry Pi OS | fixed screens, cheap and silent | set up once, see below |
| **Fire TV Stick or Android TV box** with Fully Kiosk Browser | TVs in a hall or waiting room | Fully Kiosk is a third-party app (with a paid Plus version) |
| **Mini PC with Windows** and Microsoft Edge | also when it must run a check-in kiosk | more expensive, Windows updates |
| **A smart TV's own browser** | trying things out | usually does not start by itself and sometimes closes after a while |

On every player use the address `https://<your-domain>/scherm.php`. After pairing, the player remembers the screen, so nothing has to be entered again after a restart.

**Raspberry Pi** (Raspberry Pi OS with desktop, Pi 3 or newer with at least 1 GB of memory):

1. In *Preferences › Raspberry Pi Configuration* (or with `sudo raspi-config` under *Display Options*) turn **Screen Blanking** off, so the picture does not go black.
2. Open a terminal and create the start-up file: `nano ~/.config/labwc/autostart`
3. Put this line in it (with your own domain) and save:
   `chromium --kiosk --noerrdialogs --disable-infobars https://<your-domain>/scherm.php &`
   On an older version the browser is called `chromium-browser`.
4. Restart the Pi. Chromium opens full screen with the pairing code.

**Fire TV Stick or Android TV box:** install *Fully Kiosk Browser* (on a Fire TV from the APK file on fully-kiosk.com). Under *Web Content Settings* enter the address of `scherm.php` as **Start URL** and turn **Launch on Boot** on. If a YouTube or Vimeo video does not play on a Fire TV, set **Graphics Acceleration Mode** to *None* under *Advanced Web Settings*.

**Windows with Edge:** make a shortcut with the target
`"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe" --kiosk https://<your-domain>/scherm.php --edge-kiosk-type=fullscreen --no-first-run`
and put it in the *Startup* folder (Windows key + R, `shell:startup`). Let Windows sign in automatically and turn sleep and the screen saver off.

### Without internet

A paired screen carries on when the internet drops for a while. It shows the last messages, posters, photos and logo it fetched; the screen's browser keeps them. At the bottom it then says **Geen verbinding — laatst bijgewerkt** (no connection, last updated) with the time. YouTube and Vimeo videos are skipped while there is no internet; an uploaded video plays as usual. After a restart without internet, too, the screen starts with the last known content. As soon as the connection is back, the screen fetches the new content within a minute.

### Opening hours

Under **🕘 Openingstijden** (opening hours) you set the times per weekday for each location, for example `8:00-17:30` (empty = closed all day). Tick **Aan** (on) to use them; **ma → vr** copies Monday's times to the whole working week. Outside the opening hours a screen shows a quiet black picture with the clock and the logo: the screen does not burn in and loads nothing. A screen with more locations is on as long as one of its locations is open; a location without opening hours is always on. Under **Organisatie** you set the times for screens for all locations. A kiosk with staff cards does not take part, so checking in and out always works.

![Opening hours per location](../images/infoscherm-openingstijden.png)

![A screen outside the opening hours](../images/infoscherm-rustbeeld.png)

### Screen accounts

A screen account (TV, kiosk or tablet) is a user account. On the **Schermen** tab you see the **locations** of each account and choose what its screen shows: **Google Slides**, **Infoscherm** or **Slides + infoscherm** (the presentation large, with the weather, notices and the news ticker around it). The same choice is also on the user's *Presentatie* tab.

**What a screen shows is decided by the locations of the account** (Gebruikers › Features › *Zichtbare locaties*, set by the administrator). With no location ticked it says **🌐 Alle locaties** and the screen shows everything. Someone with the permission *Schermen* only sees the screens of their own locations and cannot change their locations.

| | Screen with 1 location | More locations (e.g. a multi-purpose building or a kiosk for several locations) | 🌐 All locations |
|---|---|---|---|
| Messages, news, agenda | of that location + what is for all locations | of all its locations together + what is for all locations | everything |
| Emergency responders, birthdays | that location | all its locations together | everyone |
| Weather | weather place of that location, otherwise the general one | the first of its locations with its own weather place | the general one |
| House style | of the location, otherwise the organisation | the organisation, or choose one | the organisation, or choose |

A **kiosk** with staff cards for several locations always shows the content of all its locations on the infoscreen, also when one location is chosen on the kiosk.

In the column **Infoscherm** you choose per screen the **Huisstijl** (*Automatisch* (automatic), *Organisatie* (organisation) or a location with its own house style) and under **Inhoud** (content) *Alles van de locaties* (everything of its locations) or a [playlist](#playlists). Under **Onderdelen** (parts) you choose per screen for **Nieuwsdia's** (news slides), **Weerdia** (weather slide), **Agendadia** (agenda slide), **Nieuwsbalk** (ticker), **Vandaag jarig** (birthdays) and **BHV aanwezig** (emergency responders): **Standaard** (follows the setting under Weergave), **Aan** (on) or **Uit** (off). For example, the screen in the school shows birthdays and the screen of the childcare does not, or the canteen shows only its own playlist without news. Parts that differ from the standard are shown open. You choose the same for a paired screen. A screen always shows only the birthdays and emergency responders of its own locations. An account without ticked locations sees all locations, so always tick the location(s) for a screen in a building.

**👁️ Voorbeeld** (preview) next to an account opens, in a new window, exactly what that screen shows: the messages, news, weather and emergency responders of that account's locations. For a screen with Google Slides only, **👁️ Slides** opens the presentation. The preview shows the saved choice, so save first after a change.

![The Schermen tab with a preview button per screen](../images/infoscherm-schermen.png)

- **On a touch screen with staff cards** the infoscreen appears after the set time without touches (checkbox *Automatisch tonen*). A touch closes it.
- **A screen account that only shows the infoscreen** (a TV in the hall): preferably pair the screen with a code (see above). With an account: log in on that screen with the screen account, tick *Blijf ingelogd* (stay logged in) and open `infoscherm.php`. With a kiosk token the screen opens by itself, also after a restart: add `&page=infoscherm` to the token URL. The tab shows the full addresses.

The infoscreen fetches new data every 5 minutes, keeps showing the last data during a short internet outage and reloads itself after an update.

> **Updating news and weather** — News and weather are updated every 15 minutes, as soon as a screen asks for data. With the cron job `cron/cron_infoscreen.php` (see [Scheduled tasks](#scheduled-tasks)) a screen never has to wait for it.

# Media

**🖼️ Media** (dashboard, group *Systeem Configuratie*, or the *Media* tab of the infoscreen) shows every uploaded file: message images, logos, staff photos and profile photos. Each file shows its size, who uploaded it and when, which locations it is for and **where it is used**, with a link to the message, logo or staff member.

![Media with the storage per location](../images/media-beheer.png)

- **Who sees what** — someone with the infoscreen permission *Berichten* or *Huisstijl* sees the images and logos of their own locations. Staff photos are only shown to administrators (admin, SuperAdmin and employee managers), profile photos only to admins, the SuperAdmin and user managers.
- **Storage per location** — infoscreen images and logos count for the location where they are shown. A file for all locations counts for the *Organisatie* (organisation). Every location has **1 GB** by default. The **SuperAdmin** changes this under **⚙️ Opslaglimieten** (storage limits): the default for all locations and an own limit per location. Keep your hosting package in mind: all locations together cannot use more than there is. Staff and profile photos are small and do not count.
- **Full?** — from 80% the bar turns orange and the dashboard shows a notice. When the limit is reached, nothing more can be uploaded for that location. Everything already there stays on the screens.
- **Smaller on upload** — infoscreen images are scaled down to at most 1920 pixels, logos to 1200 and photos to 500. A photo from a phone (often 4 to 8 MB) becomes a few hundred kB.

## Cleaning up unused files

A file that is **in use** cannot be deleted: first change the message, logo or staff member. The file is then *Niet in gebruik* (not in use) and gets a **🗑️ Verwijderen** (delete) button. When files are no longer used anywhere, Media shows at the top how many there are. **Bekijken en opruimen** (view and clean up) shows the list. Untick what you want to keep and click **Aangevinkte bestanden verwijderen** (delete ticked files). Deleting is permanent and always asks for confirmation first. A file uploaded less than 10 minutes ago is never offered.

![Cleaning up unused files](../images/media-opruimen.png)

When you replace a profile photo, a staff photo or a logo, PeopleDisplay deletes the old one right away, when nothing else uses it. A deleted staff member keeps their photo, because you can restore them.

# Scheduled tasks

Some tasks run at fixed times through cron jobs: everybody OUT at 23:00, checking out visitors, deleting old visitor data, resetting expired statuses and updating the infoscreen. Under **Automatische taken** (scheduled tasks) on the dashboard (group *Systeem Configuratie*, only with the permission *System configuration*) you see per task when it should run, the command for the hosting panel and the web link for [cron-job.org](https://cron-job.org).

![Scheduled tasks with the key and the links](../images/automatische-taken.png)

- **Sleutel van deze installatie** (this installation's key) — a web link only works with this secret key. Every installation has its own key; it is not in the code. **Tonen** (show) shows it, **Kopiëren** (copy) copies it. **Nieuwe sleutel maken** (new key) makes a new one (the old links stop working; update them in cron-job.org).
- **Moving from version 2.5 or older** — up to 2.5 every installation used the same, public key. It keeps working for 30 days after the update, so your cron jobs keep running. As long as a cron job uses the old key, the dashboard shows a warning. Replace the links in cron-job.org with the ones on this page and then click **Oude sleutel nu uitzetten** (switch off the old key now).

# Online users

**Online Gebruikers** shows who is logged in right now, on which device, with which browser, from which IP address and for how long.

![Online users](../images/online-gebruikers.png)

- **Online** = active in the last minute, **Idle** = no activity for over 1 minute, **Away** = over 5 minutes.
- **Uitloggen** (log out) ends a session remotely, for example for a lost tablet. The user sees a notice within seconds and is taken to the login screen. They can simply log in again afterwards.
- This page is for administrators with the right **Gebruikers beheren** (manage users). You can only log out users who are not above you (an admin cannot log out a SuperAdmin) and not yourself.
- The IP address is the address as PeopleDisplay sees it. Someone who does nothing for a quarter of an hour drops out of the list but stays logged in; looking at the list never logs anyone out.
- Sessions that were last active more than 30 days ago are removed automatically.

# Audit log

The **Audit Log** records who changed what, with time, old and new value, who did it and from which IP address and device. It contains:

- staff members added, edited (per field), deleted or restored, and CSV imports;
- **status changes** (IN, OUT, sub-buttons and location), including those through Wi-Fi check-in and the badge scanner. For Wi-Fi the logged-in user appears under **Door** (by);
- users created, changed (role, active, permissions, 2FA), deleted, password changes (never the password itself) and users logged out by an administrator;
- locations and departments added, changed (including IP details) or deleted.

![The audit log, filtered on status changes](../images/audit-log.png)

Filter by action, period and name, staff number or user name. The counters at the top follow the chosen period and search. **Exporteer (CSV)** downloads the filtered rows (at most 20,000) for Excel. **MIGRATION** rows are the automatic database checks; there is one per version.

**Retention:** status changes are kept for 90 days, all other rows for 2 years. After that they are deleted automatically (by the daily task *Automatisch verwijderen* and now and then while the admin area is used).

# Licence

**Licentiebeheer** (licence management) shows which plan is active, for which domain, how much you use and which features are available.

![Licence management](../images/licentie.png)

- **Starter** is free and works without a licence key: up to 10 staff members, 1 location and 3 users. Visitor management, kiosk mode, bulk actions and the audit log are in the paid plans.
- **Nieuwe Licentie Activeren** (activate new licence) — enter a licence key (format `PDIS-…`). The licence is bound to this installation's domain.
- **Licentie Deactiveren** (deactivate licence) — releases the binding, for example before moving. Starter limits then apply until you activate again. Only an Admin or SuperAdmin sees this button, and you have to confirm the question first. It is a button (not a link), so no other website or clicked link can do it for you.
- **Continuity key** (Unlimited and Corporate) — with this key your licence keeps working after moving to another domain or hosting, even without help from peopledisplay.nl. Keep it somewhere safe. You redeem it via `activate_license.php` on the new environment.

Current plans and prices are on [peopledisplay.nl](https://peopledisplay.nl).

# Backup

A SuperAdmin, or an Admin with the right **Back-up**, can download a backup as a ZIP file under **Backup aanmaken**. Every backup is written to the **Audit log** (who, which type and how large).

![Creating a backup](../images/backup.png)

- **Database only** — all tables and data as a `.sql` file.
- **Bestanden only** (files only) — all program files (without `tmp/`, `logs/` and `install/`). Uploaded infoscreen videos (`uploads/media/`) are left out on purpose: they are large and only stay for a short time.
- **Volledige backup** (full backup, recommended) — database and files, with restore instructions. Use it to move PeopleDisplay to another server.

A full backup of a large installation can take 1 to 3 minutes. Do not close the window before the download starts. Restoring a backup is described in the Installation Guide and in the file `HERSTEL_INSTRUCTIES.txt` inside the full backup.

> **Keep a backup safe.** It holds all data, the keys in `data/` and the database password. Do not put the ZIP file on a shared drive or in an email, and delete it when you no longer need it.

# Updates

PeopleDisplay checks for new versions itself. When one is available, a notice appears at the top of the dashboard with the version number and the main changes.

1. Click **Wat is nieuw?** (what's new) for all changes.
2. Click **Update downloaden** (download update). You get a small ZIP file with only the changed files.
3. Unzip it and upload its contents by FTP to your PeopleDisplay folder, overwriting the existing files. Your settings, photos and data stay in place.
4. Open the admin dashboard. Any database changes are applied automatically.

You always install an update yourself by FTP, as above; PeopleDisplay does not download or overwrite files itself (the old self-installer was removed in 2.24.2).

The cross hides the notice until the next version. Open screens and installed apps load the new version by themselves within a few minutes.

# Frequently asked questions

**A staff member does not appear on a particular user's screen.**
Check that user's *Features* tab → *Zichtbare Locaties* and *Zichtbare Afdelingen*, and the staff member's location and *Zichtbaar op locaties*.

**I can no longer add staff, locations or users.**
You have reached your plan's limit. See **Licentiebeheer** for your usage.

**Extra statuses are not reset automatically.**
That is done by cron jobs. Check under **Automatische taken** (scheduled tasks) that they are set up and that the links have the right key.

**After coming back to the app the card or list stays empty.**
This version retries by itself and reloads once if needed. If it is still empty, tap the text **Laatst ververst om …** (last refreshed at) at the bottom of the screen five times quickly on that device. The **diagnostic log** opens, with the latest start-up events (which request, which answer, how long). Tap **Kopieer** (copy) and send the text to the helpdesk. **Wissen** clears the log and **Sluiten** closes it.

**How do I reset a user's password?**
Open the user with ✏️, enter a new password on the *Account* tab and click **Opslaan**.

**A user lost their phone and has no recovery codes left.**
Open the user with ✏️ and click **🔄 2FA resetten (telefoon kwijt)**. After that the person can log in with just the password and sets up 2FA again. See *Two-step verification (2FA)*.

**I cannot get in myself because of 2FA.**
Create an empty file `twofa_uit.txt` in the root folder of the site via FTP. Log in with your password, reset 2FA and delete the file again.

**The code from the app does not work.**
Usually the phone's clock is off: switch on automatic time. In Google Authenticator that is *Settings → Time correction for codes → Sync now*. If the app holds two accounts with almost the same name (from an earlier attempt), use the one that belongs to the current QR code and delete the old one.

**How do I move PeopleDisplay to another hosting provider?**
Make a full backup and restore it on the new hosting with `restore.php` (see the Installation Guide). With an Unlimited or Corporate licence, redeem your continuity key afterwards.
