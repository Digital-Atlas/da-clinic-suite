# Digital Atlas Clinic Suite — Changelog

**Current Version:** 3.6.0

---

### [v3.6.0] - Map: MapLibre loads only when the map is about to be seen
* **Lazy-loaded map:** MapLibre (`maplibre-gl.js` and `.css`, about 340 KB with its tiles, sprites and fonts, and ~550 ms of main-thread work) is no longer enqueued at page load. `assets/map.js` now loads it itself when a map comes within 800px of the viewport, then builds the map as before. A map at the bottom of a page (Gainesville homepage, ~4,800px down) no longer affects load time or Lighthouse TBT; a map already on screen, or reached through an anchor link, loads at once.
* **No dependency on performance plugins:** maps were only deferred where FlyingPress "delay JS" happened to catch MapLibre (Gainesville Contact, but not the homepage). That setting is no longer needed for the map and can be removed from FlyingPress's delay list.
* `map.js` is now enqueued with the `defer` strategy and no longer depends on the `dacs-maplibre` handles, which stay registered. If `maplibregl` is already on the page (enqueued by a theme or another plugin), the maps are built straight away as before. `map.css` no longer depends on the MapLibre stylesheet.
* The MapLibre URLs are passed to the script as `dacsMapAssets` (from `DACS_MAPLIBRE_BASE`).

### [v3.5.1] - Fix: location links counted as booking clicks
* **Only real booking links are tagged:** 3.5.0 treated every location's Booking Page URL as a booking link. Many sites set that field to the location's own page (Seacoast: `/location/dover-nh/` and four more), so menu items, location cards and footer links all got `dacs-cta-book-appointment` and their clicks would have counted as bookings. A Booking Page URL now counts only when it points to another site (an external scheduler). Booking pages on the site itself are still tagged through the standard paths (`/schedule-appointment`, `/book-appointment` …), and Phreesia URLs are unchanged.
* Clicks recorded under `da_book_appointment_click` on a 3.5.0 site may include location-link clicks.

### [v3.5.0] - New module: CTA Tracking
* **Booking links tagged for Freshpaint:** a new CTA Tracking module adds the class `dacs-cta-book-appointment` (plus `data-dacs-cta="book_appointment"`) to every link that points to a booking page, so one Freshpaint event with the selector `.dacs-cta-book-appointment` tracks booking clicks on every site, whatever its booking URL. Freshpaint records only class, id and href, which is why the selector uses the class and not the data attribute.
* **What counts as a booking link:** each location's Booking Page URL and Phreesia URL, the global Phreesia URL, and the standard paths `/schedule-appointment`, `/schedule-an-appointment`, `/book-appointment`, `/book-an-appointment`, `/request-appointment`, `/request-an-appointment`, `/book-online`. A Booking Page URL that is just the homepage is ignored, so it can't tag every internal link. ZocDoc links are not tagged.
* **Placement:** each tagged link also gets `dacs-cta-at-{top-bar|header|mobile-menu|footer|content}` and `data-dacs-placement`, worked out from the UiCore header, top bar, mobile drawer and footer.
* **Header menus added after load** (sticky headers, mobile drawers) are tagged as they appear, and a click is tagged before Freshpaint reads it.
* Sends nothing itself and loads one small deferred script (`assets/tracking.js`). On by default, with its own switch under **Clinic Settings → Modules**. Filter `dacs_cta_rules` to add CTAs, URLs or CSS selectors.
* **Freshpaint setup per site:** create a Click event named `da_book_appointment_click` with CSS selector `.dacs-cta-book-appointment` and turn on Google Analytics 4 (Proxy) for it.

### [v3.4.2] - Schema: procedure follow-up and sources
* **Procedure pages now output `followup` and `sameAs`:** the Procedure Follow-Up and Source of Truth fields were saved but never printed. The procedure entity now includes them, the same way condition pages already print Source of Truth.
* No other changes.

