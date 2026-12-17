=== Zeplanix Flow ===
Contributors: zeplanix, freemius
Tags: quotes, work orders, appointments, booking, field service
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.15.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

From request to quote, appointment, work order and payment: one file per customer job, entered once.

== Description ==

Zeplanix Flow is made for trades and service businesses: installers, technicians, garages, cleaners, gardeners. A customer request on your website becomes a file. From that file you send a quote, plan the appointment, fill in the work order on site and ask for payment, without typing anything twice.

= What you get =

* **Request form** on your website (shortcode), with photos and PDF files, spam protection and a confirmation mail.
* **Files** (one per customer job) with the request, quote, appointments, work order, payments, mails and a history.
* **Customers**: search by name, phone, email or street, filter by label or municipality, and open a customer card with contact details, files, notes, labels and a timeline.
* **Quotes** with options and extras, a link for the customer to read and accept online (with signature), a PDF, a validity date and an automatic reminder.
* **Planning and booking**: services, staff, working hours, absences, closing days, resources and travel time. Online booking form for your customers, waiting list, iCal feed and busy times from an external calendar.
* **Work orders** on site: work done, materials, photos, customer signature, a PDF that is stored and never changes afterwards.
* **Invoicing list**: what is ready to invoice, with an export (CSV) for your accounting software.
* **Payment requests** with a payment page and an EPC QR code (SEPA credit transfer).
* **Maintenance plans**: the next visit is calculated from the last work order, with a reminder for the customer.
* **Customer area**: one secret link per file where your customer sees quotes, appointments, work orders and payments. Can be added to the home screen of a phone.
* **Service cards** with a QR code for the installation at the customer's address, printable as 10 cards or as stickers (8 or 21 per A4 sheet).
* **Today** screen with tasks, **statistics** for the owner, and **import** of existing customers from CSV or Excel.
* Roles for owner, planner and staff member. A staff member only sees their own work and never sees cost prices.
* Personal data export and erasure through the WordPress privacy tools.

The plugin works with MySQL, MariaDB and SQLite. The interface is in English, Dutch, French, German, Spanish and Italian.

= Pro =

Zeplanix Flow Pro is a separate download with a license (sold through Freemius): the workspace for staff on their phone, push notifications, email to tasks, online payments through Mollie and the customer list in the workspace. This free plugin does not contain that code; everything listed above works without it.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install the zip file through Plugins › Add New › Upload.
2. Activate Zeplanix Flow.
3. Open **Zeplanix Flow › Get started** and follow the steps: business details, services, staff and working hours.
4. Put the request form on a page with the shortcode `[zeplanix_flow_request]` and the booking form with `[zeplanix_flow_booking]`.

== Frequently Asked Questions ==

= Does my customer need an account? =

No. Customers use a secret link that they receive by mail. You can renew or revoke that link at any time.

= Where are uploaded photos and PDF files stored? =

In a protected folder inside `wp-content/uploads`, outside the media library. Files are only shown to logged-in users who may see the customer file, or to the customer through their secret link.

= What happens to my data when I delete the plugin? =

Nothing, unless you switch on "Delete all Flow data … when Flow is deleted" under Zeplanix Flow › Settings › Privacy. Then all tables, settings and stored files are removed.

= Does the plugin send data to other services? =

Only for the features you switch on. See "External services" below.

== External services ==

Zeplanix Flow does not contact any outside service by default. The following connections only happen when you configure them:

