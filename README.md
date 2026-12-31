# Channel Sync for Homey

[![E2E & Unit Tests | master (Master)](https://github.com/ejames17/channel-sync-for-homey/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/ejames17/channel-sync-for-homey/actions/workflows/ci.yml?query=branch%3Amaster)
[![E2E & Unit Tests | development (Development)](https://github.com/ejames17/channel-sync-for-homey/actions/workflows/ci.yml/badge.svg?branch=development)](https://github.com/ejames17/channel-sync-for-homey/actions/workflows/ci.yml?query=branch%3Adevelopment)
[![GitHub release (latest by SemVer)](https://img.shields.io/github/v/release/ejames17/channel-sync-for-homey?sort=semver)](https://github.com/ejames17/channel-sync-for-homey/releases)
[![WordPress Plugin Version](https://img.shields.io/badge/version-1.2.0-blue)](https://github.com/ejames17/channel-sync-for-homey)

Seamless channel management, dynamic pricing, and reservation sync engine connecting Beds24 and PMS channels to the Homey WordPress Theme.

**Homey Channel Sync** connects the [Homey Booking WordPress Theme](https://themeforest.net/item/homey-booking-wordpress-theme/23338013) with Property Management Systems (PMS) like Beds24 to enable automated dynamic daily pricing, rate syncs, and real-time reservation management.

Have a bug to report or a feature request? Please submit it to our [Public Bug & Feature Tracker](https://github.com/ejames17/channel-sync-for-homey/issues).

---

## 🗳️ Community Voting & Premium Roadmap

We are actively planning expansions! Support for other major Property Management Systems and other premium WordPress vacation booking themes will be coming soon as a **paid/premium upgrade**. 

Help shape our development by voting on what we build next:
* **🗳️ Vote for Next PMS/Channel Integration:** [Beds24, Guesty, OwnerRez, Hostaway, Cloudbeds Discussion](https://github.com/ejames17/channel-sync-for-homey/discussions/1)
* **🗳️ Vote for Next WordPress Booking Theme Support:** [Homey, RealHomes, Houzez, Traveler Discussion](https://github.com/ejames17/channel-sync-for-homey/discussions/2)

---

## 📸 Screenshots

### 1. Active Channel Selection & Secure Auth
![Channel Selection](screenshots/screenshot-1.png)
*Seamlessly select your active PMS, exchange Invite Codes, and authorize using Beds24's secure REST v2 token handshake.*

### 2. Control Center Listing Mappings
![Listing Mapping](screenshots/screenshot-2.png)
*Map your published WordPress listings directly to external Property and Room IDs with automatic, real-time fuzzy name matching.*

### 3. Schedules, Feature Toggles & Overrides
![Sync Settings](screenshots/screenshot-3.png)
*Configure custom WP-Cron background fetch schedules, activate dynamic price sync features, and run on-demand updates instantly.*

### 4. Interactive Front-End Overlays
![Front-End Overlay](screenshots/screenshot-4.png)
*Renders dynamic pricing grids directly on listing calendars, adjusts widget headers based on selection, and overlays details breakdowns.*

---

## 🚀 Key Features

* **Beds24 V2 API Integration:** Robust connection utilizing Beds24's secure, modern REST V2 API with automatic self-healing token refresh sequences and token scope verification.
* **Real-Time Bidirectional Reservation Sync:**
  * **Direct Website Push (`POST /v2/bookings`):** Immediately pushes confirmed direct website bookings (and agentic commerce reservations) to Beds24 with full Beds24 API v2 guest details (`firstName`, `lastName`, `email`, `phone`, `mobile`, address, `lang`), dates (`arrival`, `departure`), occupancy (`numAdult`, `numChild`), attribution (`refererEditable`, `voucher`), night-by-night daily prices (`rateDescription` + itemized `invoiceItems`), fees, taxes, discounts, captured payments, refunds, `actions.assignBooking`, and structured `infoItems`. Tracks Beds24 `invoiceItem` IDs separately for charges and payments so status confirmations and stay modifications update Beds24 cleanly without ever duplicating invoice charges, and includes an admin **Re-sync to Beds24** button on direct reservation details pages.
  * **Authenticated Beds24 Webhook v2 Receiver (`POST /wp-json/channel-sync-homey/v1/beds24-webhook`):** Ingests real-time external channel bookings, modifications, room transfers, and cancellations with secret-token authentication, double-webhook (`new` → `confirmed`) idempotency, circular echo prevention, forward-looking history preservation, and clean Homey native iCal replacement.
  * **Forward-Looking Pull & Backfill:** Pull existing upcoming Beds24 bookings into Homey on demand and retry any failed outbound pushes from the Sync Configuration dashboard.
  * **Host/Admin Dashboard Badges, Imported Guest Info, Local Timezones & Read-Only Guard:** Displays color-coded Channel & Beds24 Booking ID badges (`Airbnb`, `Booking.com`, `Expedia`, `Vrbo`, `Direct → Beds24`) and guest names directly inside Homey's Reservations list and Details view (populating guest contact info for imported external bookings without editing theme files), persists Beds24's real `bookingTime` formatted in the viewer's local browser timezone, and disables direct-booking actions (Cancel/Refund, Modify Reservation, Delete, Mark as Paid, etc.) both visually and server-side on externally imported Beds24 bookings so they are safely managed in Beds24.
  * **Beds24 Legacy Homey iCal Import Manager (Disable & 1-Click Restore):** Scan mapped Beds24 rooms via `/v2/channels/settings` (`iCalImport`), safely disable only legacy Homey iCal import slots while keeping third-party OTA feeds (e.g. Whimstay, Airbnb, VRBO) strictly untouched, and store an automatic backup snapshot for 1-click restoration anytime. Turning off Bidirectional Reservation Sync or deactivating the plugin automatically restores Homey's native `homey_ical_sync` cron and any backed-up Beds24 Homey iCal import slots.
* **Direct Booking Web Rate Adjustments:** Configure global, Area/City (`listing_city`), Subarea (`listing_area`), and per-listing percentage or fixed discounts/markups with rounding modes (`nearest`, `floor`, `ceil`, `exact`), minimum nightly rate floors, live preview calculators, and optional struck-through raw PMS anchor pricing (`~~$118~~ $94 / night`).
  * **Strict Rule Precedence:** `Per-Listing Override > Subarea (listing_area) > Area / City (listing_city) > Global Default` (with deterministic priority ordering for multi-term listings and explicit exclusion/opt-out support).
  * **Safe Rollback & Extensibility:** Raw upstream PMS rates are always preserved in `_homey_sync_raw_daily_rates` so disabling adjustments and re-syncing cleanly restores original rates. Developers can customize rates via the `homey_channel_sync_adjusted_rate` filter hook.
  * **Promo Code Stacking Awareness:** External coupon/promo code plugins apply on top of the adjusted Homey nightly rate (e.g., a `-20%` web rate adjustment plus a `20%` promo code compounds to a `36%` total discount).
* **Fuzzy Autocompletion:** Instantly matches your WordPress Homey listings with external Beds24 properties and rooms.
* **Dynamic Header Pricing:** Shows a "From $XX" label based on your lowest/first available nightly rate on page load.
* **Date Range Recalculation:** Instantly displays the true average nightly rate inside the booking widget header as soon as dates are selected.
* **Transparent Breakdown Dropdowns:** Appends a slide-toggle daily pricing detail grid directly inside checkout summary panels.
* **Flexible Schedules:** Configure WP-Cron background fetch intervals (12 Hours, Daily, Weekly, Monthly) with a single click.
* **Manual Force Trigger:** Execute instant, real-time rate synchronizations on-demand with a visual ajax progress indicator.
* **Developer Friendly & Modular:** Extensible, driver-based adapter design ready for future channel managers and WordPress themes.

---

## 🛠️ Installation & Development

### Local Plugin Setup
1. Clone this repository into your WordPress local site's plugins directory:
   ```bash
   cd wp-content/plugins/
   git clone https://github.com/ejames17/channel-sync-for-homey.git
   ```
2. Activate the plugin via WordPress Admin dashboard.
3. Configure credentials under **Homey > Channel Sync** in your sidebar.

### Running End-to-End Tests
To guarantee the structural integrity of your changes, we use a robust Playwright-based testing suite that runs on real WordPress environments:
1. Install development dependencies:
   ```bash
   npm install
   ```
2. Run mock API and automated E2E tests:
   ```bash
   npx playwright test
   ```

---

## 🤝 Contributing & Support

We welcome contributions of any size! For bugs or feature requests, please open a GitHub Issue or utilize `/bug` commands inside the CLI.

---

## 📄 License
This project is licensed under **GPLv2 or later** (compatible with the WordPress Core License model).