### [v3.4.1] - Reviews: say what blocked the API
* **Clear errors when a firewall answers:** a refusal that isn't the API's own JSON (an HTML 403 from a firewall or CDN in front of forefrontdermatology.com) showed only `http_403: HTTP 403`. The Reviews tab and Sync now notice now report who answered (`server`, Cloudflare `cf-ray`, page title) and this server's outbound IP, which is what Forefront needs to allow the site. The API's own refusals (`invalid_api_key`, `rate_limited` …) are reported as before.
* The outbound IP is looked up only after a blocked request, at most once an hour, through `https://www.cloudflare.com/cdn-cgi/trace`.
* A blocked request is handled like a key problem: the sync stops and changes nothing, so stored reviews keep showing.

### [v3.4.0] - New module: Reviews (replaces FFD Location Reviews Sync)
* **Forefront Reviews API (partner v1):** Google reviews come from `https://forefrontdermatology.com/api/partner/v1`, which replaces the retired `/wp-json/ep/v1` endpoints. Calls are server-side only, and the key lives in **Clinic Settings → Reviews** or `DACS_REVIEWS_API_KEY` in wp-config.php.
* **Local copy, daily sync:** reviews are stored in their own table (`{prefix}dacs_reviews`), keyed on Google's review id. Each listing is loaded once by cursor, then a daily WP-Cron run applies `/reviews/changes`, which picks up edited reviews and deletes ones Google removed. Duplicate registry entries are de-duplicated on `canonical_listing_id`. A missing or expired key changes nothing, so the stored reviews stay up until it's fixed.
* **Every review counted:** rating-only reviews (no text) are now stored and counted, so the average and "Based on N reviews" match Google. The old plugin dropped them, which is why its counts were low. **Hide Rating-Only Reviews** leaves them out of the list but not out of the totals. The list is newest first. It used to be sorted by rating.
* **Provider mapping:** new **Reviews Subject** field on provider posts (e.g. `provider:157`). **Sync now** fills empty ones by matching names against the API's provider list, and only fills a match that is unambiguous. Any subject works on any page: `[clinic_reviews subject="clinic:496"]`.
* **Same shortcodes and markup:** `[clinic_reviews]` and `[clinic_review_summary]` keep their names, `ffd-*` classes and look. Load More uses a public read-only REST route (`/wp-json/dacs/v1/reviews`) instead of admin-ajax with a nonce, so it keeps working on cached pages. No jQuery.
* **Schema in JSON-LD:** the old microdata (a second, separate `Physician` entity) is gone. `aggregateRating` and the latest reviews with text are added to the provider's existing `IndividualPhysician` node. Needs the Schema module. New filter `dacs_schema_provider` (node, post ID). Reviews filters: `dacs_reviews_subjects`, `dacs_reviews_schema_count`, `dacs_reviews_author_name`, action `dacs_reviews_synced`.
* **Old plugin data removal:** once the old plugin is inactive, the Reviews tab shows what it left behind (its `clinic_review` posts and their meta, `ffd_agg_stats_*` totals, cached shortcode HTML, its daily sync). **Delete old review data** removes all of it after a confirmation. New reviews are not affected.
* **Shortcode reference** on the Reviews tab.
* **Off by default.** While the old plugin is active the module stays paused. Modules can now set a default (`'default' => false`).

