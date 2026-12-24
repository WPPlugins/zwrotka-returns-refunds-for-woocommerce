=== Zwrotka – Returns & Refunds for WooCommerce ===
Contributors: webasedi
Tags: returns, refund, one click return, rma, withdrawal
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
WC requires at least: 8.0
WC tested up to: 10.9
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free WooCommerce returns, complaints, refunds, store credit wallet, InPost labels & EU art. 11a withdrawal button.

== Description ==

EU Directive 2023/2673 (art. 11a) requires online stores to provide a clearly labelled withdrawal button — working for guests too — from **19 June 2026**. **Zwrotka** delivers that withdrawal workflow together with a complete WooCommerce returns, refunds, complaints, cancellations, exchanges, and repairs system in one place.

**Zwrotka** is completely free and open source (GPLv2 or later) — every feature below is included out of the box, with no license keys or usage limits. By default, all data stays in your own WordPress database; external requests are made only if you opt in to the InPost Returns API.

= EU Directive 2023/2673 (Art. 11a) & Legal Compliance =

* **Withdrawal button ("Withdraw from contract here")** — Gutenberg block, shortcode, and automatically created page for your menu or footer, with customizable label.
* **Guests & logged-in customers** — guests look up orders by order number and e-mail (rate-limited per IP + e-mail, per IP + order number, and per IP overall, filterable); no account or extra required fields needed for statutory withdrawals.
* **Two-step confirmation & durable-medium e-mail** — summary step prevents accidental clicks/duplicates, followed by an automatic timestamped confirmation e-mail.
* **SHA-256 hash-chained evidence log** — append-only log recording the statement, confirmation copy, manual entries, status changes, refunds, and GDPR anonymisation, with integrity verification and printable view.
* **Model Withdrawal Form (Directive 2011/83/EU, Annex I(B))** — printable statutory form linked from the withdrawal button/form, with an optional link in WooCommerce order e-mails.
* **Deadlines & overrides** — configurable withdrawal period (default 14 days from order, completion, or delivery date), complaint period (730 days), complaint response deadline (14 days), plus per-product and per-category overrides for withdrawal days, voluntary warranty months, and **art. 38 excluded products**.
* **Auto-accept complaints & deadline alerts** — optional auto-accept for new complaints; unpaid withdrawals remain marked overdue even if administratively completed until refunded; optional daily deadline digest scheduled via **Action Scheduler** (with WP-Cron fallback).

= All Request Types, Management & Manual Entry =

* **Five request types** — **Withdrawal**, **Complaint** (statutory non-conformity or voluntary warranty), **Order cancellation** (configurable pre-shipment statuses, default Pending & Processing), **Exchange**, and **Repair**.
* **Full & partial item selection** — customers choose specific products and quantities or the whole order.
* **Manual entry ("Add return")** — record requests received by **e-mail, phone, or in person** with the intake channel logged in the evidence log.
* **Admin request list** — bulk status change, type/status filters, search by request number, **Overdue** view, and one-click CSV export.
* **Partial approval & replacement orders** — approve a subset of items/quantities or create a linked WooCommerce replacement order for exchanges.
* **Order screen meta box** — lists linked requests right on the WooCommerce order edit screen and coordinates with order refunds.

= Form Builder, Exclusions, Visibility & Design =

* **Per-type configuration & 9 field types** — configure fields, policy page links, and rules independently per request type using Text, Text area, Checkbox, Radio, Dropdown, Multiple choice, File upload, Static HTML, and Consent (with labels, descriptions, placeholders, required flags, options, and min/max length).
* **Custom reasons & global exclusions** — editable reason list plus store-wide exclusions for categories, products, payment methods, and user roles.
* **Conditional visibility & availability windows** — filter each request type by customer role (including guests), order status, payment method, products, and categories (**ANY / ALL** matching), with availability limits in hours/days/weeks/months/years and optional single-active-request-per-order mode.
* **Protected file uploads** — configurable file count, MB limit, and allowed extensions; stored in `uploads/wa-zwrotka/` (`.htaccess` on Apache, nginx rule in FAQ), hidden from Media Library for non-managers, served only via authorized/signed endpoints, with automatic orphan cleanup (Action Scheduler / WP-Cron).
* **Layout & live preview** — 3-step wizard (customizable titles) or single-page form, customizable accent colour and border radius, live form preview next to settings, "Get started" checklist, or option to disable plugin CSS.