* **Freemius** (licensing, opt-in). The plugin includes the Freemius SDK. Only if you click "Allow & Continue" on the opt-in screen, it sends your site address, WordPress and PHP version, plugin version, your name and email address to Freemius (`api.freemius.com`) for updates and security notices; you can skip it and nothing is sent. With a Pro license the SDK also checks the license and offers updates. Freemius: [terms](https://freemius.com/terms/), [privacy](https://freemius.com/privacy/).

* **Mollie** (online payments, Pro). When you enter a Mollie API key and a customer pays online, the plugin sends the amount, currency, description, the return and webhook addresses of your site and the chosen language to the Mollie API (`api.mollie.com`), and asks Mollie for the payment status. Mollie: [terms](https://www.mollie.com/legal/user-agreement), [privacy](https://www.mollie.com/legal/privacy).
* **Web push services** (push notifications, Pro). When a staff member allows notifications on their phone, the browser chooses a push service (for example Google Firebase Cloud Messaging, Mozilla Push Service or Apple Push Notification service). The plugin sends an encrypted message (title and short text of the notification) to the address that browser gave; the push service cannot read it. Google: [terms](https://policies.google.com/terms), [privacy](https://policies.google.com/privacy). Mozilla: [terms](https://www.mozilla.org/about/legal/terms/services/), [privacy](https://www.mozilla.org/privacy/firefox/). Apple: [terms](https://www.apple.com/legal/internet-services/terms/site.html), [privacy](https://www.apple.com/legal/privacy/).
* **Your own mailbox** (email to tasks, Pro). When you enter the server, user name and password of a mailbox and switch it on, the plugin connects to that mail server (IMAP over TLS, usually port 993) to read the messages in one folder. It only reads; nothing is sent, moved or deleted on the server. The terms and privacy policy are those of your own mail provider.
* **External calendar** (busy times). When you enter the iCal address of a calendar for a staff member, the plugin downloads that calendar from the address you entered (for example Google Calendar or Outlook) to block busy times. No data is sent, only the address is requested.
* **Links to Google Maps and WhatsApp**. Addresses in work orders and the workspace link to Google Maps; a customer card in the workspace has a WhatsApp link with the customer's phone number. Nothing is sent until someone taps the link. Google: [terms](https://policies.google.com/terms), [privacy](https://policies.google.com/privacy). WhatsApp: [terms](https://www.whatsapp.com/legal/terms-of-service), [privacy](https://www.whatsapp.com/legal/privacy-policy).

== Fonts and other included resources ==

PDF documents use **Noto Sans** (a subset with Latin, Greek and Cyrillic), © Google, licensed under the SIL Open Font License 1.1. The license is included in `assets/fonts/OFL.txt`.

The QR code generator, the PDF writer, the Excel reader and the web push encryption are written for this plugin; no third-party libraries are included.

== Screenshots ==

1. The request form on your website, on a computer and a phone.
2. Online booking with the free times of your team.
3. A quote with options and extras that the customer approves and signs online.
4. A file with the request, the customer, quotes, work orders and the margin per job.
5. All files, with search and a warning for a probable duplicate.
6. Today: quotes without an answer, jobs to plan or invoice and your own tasks.
7. The schedule for your team, with the work order per appointment.
8. A payment request with an EPC QR code for the banking app.
9. The customer page, online booking and a payment request on a phone.

== Changelog ==

= 0.15.5 =
* Security hardening: every form handler now reads only sanitized fields; uploads use the WordPress upload functions.
* The Zeplanix Flow menu no longer sits between the core WordPress menu items.
* Spreadsheet import no longer uses a function that is deprecated in PHP 8.

= 0.15.4 =
* Review requests: every email asking for a review now has a link to stop review requests. The customer confirms with one button; the automation then skips that customer and shows why. On the customer card you can also tick "No review requests". It applies to every customer with the same email address.

= 0.15.3 =
* Tested with WordPress 7.2.
* Fixed: on WordPress 7.2 the booking and quote pages lost the "enable JavaScript" notice and the closing tag of their block, so page content below the shortcode could end up inside the Flow block. WordPress 7.2 sanitizes HTML with the new HTML API, which stops at the noscript element; Flow now sanitizes those blocks separately.

= 0.15.2 =
* Uninstall cleanup now runs through the Freemius SDK (`after_uninstall`) instead of a separate uninstall.php. Behavior is unchanged: data is only erased when "Delete all Flow data … when Flow is deleted" is turned on in Settings › Privacy.

= 0.15.1 =
* Free and Pro are now built from one code base: the free plugin no longer contains the Pro code (workspace, push notifications, email to tasks, Mollie). Pro is unlocked with a license through Freemius.
* After switching from Pro back to the free plugin, existing data stays: payments, devices and imported emails remain visible, can be exported and erased (privacy), and old email text is still cleaned up.
* Security hardening for the WordPress.org review: admin screens and the workspace read values from the address bar only after a security check (nonce). Links in notification emails and push notifications still open the right file, quote, work order or day.
* Customer pages (quote, payment request, work order, customer area, service card, calendar files) now use their own front-end addresses. Links sent with earlier versions no longer work: send a new link from the file.
* Shortcode output is filtered with wp_kses; scripts and styles are loaded through the WordPress API only.

= 0.15.0 =
* Push notifications for staff in the workspace (Pro): new or moved appointments, new bookings, requests and payments. No customer details on the lock screen.
* Email to tasks (Pro): Flow reads one folder of your mailbox (read only) and makes a task of every new email from a customer, on the right file. Automatic replies, newsletters, your own emails and duplicates are skipped.
* Customer area as a light app on the home screen of a phone, with what is still open, call and email buttons and frequently asked questions.
* Get started screen and import of existing customers from CSV or Excel, with a preview per row, resume and undo.
* Customer list and customer card in the management screen, also without Pro.
* A service can need several rooms or pieces of equipment at once (up to 5). When one is out of order, every appointment that still needs it gets a task, and the booking page shows that day as closed.
* Statistics for the owner, and margin per job (internal cost prices that never go to the customer).
* To-do list in the language of the person reading it; "Plan appointment" from an accepted quote chooses the service.
* PDF documents in Polish, Czech, Romanian, Turkish, Croatian, Greek and Russian (Noto Sans); service cards on sticker sheets.
* Translations: French, German, Spanish and Italian next to Dutch, and a separate Belgian Dutch translation (nl_BE).

= 0.14.0 =
* Workspace for staff on the phone, mini CRM, requests and payments in the workspace, EPC QR code on the payment page.

The full list of changes is in `CHANGELOG.md`.

== Upgrade Notice ==

= 0.15.5 =
Security hardening of form handling and uploads. No database or settings change.

= 0.15.4 =
Review request emails get an unsubscribe link. One small database column is added automatically; no settings change.

= 0.15.3 =
Compatibility with WordPress 7.2 (booking and quote pages). No database update; no messages or emails are sent by the update.

= 0.15.2 =
Internal change to the uninstall cleanup (required by Freemius). No database update; no messages or emails are sent by the update.

= 0.15.1 =
Free and Pro from one code base (Pro through a Freemius license) and security hardening. Customer links sent with earlier versions stop working: send a new link. No database update; no messages or emails are sent by the update.

= 0.15.0 =
Database update from 0.14.0 (new tables and columns), done automatically. Existing data stays as it is; no messages or emails are sent by the update.