### [v3.3.2] - Fix: Zoom Level ignored on maps with several locations
* **Zoom Level now applies to multi-location maps:** with two or more locations, the map fits all markers in view but capped that fit at zoom 14, whatever Zoom Level was set to. Offices next door to each other (Gainesville's 114 and 120 NW 76th Dr, about 30 m apart) showed as one pin even at Zoom Level 20. The cap is now the Zoom Level setting itself.
* Sites with Zoom Level 14 or lower see no change. Single-location maps and Focus are unchanged.

### [v3.3.1] - Security fix: UiCore save-styles cleanup bypass
* **Cleanup now runs whatever the route's letter case:** WordPress matches REST routes case-insensitively, so the widened permission check on UiCore's save-styles endpoint also applied to requests like `/uicore-blocks/v1/Save-Styles`. The `<`-stripping that makes that permission safe compared the route exactly, so a mixed-case request skipped it and a Contributor could store `</style><script>` in a post's styles. The route is now lowercased before the comparison.
* Only affects sites with UiCore Blocks active. No settings change.

### [v3.3.0] - New module: User Privacy
* **Login names hidden from visitors:** WordPress publishes every author's login name through the REST API user list (`/wp-json/wp/v2/users`), `?author=N` redirects and oEmbed responses, which hands attackers half of each login. The new User Privacy module blocks the user list for anyone who can't edit posts (401), redirects `?author=` lookups to the homepage, and removes the author name and URL from oEmbed. `/author/<slug>/` archives are left alone.
* **Editors and connectors unaffected:** logged-in users with `edit_posts` keep the user list, so the block editor's author picker works. Application-password requests (MCP connectors) authenticate first and keep access when their user can edit posts.
* On by default, with its own switch under **Clinic Settings → Modules**. Filters: `dacs_privacy_can_view_users`, `dacs_privacy_block_rest_users`, `dacs_privacy_block_author_scan`, `dacs_privacy_strip_oembed_author`.

### [v3.2.15] - Provider credentials output in full
* **Credential category and issuer:** each provider's Educational Occupational Credential rows saved a Credential Category (degree, certification, fellowship) and Recognized By organizations (type, name, sameAs), but the schema only printed the credential name. Each credential now carries `credentialCategory` and a `recognizedBy` list (`EducationalOrganization` or `Organization`, with `sameAs` when set). Rows without a name are skipped.
* New filter `dacs_schema_provider_credential` (node, ACF row, post ID) to adjust a credential before output.

### [v3.2.14] - Fix: page jumps when UiCore template styles load late
* **Breakpoint CSS loads with the page:** UiCore Blocks prints each post's mobile, tablet and desktop stylesheets as `media="print"` and switches them on after the first paint. The main post also gets inline critical CSS, but Theme Builder templates (headers, footers, single-post layouts) don't, so their layout rules arrived late and the page jumped when they applied (Radiance service pages: CLS 0.24 mobile, 0.49 desktop). These stylesheets now print with their real media query, so only the one for the current screen size is fetched before rendering. They are 1–10 KB each.
* Sites without UiCore Blocks are unaffected. Turn off with `add_filter( 'dacs_uicore_sync_breakpoint_css', '__return_false' );`.

### [v3.2.13] - Fix: map stays blank when MapLibre loads late
* **Waits for MapLibre instead of giving up:** `map.js` built the map only if MapLibre was already loaded when it ran, and quietly did nothing otherwise. Performance and consent plugins (FlyingPress "delay JS", WP Rocket, OneTrust auto-blocking) can re-inject MapLibre async or hold it until the visitor interacts, so on some loads, often on phones, the map area stayed empty with no error. The script now listens for MapLibre's script to finish loading and builds the map then, however late it arrives.
* **Each map builds once:** a map that's already built is skipped, so a second trigger can't draw it twice.

### [v3.2.12] - Self-scheduling widget loads lazily
* **Lazy-loaded Phreesia iframe:** the widget's iframe was `loading="eager"`, so the full Phreesia app loaded during the first paint even when the widget sat far down the page (on the NDDA homepage it's ~4,800px down). It now defaults to `loading="lazy"`; browsers still load it straight away when it's on screen.
* **`loading` shortcode attribute:** `[phreesia_widget loading="eager"]` keeps the old behaviour for pages where the widget is at the top. Site-wide default via the `dacs_scheduling_iframe_loading` filter.
* The 8-second spinner fallback now starts when a lazy widget nears the viewport instead of at page load.

### [v3.2.11] - Insurance output as insurance, not payment methods
* **No more `paymentAccepted` for insurers:** the Accepted Insurance list was printed on each office as `paymentAccepted`, which schema.org defines as payment methods (cash, credit card, financing), not insurance plans. Each insurer is now an `additionalProperty` on the office: a `PropertyValue` named "Accepted insurance" with the plan name as its value. `paymentAccepted` is no longer output.

### [v3.2.10] - Fix: practice organization missing when Yoast has no logo
* **Checks for Yoast's Organization, not just its graph:** Yoast leaves its Organization out of the graph when the site representation has a company name but no logo. 3.2.9 only checked that Yoast's graph was printed, so the practice node was still missing and `worksFor`, `provider`, `publisher` and `parentOrganization` still pointed at an `#organization` that wasn't on the page. The fallback now prints the practice node unless Yoast's graph actually contains it. New helper `dacs_yoast_org_printed()` (filter: `dacs_yoast_org_printed`).