= Refunds, Store Credit Wallet & Shipping Rules =

* **Four refund methods** — **Original payment gateway** (native WooCommerce refund), **Bank transfer** (IBAN validation), **Store coupon** (configurable expiry), and **Store credit wallet**.
* **Store credit wallet (classic & block checkout)** — atomic ledger with MySQL advisory locks; works in both classic checkout and Cart/Checkout Blocks; shows balance & ledger in My Account; returns credit automatically when an order fails, is cancelled, or is refunded, and re-charges it if a cancelled order is paid later.
* **Shipping, fees & return-cost deduction** — original shipping refund (auto for full-order withdrawals, customer choice, or off), optional order fee refunds, shop vs customer return shipment payer, and optional return shipping cost deduction from withdrawal refunds.
* **Inventory & payout safeguards** — optional auto-restock on goods received, optional "hold refund until goods received" rule, and Enter-key protection preventing accidental payouts.

= InPost Szybkie Zwroty API (Poland) =

* **Direct OAuth2 API** — uses your store's own `client_id`, `client_secret`, and `organization_id` with sandbox mode and daily key health check. Applies to orders shipped to **Poland (`PL`)** with a customer mobile phone number.
* **Code or PDF label** — Paczkomat return code or downloadable PDF label, generated automatically or on demand, with default parcel size (`A`/`B`/`C`), per-request override, and shipping-class exclusions.

= Workflow, Statuses, Self-Service & Developer Tools =

* **12 built-in + unlimited custom statuses** — Registered, New, In review, Accepted, Awaiting shipment, In transit, Received, In repair, Repaired, Completed, Rejected (with formal rejection reasons), and Cancelled, plus custom statuses (label, colour, e-mail toggle, "goods received" flag).
* **My Account & Guest Status Page** — **My Account → Returns** tab (requests, slips, cancellations, wallet), **"Return"** button on **My Account → Orders** and order view, plus signed guest status page (progress, messages, slip, cancel without login).
* **Messaging, QR slip & numbering** — two-way customer replies vs staff-only internal notes; A4 return slip with client-side QR code (encodes request number; HMAC-signed guest link); custom numbering (`{Y}`, `{y}`, `{m}`, `{id}`, `{n}`); shop-only return-rate signal.
* **6 WooCommerce e-mails & 8-step Setup Wizard** — Withdrawal confirmation, Status changed, New request (admin), New message, Return code/label ready, and Daily deadline digest (editable with placeholders); activation auto-creates withdrawal, complaint, cancellation, and status pages and opens the 8-step wizard (**Pages, Form, Return rules, Exclusions, Money, Couriers, Alerts, Appearance**) plus classic/block theme menu notices.
* **Reports, CSV, Builders & API** — 30/90/365-day & custom reports, top returned products (HPOS & legacy), UTF-8 BOM CSV export with formula-injection protection; 3 Gutenberg blocks (`return-form`, `withdrawal-button`, `my-requests`), 4 shortcodes (`[wa_zwrotka_form]`, `[wa_zwrotka_button]`, `[wa_zwrotka_requests]`, `[wa_zwrotka_status]`), Elementor Return Form widget; REST API (`wa-zwrotka/v1`, 4 routes); HPOS, Cart/Checkout Blocks, Multisite, WPML (`wpml-config.xml`), full EN & PL translations, `docs/hooks.md`, template overrides, and `manage_wa_zwrotka` capability.

= Opis w języku polskim (PL) =

**Zwrotka** to w pełni darmowa wtyczka zwrotów, odstąpień od umowy (dyrektywa UE 2023/2673, art. 11a — obowiązkowa od **19 czerwca 2026**), reklamacji, anulowań, wymian i napraw dla WooCommerce. Wszystkie funkcje poniżej są dostępne od razu po instalacji.

