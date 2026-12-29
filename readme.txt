=== ejames Channel Sync for Homey ===
Contributors: ejames87
Donate link: https://github.com/ejames17/channel-sync-for-homey
Tags: homey, sync, beds24, channel-manager, booking
Requires at least: 6.0
Requires PHP: 8.0
Tested up to: 7.1
Stable tag: 1.1.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automate your property rates, sync availability, and connect Beds24 & PMS channels directly with the Homey Booking Theme.

== Description ==

**ejames Channel Sync for Homey** is a high-integrity, modular synchronization engine designed to bridge the gap between Favethemes' popular **Homey WordPress Booking Theme** and leading Property Management Systems (PMS) or Channel Managers, starting with **Beds24**.

For vacation rental owners, boutique hotels, and multi-property managers, manual price updates are a thing of the past. ejames Channel Sync for Homey automatically fetches your latest daily pricing structures from Beds24 and overlays them right on your front-end calendar grids, ensures checkout breakdown transparency, and syncs nightly base rate defaults in the background.

Have a bug to report or a feature request? Please submit it to our [Public GitHub Repository](https://github.com/ejames17/channel-sync-for-homey/issues).

=== Community Voting & Premium Roadmap ===
We are actively planning expansions! Support for other major Property Management Systems (Guesty, OwnerRez, Hostaway, Cloudbeds, etc.) and other premium WordPress vacation booking themes will be coming soon as a paid/premium upgrade. 

Help shape our development by voting on what we build next:
* **Vote for Next PMS/Channel Integration:** [Beds24, Guesty, OwnerRez, Hostaway, Cloudbeds Discussion](https://github.com/ejames17/channel-sync-for-homey/discussions/1)
* **Vote for Next WordPress Booking Theme Support:** [Homey, RealHomes, Houzez, Traveler Discussion](https://github.com/ejames17/channel-sync-for-homey/discussions/2)

=== Key Features ===
* **Beds24 V2 API Integration:** Robust connection utilizing Beds24's secure, modern REST V2 API with automatic self-healing token refresh sequences.
* **Real-time Bidirectional Reservation Sync:** Pushes direct website bookings, guest details, and financial/invoice items directly to Beds24, while listening for incoming channel reservations.
* **Event-Driven Webhook Receiver:** Exposes a secure REST endpoint (`POST /wp-json/channel-sync-homey/v1/beds24-webhook`) with idempotency protection for Beds24's dual 'new' and 'confirmed' status dispatches, preventing circular sync loops.
* **Smart Homey iCal Replacement:** Automatically clears native scheduled iCal cron jobs and disables the front-end/admin iCal buttons and modals with an explanatory tooltip.
* **Fuzzy Autocompletion:** Instantly matches your WordPress Homey listings with external Beds24 properties and rooms.
* **Dynamic Header Pricing:** Shows a "From $XX" label based on your lowest/first available nightly rate on page load.
* **Date Range Recalculation:** Instantly displays the true average nightly rate inside the booking widget header as soon as dates are selected.
* **Transparent Breakdown Dropdowns:** Appends a slide-toggle daily pricing detail grid directly inside checkout summary panels.
* **Flexible Schedules:** Configure WP-Cron background fetch intervals (12 Hours, Daily, Weekly, Monthly) with a single click.
* **Manual Force Trigger:** Execute instant, real-time rate synchronizations on-demand with a visual ajax progress indicator.
* **Developer Friendly & Modular:** Extensible, driver-based adapter design ready for future channel managers and WordPress themes.

== External Services ==

This plugin connects to Beds24, an external Property Management System (PMS) and channel manager, to retrieve pricing, availability, and configuration rules, and push direct website bookings.

* **What data is sent:** To authenticate, query, and synchronize reservations, the plugin transmits credentials (including dynamic OAuth access/refresh tokens, API Invite Codes, or permanent long-life access tokens), Property IDs, Room IDs, and confirmed guest booking details (guest name, contact email, phone number, reservation dates, and invoice item breakdowns).
* **When is it sent:** Data is sent when setting up or verifying the connection in the WordPress admin panel, during manual rate synchronization triggers, automatically via scheduled WP-Cron background operations, when direct bookings/invoices are completed on the website, and received when external channel webhooks are dispatched by Beds24.
* **Why it is needed:** These connection requests are necessary to query current rates and availability dates from your Beds24 dashboard, map them onto local Homey listing posts, push website bookings directly to Beds24, and ingest external bookings in real-time.

For more details on how Beds24 handles data and privacy, please review:
* [Beds24 Terms of Service](https://beds24.com/en/company/eula)
* [Beds24 Privacy Policy](https://beds24.com/en/company/privacypolicy)

== Installation ==

1. Upload the plugin folder `ejames-channel-sync-homey` to the `/wp-content/plugins/` directory, or upload the zip file directly via the WordPress Admin dashboard under `Plugins > Add New`.
2. Activate the plugin.
3. Navigate to **Homey > Channel Sync** (or Settings > Channel Sync) in your WordPress Admin sidebar.
4. Input your Beds24 credentials (invite code or permanent long-life token) and select your active channel.
5. Save settings, map your listing posts, and configure your preferred cron schedule.

== Frequently Asked Questions ==

= Does this plugin require the Homey Theme? =
Yes. This plugin specifically hooks into the custom post types (`homey_listing`, `homey_booking`) and database tables utilized by the Homey Booking WordPress Theme. Support for other themes is planned and you can vote for your favorite theme on our community board.

= Will making API requests slow down my website? =
Not at all. This plugin implements a strict caching and background execution design. Live API requests are handled by background WP-Cron intervals and cached securely in post meta and transients. Website visitors will enjoy lightning-fast load times.

= What happens if the Beds24 API goes offline? =
Homey Channel Sync includes a smart self-healing fallback mechanism. If the live API is unreachable or tokens are invalidated, the plugin serves high-quality cached rates and falls back cleanly without breaking your booking calendar.

== Screenshots ==

1. **Active Channel Selection & Secure Auth:** Seamlessly configure the active channel manager and authenticate using dynamic self-healing tokens or long-life keys.
2. **Listings Mapping Control Center:** Map your published listing posts directly to external Property and Room IDs with automatic fuzzy name matching.
3. **Schedules & Feature Toggles:** Toggle individual modules independently, select scheduled WP-Cron background intervals, or trigger manual overrides.
4. **Interactive Front-End Overlays:** Displays "From $XX/Nightly" defaults, recalculates checkout averages, and appends slide-toggle daily details breakdowns.

== Changelog ==

= 1.0.0 =
* Initial open-source release.
* Support for Beds24 V2 API token exchanges and property fetching.
* Interactive frontend pricing overlays, dynamic widget header updates, and toggleable breakdown box grids.