### [v3.2.9] - Fix: no practice or blog schema when Yoast's Schema Framework is off
* **Practice organization always on the page:** with Yoast active and set to a company, Clinic Suite assumed Yoast was printing its Organization and only enriched it. When Yoast's Schema Framework was switched off, nothing printed it, so the practice node (logo, Global sameAs, Parent Organization, departments) was missing and every `worksFor`, `provider`, `publisher` and `parentOrganization` reference pointed at an `#organization` that wasn't on the page. Clinic Suite now checks whether Yoast actually printed its graph and, if not, prints the practice node itself with the same `@id`.
* **Blog schema without Yoast's graph:** the blog module's own WebPage + BlogPosting graph was skipped whenever Yoast was installed, even with its schema output off, so posts had no schema at all. It now prints whenever Yoast's graph isn't on the page.
* New helper `dacs_yoast_graph_printed()` (filter: `dacs_yoast_graph_printed`). With Yoast's Schema Framework on, output is unchanged.

### [v3.2.8] - Fix: single-location practices keep their address on the homepage
* **Single-location practices:** 3.2.7 stopped printing the primary office on the homepage. For a practice with only one location and no page linked to it, that left the address, hours and coordinates out of the schema entirely. When there is exactly one location, the homepage prints its `MedicalClinic` again, under the practice organization. Multi-location practices are unchanged: each office appears on its own page.

### [v3.2.7] - One practice, equal offices
* **The practice is one organization:** Yoast's Organization (`#organization`) is now the practice. Clinic Suite enriches it as a `MedicalOrganization` with the Practice Logo, Global sameAs links (merged with Yoast's), the primary location's phone as the main number, every location's Area Served, the Parent Organization, and every office as a `department`. On the homepage it also lists the Team providers as `employee`. Without Yoast's Organization, the plugin prints the same node itself. Replaces 3.2.6's name-matching merge, which only worked when the primary location had the same name as Yoast's Organization. Filters: `dacs_organization_id`, `dacs_schema_organization_type`, `dacs_schema_organization`.
* **Every office is equal:** each location, including the one marked primary, is a `MedicalClinic` at `home#fragment` with its own address, hours, phone and page URL, and the practice as `parentOrganization`. The homepage no longer prints the primary office as if it were the whole business. "Is Primary Location?" now only picks the practice's main phone number.
* **Providers work for the practice:** `worksFor` on Team pages, treatment pages, blog authors and the employee list now points at the organization, not the primary office.
* **New "Practices at" field on Team posts** (side panel): tick the offices a provider regularly works at. Physicians get `practicesAt`, everyone else `workLocation` (the schema.org property for a Person). Leave it blank when a provider's offices change often; they are then linked to the practice only, never to a guessed office. Choices come from Clinic Settings → Locations and are stored by fragment, so reordering locations is safe (renaming a fragment is not). Filter: `dacs_provider_locations`.
* **Insurance and price range stay on the offices:** `paymentAccepted` and `priceRange` are local-business properties, so they sit on each location, not the organization. Global sameAs moves from the locations to the organization.
* **Blog author names** use the Provider name field, like everywhere else.
* `dacs_primary_clinic_id()` still exists for custom code and now returns the organization @id.

### [v3.2.6] - Clinic schema: one local business, not two organisations
* **One entity for the clinic:** when Yoast's Organization has the same name as the primary clinic, the clinic now uses Yoast's `@id`, so the two merge into one business. Before, the clinic named Yoast's Organization (itself) as its `parentOrganization`. When the names differ, Yoast's Organization is still the parent. Filter: `dacs_primary_clinic_id`.
* **Parent group setting:** new **Parent Organization** and **Parent Organization URL** fields under Clinic Settings → Global Schema Defaults (for example "Forefront Dermatology"). When filled in, the primary clinic gets that group as `parentOrganization`.
* **`MedicalClinic` for the primary clinic:** it was `MedicalOrganization`, which isn't a local business type, so search engines could ignore its address, coordinates, opening hours and payment details. `MedicalClinic` is both a medical organisation and a local business. Treatment, provider and blog references use the same type. Filter: `dacs_schema_clinic_type`.
* **Settings that were never output:** Price Range now outputs as `priceRange` and a location's Area Served as `areaServed`. The clinic also gets `url` (the homepage, or a satellite's first linked page) and `image` (the logo).
* **Cleaner values:** US phone numbers are output as `+1-502-339-2922` (the field itself, and what visitors see, is unchanged). Coordinates are numbers, not text. `medicalSpecialty` uses schema.org's `Dermatology` value.
* **Provider names:** staff lists, treatment pages and provider pages use the **Provider name** field (for example "Michelle Hannigan, APRN"), falling back to the page title.