* **Odstąpienia (art. 11a) i dowody**: przycisk „Odstąp od umowy tutaj”, formularz dla gości (numer zamówienia + e-mail, limit 5 prób), potwierdzenie e-mail, dziennik dowodowy SHA-256 do wydruku, ustawowy wzór odstąpienia (również jako link w e-mailach zamówień), terminy z wyjątkami per produkt/kategoria (dni odstąpienia, gwarancja, wyłączenia art. 38), auto-akceptacja reklamacji i codzienny raport terminów (Action Scheduler / WP-Cron).
* **Zgłoszenia i panel**: 5 typów zgłoszeń (odstąpienie, reklamacja z niezgodności lub gwarancji, anulowanie, wymiana z zamówieniem zastępczym, naprawa), zwroty częściowe, ręczne dodawanie („Dodaj zwrot” — e-mail, telefon, osobiście), częściowe uwzględnienia, 12 statusów + własne, masowa zmiana statusów, widok „Po terminie” i boks w zamówieniu WooCommerce.
* **Kreator i zwroty środków**: 9 typów pól per rodzaj zgłoszenia, globalne wykluczenia i reguły widoczności (ANY/ALL), chronione załączniki, podgląd na żywo, 4 metody zwrotu (bramka płatności, przelew IBAN, kupon, portfel w klasycznym i blokowym koszyku z automatycznym zwrotem/ponownym pobraniem), koszty wysyłki i potrącenie kosztu odesłania, auto-uzupełnianie stanu.
* **InPost, samoobsługa i integracje**: bezpośrednie InPost Szybkie Zwroty API dla Polski (kod Paczkomatu lub etykieta PDF, gabaryty A/B/C, wymóg tel. komórkowego), Moje konto → Zwroty + przycisk przy zamówieniach, podpisana strona statusu gościa, druk zwrotny A4 z kodem QR, 6 e-maili WooCommerce, automatyczne strony + 8-krokowy kreator, raporty, eksport CSV, REST API, 3 bloki Gutenberga, 4 shortcode'y, widget Elementora, HPOS, WPML, Multisite i RODO.

== Installation ==

= Minimum Requirements =

* WordPress 6.4 or newer
* WooCommerce 8.0 or newer
* PHP 7.4 or newer
* MySQL 5.7+ or MariaDB 10.1+ recommended (for nested advisory locks)

= Automatic Installation =

1. In your WordPress admin panel, go to **Plugins → Add New**.
2. Search for **Zwrotka**, click **Install Now**, and then **Activate**.

= Manual Installation =

1. Upload the `zwrotka-returns-refunds-for-woocommerce` folder to `/wp-content/plugins/` (or upload the plugin ZIP via **Plugins → Add New → Upload Plugin**).
2. Activate the plugin through the **Plugins** screen.

= First-Time Setup =

1. Activating Zwrotka automatically creates the withdrawal, complaint, cancellation, and status pages, and opens the **8-step Setup Wizard** (Pages, Form, Return rules, Exclusions, Money, Couriers, Alerts, Appearance). You can re-run it anytime from **Zwrotka → Settings**.
2. Review or choose your pages in step 1 of the wizard and add the withdrawal page to your main menu or footer.
3. On **nginx**, add the rewrite rule from the FAQ to protect uploaded attachments.

== Frequently Asked Questions ==

= Is Zwrotka completely free? =

Yes. Zwrotka is free and open source (GPLv2 or later). Partial returns, guest forms, complaints, exchanges, repairs, store credit wallet, file uploads, form builder, global exclusions, conditional visibility, custom statuses, InPost Returns API, reports, CSV export, and REST API are all included out of the box.

= Does the plugin make my shop legally compliant with EU Directive 2023/2673? =

No plugin alone can guarantee legal compliance, because you remain responsible for your store terms, texts, and internal processes. Zwrotka provides the technical tools built around EU Directive 2023/2673 (art. 11a) and the model withdrawal form of Directive 2011/83/EU: a clearly labelled withdrawal button usable by guests without creating an account, a two-step confirmation, durable-medium e-mail confirmation, and a hash-chained evidence log.

= Can guest customers submit returns and check request status without an account? =

Yes. Guests find their order by entering the order number and the e-mail address used at checkout (rate-limited per IP + e-mail, per IP + order number, and per IP overall, filterable via hooks). After submitting, they receive a signed status link by e-mail where they can check progress, exchange messages, print the return slip, or cancel an active request without logging in.

= Which order statuses allow cancellation? =

By default, customers can request an order cancellation while the order is in **Pending payment** or **Processing** status. You can customize the allowed order statuses in **Zwrotka → Settings → Return rules**.

= What refund methods are supported, and does store credit work with Checkout Blocks? =

Zwrotka supports four refund methods: original payment gateway (creates a WooCommerce refund; automatic payout depends on your gateway), bank transfer (collects and validates IBAN), WooCommerce store coupon (with optional expiry), and store credit wallet. The store credit wallet integrates with both classic WooCommerce checkout and WooCommerce Cart/Checkout Blocks, uses MySQL advisory locks to prevent double-spending or double-refunds, returns credit automatically if an order fails, is cancelled, or is refunded, and re-charges it if a cancelled order is later paid.

