# Digital Atlas Clinic Suite

One plugin for Digital Atlas dermatology sites. It replaces four plugins and adds blog author schema and CTA tracking:

| Module | Replaces | Shortcode |
|---|---|---|
| **Schema** | Dermatology EEAT Master Authority Schema v2.8 | — (JSON-LD in `<head>`) |
| **HIPAA Map** | Freshpaint Map Shortcode + Admin v2.1 | `[freshpaint_map]` |
| **Self-Scheduling** | Phreesia Self-Scheduling Widget v2.4 | `[phreesia_widget]` |
| **Blog Schema** | — (new in 3.2) | — (edits Yoast's graph, or prints its own) |
| **User Privacy** | — (new in 3.3) | — (hides login names from visitors) |
| **Reviews** | FFD Location Reviews Sync v3.2 | `[clinic_reviews]`, `[clinic_review_summary]` |
| **CTA Tracking** | — (new in 3.5) | — (adds `dacs-cta-*` classes to booking links for Freshpaint) |

Each module is switched on or off under **Clinic Settings → Modules**. A module that is off loads no code. Its shortcode renders nothing, so pages never show raw shortcode text.

**Requires:** Advanced Custom Fields PRO (options page, repeaters, relationship fields).

## Clinic Settings

* **Modules:** the on/off switches for each module.
* **Self-Scheduling:** global Phreesia URL and the widget's starting height.
* **HIPAA Map:** zoom, zoom on click, marker colour, map height, location list on/off, booking link text.
* **Locations:** one row per clinic: name, phone, address, coordinates, hours, holidays, schema pages, **Booking Page URL**, optional per-location **Phreesia URL**. The schema module and the map both read from these rows, so the details only need entering once.

The Freshpaint environment ID is global (`DACS_FRESHPAINT_ENV_ID` in `da-clinic-suite.php`).

## Shortcodes

```
[freshpaint_map]
[freshpaint_map height="600px" show_cards="false" focus="2" color="#307a99" zoom="12"]
```
`focus` takes a location number (1 = first row) or part of its name.

```
[phreesia_widget]
[phreesia_widget location="2" height="400"]
[phreesia_widget loading="eager"]
```
`location` uses that location's Phreesia URL, falling back to the global one. Several widgets can sit on one page. The iframe is lazy-loaded by default; use `loading="eager"` when the widget is at the top of the page (filter: `dacs_scheduling_iframe_loading`).

## CTA tracking (Freshpaint)

The CTA Tracking module adds the class `dacs-cta-book-appointment` and `data-dacs-cta="book_appointment"` to every booking link: standard paths such as `/schedule-appointment` and `/book-appointment`, the Phreesia URLs, and a location's Booking Page URL when it points to another site (an external scheduler). Booking Page URLs on the site itself are ignored, because they are often the location's own page. Each link also gets `dacs-cta-at-{top-bar|header|mobile-menu|footer|content}`.

In each site's Freshpaint environment, create one event:

* **Name:** `da_book_appointment_click` (the `da_` prefix marks Digital Atlas standard events)
* **Type:** Click
* **CSS selector:** `.dacs-cta-book-appointment`
* **Destinations:** Google Analytics 4 (Proxy) on

Use the class, not the data attribute: Freshpaint records only an element's class, id and href, and its selectors can't match anything else. Filter `dacs_cta_rules` adds CTAs, URLs or selectors.

## Moving a site to the suite

1. Upload and activate **Digital Atlas Clinic Suite**. While an old plugin is still active, the matching module stays paused and a notice says so, so there's no duplicate schema and no shortcode clash.
2. On the first admin page load the suite migrates the old map settings and matches the old map markers to clinic locations. A matched location gets the marker's coordinates if it has none, and the marker's link as its Booking Page URL if it has none. Any marker with no matching location is listed in a notice. The Phreesia URL uses the same field, so nothing moves.
3. Deactivate and delete the three old plugins.
4. Optional: delete the old **Phreesia Connections** options page and field group under ACF. The suite now owns that field.

The old plugins' options are left in place, so reactivating one still works.

## ACF fields

`acf-fields.json` ships with the plugin and is registered as local field groups, so every site gets identical fields on update. Change fields in this file, not in a site's ACF admin, or sites will drift apart. Values are stored by field name, so existing data is kept.

Hooks:
* `dacs_treatment_post_types` (array, default `treatment`, `services`, `service`): post types that get the condition / procedure fields. Types a site doesn't have are ignored.
* `dacs_treatment_post_type` (string): older single-type version of the above. Returning anything other than `treatment` limits the fields to that one type.
* `dacs_location_page_post_types` (array, default `page`, `location`, `locations`, `clinic`, `clinics`): post types a location's "Display on Pages" field can link to.
* `dacs_schema_treatment_post_types` (array, default `treatment`, `service`, `services`): post types that get condition / procedure schema.
* `dacs_module_enabled` (bool, module): force a module on or off in code.
* `dacs_load_acf_json` (bool): set false to manage the JSON groups yourself.
* `dacs_blog_post_types` (array, default `post`): post types that get Blog Schema and the Author & Medical Review fields.
* `dacs_provider_post_type` (string, default `team`): post type that holds providers.
* `dacs_blog_author` / `dacs_blog_reviewer` (int provider ID, post ID): override the detected author or reviewer.
* `dacs_schema_clinic_employees` (bool): set false to leave providers off the clinic entity.
* `dacs_privacy_can_view_users` (bool, default `current_user_can( 'edit_posts' )`): who can still see user data when User Privacy is on.
* `dacs_privacy_block_rest_users` / `dacs_privacy_block_author_scan` / `dacs_privacy_strip_oembed_author` (bool, default true): switch off one part of User Privacy.

## Schema architecture

1. **Procedures:** `MedicalProcedure` with body location, preparation, and the conditions treated.
2. **Conditions:** `MedicalCondition` with codes (ICD-10, SNOMED), epidemiology, risk factors, symptoms and sub-types (`differentialDiagnosis`).
3. **Team:** `Person` + `IndividualPhysician` (physicians) or `Person`, with credentials, education, expertise (`knowsAbout`), memberships, affiliations, profiles (`sameAs`) and NPI. Linked to the clinic through `worksFor` and `practicesAt`.
4. **Clinic / locations:** `MedicalOrganization` (primary) or `MedicalClinic` with address, geo, opening hours, holidays, logo, `sameAs` and accepted insurance (one `additionalProperty` "Accepted insurance" per insurer). The primary clinic lists the Team providers as `employee`.
5. **Blog posts:** `BlogPosting` authored by a provider: the post's **Written by** field, else the provider named in a "by …" byline, else the clinic. **Medically reviewed by** adds `reviewedBy` / `lastReviewed` to the WebPage. With Yoast SEO the module rewrites Yoast's Article into a BlogPosting and drops the WordPress user's Person node, so there is one graph per page.

## Updates and releases

Sites update from **GitHub Releases** on [Digital-Atlas/da-clinic-suite](https://github.com/Digital-Atlas/da-clinic-suite). Install the release zip on a site once by hand. After that, updates appear under **Plugins** like any other plugin, with auto-updates if you turn them on.

**To release a new version:**
1. Make the change and test it on a local site.
2. Bump the version in **both** places in `da-clinic-suite.php`: the `Version:` header and `DACS_VERSION`.
3. Add an entry to `changelog.md`.
4. Commit, then tag and push:
   ```
   git commit -am "v3.1.1: short description"
   git tag v3.1.1
   git push && git push --tags
   ```
5. The **Release** GitHub Action checks that the tag matches the version, lints the PHP, builds `da-clinic-suite.zip` and publishes the release. Sites see the update within about 12 hours, or right away with **Check for updates** on the Plugins screen.

To build the zip locally, run `bin/build.sh`; the zip lands in `dist/da-clinic-suite.zip`.

**wp-config.php options:**
* `define( 'DACS_GITHUB_TOKEN', 'github_pat_…' );`: required only if the repo is made private. Use a fine-grained token with read-only **Contents** access to this one repo.
* `define( 'DACS_DISABLE_UPDATES', true );`: stops a site checking for updates.
* `define( 'DACS_UPDATE_REPO', 'https://github.com/owner/repo/' );`: point a site at a fork.