### [v3.2.5] - Fix: editors can't save posts on UiCore Blocks sites (temporary)
* **Editors and authors can save again:** UiCore Blocks saves each post's CSS through its own REST route just before the block editor saves the post, and that route only allows administrators. For everyone else every save failed ("Failed to update UiCore Blocks Assets." / "Publishing failed. Sorry, you are not allowed to do that."), including drafts and posts with no UiCore blocks. Clinic Suite now also allows that route for users who can edit the post (or `edit_theme_options` for widget areas). UiCore's own check is unchanged for everything else.
* **No markup through CSS:** for users without `unfiltered_html`, `<` is removed from the CSS and font data and preload image URLs are sanitised before UiCore stores them, because UiCore prints that CSS unescaped.
* Temporary until UiCore fixes the check upstream (`includes/uicore-compat.php`). Does nothing on sites without UiCore Blocks. Turn off per site with `add_filter( 'dacs_uicore_save_styles_fix', '__return_false' );`.

### [v3.2.4] - Fix: service pages crashing on sites without treatment categories
* **No more critical error on treatment pages:** on sites whose treatments have no `treatment-category` taxonomy (for example Radiance, which uses a `services` post type), the Schema module crashed every treatment page with "There has been a critical error". It now treats those pages as having no condition/procedure category and outputs the page schema as normal.

### [v3.2.3] - Blog author detection
* **Bylines found more reliably:** the Blog Schema module now recognises "By …" with a capital B (most recent posts), a "Dr." before the name, middle initials ("Nnenna G. Agim"), short names and nicknames ("Becca Marcus", "Coco Lowenfield"), one-letter typos ("Jennifer Houk"), "Q&A with …", and posts that simply open with the provider's name. Before, only a lowercase "by" matched, so many posts fell back to the clinic as author.
* A match still needs the surname plus a given name or nickname (or "Dr."), so ordinary sentences such as "caused by …" don't pick a provider. A post's **Written by** field always wins.

### [v3.2.2] - Works with each site's own post types
* **Condition / procedure fields on any treatment post type:** the EEAT field groups now attach to `treatment`, `services` and `service`, the same types the schema already covered. Before, they attached to one type only (`treatment` unless a site set `dacs_treatment_post_type`), so on sites like Seacoast (`service`) the fields vanished from the editor and the schema had nothing to read. Relationship fields that point at treatments list whichever of those types the site has. New filter: `dacs_treatment_post_types` (array). The old `dacs_treatment_post_type` filter still works and narrows the list to the one type it returns.
* **Display on Pages accepts location posts:** a location's "Display on Pages" field lists pages plus any `location`, `locations`, `clinic` or `clinics` post type the site has, so sites with a location post type can link their location pages (and those links survive saving Clinic Settings). Filter: `dacs_location_page_post_types`.

### [v3.2.1] - Schema links up with Yoast
* **One page entity, not two:** the treatment page's `MedicalWebPage` now has the page URL as its `@id`, the same ID as Yoast's WebPage, so the two merge instead of appearing as separate pages.
* **Team pages:** the bare `MedicalWebPage` (no ID) is now a `ProfilePage` with the page URL as its `@id` and the provider as its `mainEntity`.
* **Clinic → Yoast Organization:** when Yoast outputs an Organization, the primary clinic gets it as `parentOrganization`, so the homepage no longer has two unrelated organisations. Filter: `dacs_yoast_organization_id` (return null to turn this off).
* **Fragment fix:** location fragments are normalised to `#name`, so a fragment saved as `/#orlando-clinic` no longer produces a `//#orlando-clinic` @id. Applies to the schema and blog modules.
* Tip: in Yoast, set **Settings → Content types → Treatments → Schema → Page type** to "Medical Web Page" and **Team** to "Profile Page" so both plugins name the page type the same way.