= Does InPost Szybkie Zwroty work outside Poland? =

No. InPost Returns API integration applies to orders shipped to **Poland (`PL`)** and requires a customer mobile phone number on the order (missing phone numbers block label/code generation). Developers can customize the API payload via the `wa_zwrotka_inpost_return_body` filter. If you do not configure InPost API keys in **Zwrotka → Settings → Couriers**, no external requests are ever made.

= What are the server requirements? =

WordPress 6.4+, PHP 7.4+, and WooCommerce 8.0+. MySQL 5.7+ or MariaDB 10.1+ is recommended: refunds and wallet operations use named database locks, and on older servers that hold only one lock per connection the plugin falls back to a single global lock so concurrent operations remain serialized.

= How do I protect uploaded files on nginx? =

Apache reads the `.htaccess` file the plugin creates inside `wp-content/uploads/wa-zwrotka/`. nginx ignores `.htaccess`, so add this rule to your server block and reload nginx:

`location ~* ^/wp-content/uploads/wa-zwrotka/ { deny all; return 403; }`

Uploaded files are served exclusively through the plugin's authorized download endpoint to shop managers and to the customer who owns the request.

= Which shortcodes, blocks, and widgets are available? =

* **Shortcodes**: `[wa_zwrotka_form]` (request form), `[wa_zwrotka_button]` (withdrawal button), `[wa_zwrotka_requests]` (logged-in customer's requests), and `[wa_zwrotka_status]` (guest status page opened from e-mail links).
* **Gutenberg blocks**: Return & complaint form, Withdrawal button, and My requests.
* **Elementor**: Return Form widget (supports limiting to specific request types, such as withdrawals only).

= Why is an unpaid withdrawal still shown as overdue after I marked it Completed? =

Marking a withdrawal as Completed in the admin does not transfer money back to the customer. Because the refund deadline is statutory, the request stays on the **Overdue** list until a refund is actually recorded (gateway refund, coupon, store credit, or recorded bank transfer).

= How do I override plugin templates? =

Copy any file from `wp-content/plugins/zwrotka-returns-refunds-for-woocommerce/templates/` to `your-theme/zwrotka/` keeping the subfolder structure (for example `your-theme/zwrotka/form/form.php`). E-mail templates can be overridden in `your-theme/woocommerce/emails/`. The complete list of hooks, filters, and template variables is documented in `docs/hooks.md`.

= What happens when I uninstall the plugin? =

When **"Delete all data when the plugin is uninstalled"** is **off**, uninstalling removes the plugin's custom capability, transients, user meta notices, and general settings while intentionally keeping your requests, store credit table, custom statuses, form definitions, and request number counters. When **"Delete all data when the plugin is uninstalled"** is **on**, uninstalling purges requests, message comments, plugin order meta (both HPOS and legacy tables), uploaded files, the store credit ledger table, and all plugin options (supported on both single-site and Multisite installations).

== Screenshots ==

1. Customer form, step 1: choose the products and quantities. Works for guests and logged-in customers.
2. Request list with statuses, statutory deadlines, filters, bulk actions and CSV export.
3. Request details with the customer's statement, messages and internal notes.
4. Status change, partial approval, replacement order and refund to the payment method, a coupon or store credit.
5. Complaint form with a reason, description, photos and preferred refund method.
6. Two-step confirmation: the customer checks the request before sending it.
7. My Account: store credit balance and history, request status and messages.
8. Paying with store credit in the block checkout.
9. "Add return" for requests received by e-mail, phone or in person.
10. Printable hash-chained evidence log with an integrity check.
11. Printable return slip with a QR code.
12. Form builder: separate fields, texts, steps and visibility rules for each request type.
13. Setup wizard: 8 guided steps with a live preview.
14. Return rules: periods, deadlines, exclusions and alerts.
15. Form settings: request types, reasons, file uploads and pages.
16. Money: refund methods, coupon validity, delivery costs and restocking.
17. Couriers: InPost return codes and labels, and who pays for the return shipment.
18. Appearance: button label, colour and corners with a live preview.
19. Custom statuses: add your own steps to the return process.
20. Reports: request types, statuses, top reasons, refunded amount and return rate by product.

== Source code ==

Unminified block editor sources are included in `blocks/` alongside `package.json`. Built assets in `build/` are compiled with `@wordpress/scripts` (`npm install && npm run build`).

== Third-party libraries ==

* **qrcode-generator 2.0.4** by Kazuhiko Arase, MIT License, https://github.com/kazuhikoarase/qrcode-generator (`assets/js/qrcode.js`, renders the QR code on the return slip in the browser).
* **Composer autoloader** (`vendor/`), MIT License (PSR-4 class loader only; no third-party PHP runtime packages).

== External services ==

Zwrotka makes **no external API calls by default** and collects **no telemetry**. The only optional external service is the **InPost Returns API** (`https://api.inpost-group.com`, or `https://stage-api.inpost-group.com` in sandbox mode), contacted **only** when you enter your own `client_id`, `client_secret`, and `organization_id`:

* **Auth & health check**: sends OAuth2 credentials to obtain a token (and once daily to verify key validity).
* **Create return**: sends customer name, e-mail, phone, origin country (`PL`), parcel dimensions (`64×38×height` for size A/B/C), and request number to issue a return code or label.
* **Download label**: sends the tracking number to retrieve the PDF.
* **Terms**: https://inpost.pl/regulaminy · **Privacy**: https://terms.inpost-group.com/pl

== Privacy & Data Use Policy ==

* **Local storage by default**: request data (name, e-mail, order, items, reason, comments, messages, protected uploads, and IBAN when bank transfer is chosen) stays in your own WordPress database/filesystem. Only if you explicitly enable and configure the optional InPost Returns API are shipment details sent to InPost (see *External services* above).
* **No telemetry; minimal IP handling**: no analytics or phone-home; the evidence log records no IP addresses. Guest lookup rate-limiting stores short-lived MD5 hashes of IP, IP + e-mail, and IP + order number in transients during the lockout window. The optional return-rate signal is strictly admin-only.
* **GDPR Exporter & Eraser**: integrates with **Tools → Export / Erase Personal Data**. Erasing replaces contact details, IBAN, comments, and custom answers with `[deleted]`, removes uploads, replaces customer messages, and redacts personal details from staff messages. Anonymised withdrawal records and hash-chained evidence logs are retained to prove withdrawals and defend legal claims (GDPR Art. 17(3)(b)/(e)), and the wallet ledger is retained for accounting. Suggested policy text is added to **Settings → Privacy → Policy Guide**.
* **Uninstall**: removes capabilities, transients, notices, and general settings by default (keeping requests, custom statuses, forms, counters, and wallet); full purge (including order meta, message comments, files, and wallet table) runs only when explicitly opted in.

== Changelog ==

= 1.0.1 =
* Fixed: the request screen showed an empty text editor and an "Edit Post" heading above the request details.
* Fixed: the progress line in the setup wizard crossed out the step numbers.
* Fixed: the request details showed the internal name of the refund method instead of its label.

= 1.0.0 =
* Initial release: free WooCommerce returns, complaints, cancellations, exchanges, repairs, and EU Directive 2023/2673 (art. 11a) withdrawal function with SHA-256 hash-chained evidence log.
* Added 9-field form builder, live form preview, global exclusions, conditional visibility rules, per-product/category overrides (withdrawal days, warranty months, art. 38 exclusions), auto-accept complaints, and protected file uploads.
* Added 4 refund methods (payment gateway, bank transfer with IBAN validation, store coupon, and store credit wallet for classic and block checkout with automatic reversal/re-charge), partial approvals, replacement orders, and return shipment cost deduction.
* Added manual request entry (e-mail, phone, in person), 12 built-in + unlimited custom statuses, bulk status updates, Overdue view, 6 WooCommerce e-mails, printable return slip with QR code, and statutory model withdrawal form.
* Added direct InPost Szybkie Zwroty API integration for Poland (return code or PDF label, parcel size A/B/C, daily key check).
* Added automatic page creation, 8-step Setup Wizard, Action Scheduler background jobs, reports, UTF-8 BOM CSV export, REST API (`wa-zwrotka/v1`), 3 Gutenberg blocks, 4 shortcodes, Elementor widget, HPOS & Checkout Blocks compatibility, GDPR exporter/eraser, WPML config, and complete Polish & English translations.

== Upgrade Notice ==

= 1.0.1 =
Fixes the display of the request screen and the setup wizard.

= 1.0.0 =
First public release of Zwrotka — free WooCommerce returns, refunds, complaints, and EU art. 11a withdrawal management.