### [v3.2.0] - Blog Schema
* **New Blog Schema module** (Clinic Settings → Modules, on by default). Blog posts get a `BlogPosting` whose author is a Team provider instead of the WordPress user. The author comes from the new **Written by** field, or else the provider named in a "by …" byline near the top of the post, or else the clinic.
* **Medical review:** the new **Medically reviewed by** and **Review date** fields add `reviewedBy` and `lastReviewed` to the post's WebPage. Nothing is added unless a reviewer is set.
* **Works with Yoast SEO:** the module edits Yoast's schema graph rather than adding a second one. It changes Article to BlogPosting, points the author at the provider, and removes the WordPress user's Person node. Without Yoast it prints its own WebPage + BlogPosting graph.
* **Clinic providers:** the primary clinic entity now lists the Team providers as `employee` (Person / IndividualPhysician with name, job title, profile URL and `worksFor`).
* Filters: `dacs_blog_post_types`, `dacs_provider_post_type`, `dacs_blog_author`, `dacs_blog_reviewer`, `dacs_schema_clinic_employees`.

### [v3.1.0] - Updates from GitHub
* **Auto-updates:** the plugin now checks GitHub Releases for `Digital-Atlas/da-clinic-suite` (Plugin Update Checker v5.6, bundled in `lib/`). WordPress shows "Update available" like any other plugin and installs the release's `da-clinic-suite.zip`.
* **wp-config options:** `DACS_UPDATE_REPO` (use a different repo), `DACS_GITHUB_TOKEN` (needed only if the repo is private), `DACS_DISABLE_UPDATES` (opt a site out).
* **Release automation:** pushing a `v*` tag runs a GitHub Action. It checks that the tag matches the plugin version, lints the PHP, builds the zip and publishes the release.
* **Cache busting:** asset URLs include each file's modification time, so changed CSS and JS reach visitors straight after an update.

### [v3.0.0] - Clinic Suite
* **Three plugins merged:** Dermatology EEAT Master Authority Schema (v2.8), Freshpaint Map Shortcode + Admin (v2.1) and Phreesia Self-Scheduling Widget (v2.4) are now one plugin, `da-clinic-suite`.
* **Clinic Settings:** "Clinic Schema" is renamed "Clinic Settings" (same page slug). It has new Modules, Self-Scheduling and HIPAA Map tabs, with Enable / Disable switches for Schema, HIPAA Map and Self-Scheduling.
* **Shared locations:** the map now builds its markers from the Locations rows: name, address, phone, hours (grouped, e.g. "Mon, Tue, Thu: 7:30 AM – 4:30 PM"), coordinates and a new Booking Page URL. The separate Freshpaint marker list is retired. Locations can also have their own Phreesia URL (`[phreesia_widget location="2"]`).
* **Legacy-plugin guard:** a module stays paused, with a notice, while its old plugin is active.
* **Migration:** the old map settings move across, and the old markers are matched to locations. Markers with no matching location are listed in a notice.
* **ACF fields bundled:** `acf-fields.json` (with the new location fields) and the suite's own settings now load from the plugin as local field groups.
* **Map fixes:** the marker colour now applies (it was coerced to 0). Zoom on click and marker colour now save. The map no longer errors when the location list is off. Popup content is rendered as text, not HTML. Several maps can sit on one page. The stacked layout works on mobile. The location list is keyboard-accessible.
* **Scheduling fixes:** jQuery is no longer required. Scripts and styles load only on pages with a widget (before, they loaded site-wide). Several widgets can sit on one page, and Phreesia messages are matched to the widget that sent them. The spinner always clears. UTM pass-through and dataLayer events are unchanged.
* **Functions renamed:** schema functions now use the `dacs_` prefix (they were `gd_`), so the suite and the old plugin can be installed side by side.

---

## Earlier history (Dermatology EEAT Master Authority Schema)

### [v2.8] - IndividualPhysician & Provider Authority Fields
* **IndividualPhysician:** schema.org v24 redefined `Physician` as a MedicalOrganization (a doctor's office). Providers with `provider_type` = Physician now output `["Person","IndividualPhysician"]`. The ACF value is unchanged, so existing data needs no edits. Applies to Team pages, treatment `provider` entries, and condition `reviewedBy`.
* **practicesAt:** IndividualPhysician providers now link to the primary clinic `@id` through `practicesAt`, alongside `worksFor`.
* **Provider Authority Fields:** Team pages now output the stored ACF fields `knowsAbout` (one per line from `knows_about`), `memberOf` (Organization with optional `sameAs`), `affiliation` (Organization), and `sameAs` (from `provider_profiles_sameas`).
* **Entity Linking:** Treatment `provider` entries and condition `reviewedBy` now carry the provider's `#provider` `@id`, so they resolve to the same entity as the Team page.
* **@id Fix:** The clinic and location `@id`s now use `trailingslashit(get_home_url())`, giving `https://site.com/#main-clinic` instead of `https://site.com#main-clinic`.

### [v2.7] - Empty Value Suppression
* **Recursive Pruning:** Added `gd_schema_prune()`, which runs on every JSON-LD block before output. It strips `null`, empty and whitespace-only strings, and empty arrays at any depth, and removes nodes left with only `@type` (e.g. an empty credential or PostalAddress). `false` and `0` are kept, so `isAcceptingNewPatients: false` still renders.
* **Unified Output:** All three blocks (Treatment, Team, Location) now print through `gd_print_schema()`, which skips the `<script>` tag entirely if nothing is left.
* **Location Guards:** `address` is left out when street, city, state and zip are all blank, so a country-only address no longer renders. `geo` renders only when both latitude and longitude are set.
* **Array Fix:** Lists filtered with `array_filter` (`alternateName`, `sameAs`, `paymentAccepted`) are re-indexed, so they now render as JSON arrays instead of objects.
* **Team @type:** The duplicate `["Person","Person"]` is collapsed to one entry when `provider_type` is Person.

### [v2.6] - Relational Codes & SNOMED Expansion
* **Fork A (Procedures) Code Injection:** Added a loop to pull `icd-10` and `snowmed` values from the `codes` repeater directly into the `$procedure_entity` node.
* **Fork B (Conditions) Main Post Fix:** Resolved an oversight where the main condition page was skipping its own clinical codes. It now correctly pulls `icd-10` and `snowmed` from the `codes` repeater on the parent post.
* **Sub-Type SNOMED Support:** Updated the relational `sub_types` loop to extract `snowmed` codes in addition to `icd-10` from child condition pages.

### [v2.5] - Procedure Condition Simplification
* **Repeater Refactoring:** Streamlined the `medical_conditions_repeater` inside Fork A to only process `internal_condition` sub-fields (Post Objects). Removed deprecated legacy array logic.
* **Manual Condition Input:** Introduced support for the new `medical_conditions_outside_objects` textarea field in Fork A. The script now automatically separates line breaks into individual `MedicalCondition` nodes containing `name` and `relevantSpecialty`.
* **Preservation Guarantee:** Ensured zero alterations to the core `MedicalWebPage` wrapper, provider loops, and satellite clinic injections.

### [v2.4] - The Relational Hub Upgrade
* **Dynamic Sub-Types:** Rebuilt Fork B (Conditions) to act as a "Hub." Added a loop to process the `sub_types` ACF relationship field, allowing parent conditions (e.g., Skin Cancer) to dynamically extract and list child conditions (e.g., Melanoma) within its `differentialDiagnosis` array.
* **Bidirectional Code Extraction:** Programmed the hub to reach into child posts and pull their specific `icd-10` codes to strengthen the parent page's clinical authority.
* **Strict Schema Domains:** Ensured properties align strictly with Schema.org domains (e.g., grouping `MedicalCode` under `MedicalCondition` nodes rather than forcing them into procedures) to pass the Google Rich Results validator.
* **Restoration:** Confirmed the preservation of all legacy V2.3 features, including Anatomy mapping, Symptoms, Causes, Shared Providers, and Team/Satellite Clinic generation.

### [v2.3] - Base E-E-A-T Architecture
* Established the core `MedicalWebPage` and `mainEntity` JSON-LD structure.
* Implemented multi-location discovery and primary clinic logic.
* Added standard `MedicalProcedure` and `MedicalCondition` forks.
* Integrated the Shared Providers logic to link `Physician` nodes with NPIs to their respective treatments and clinics.