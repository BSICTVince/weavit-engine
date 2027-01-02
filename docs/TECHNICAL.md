# Weavit Engine: technical documentation

Version 0.1.77 (2 January 2027). Update this file whenever a module, hook, shortcode, option or starter site is added or changed.
How to use and set up each module: see `MODULES.md`. This file covers what exists and how it is put together.

## 1. What it is

One WordPress plugin shared by every Weavit site (Bookkeeping On The Go, About Business Bookkeeping). The plugin holds the features. Each theme holds the look and that site's own content. Needs WordPress 6.5 and PHP 8.0. Updates come from GitHub tags, not wordpress.org.

## 2. Modules (Weavit > Modules)

Each feature is a module with an on/off switch. The list is `bootg_module_registry()` in `inc/admin-menu.php`; choices are saved in the option `bootg_enabled_modules`. Check one with `bootg_module_enabled( 'id' )`.

| Module | ID | Default | Main file | What it does |
|---|---|---|---|---|
| Services, Integrations, Team Members, Guides | `service`, `integration`, `team_member`, `guide` | on | `inc/cpts.php`, `inc/meta-boxes.php` | Post types with their own detail fields |
| Testimonials | `testimonial` | on | `inc/cpts.php`, `inc/testimonial-embeds.php` | Single reviews or embedded widgets |
| Downloads | `downloads` | on | `inc/downloads.php` | Upload a file once, get a link and shortcode |
| Page Designer | `page-designer` | on | `inc/components.php` | Registers a theme's own blocks, adds a Component tab |
| Calculators | `calculators` | on | `inc/calculators.php`, `inc/calculators-desk.php` | 16 calculators, in the old or new design (section 5) |
| Topics Catalog | `topics-catalog` | on | `inc/topics-catalog.php` | Shared content planning library kept on GitHub |
| Forms | `forms` | on | `inc/forms/`, `inc/recaptcha.php` | Form builder, entries, notices, reCAPTCHA |
| SMTP | `smtp` | on | `inc/smtp-settings.php` | Sends email through your own provider |
| SEO Tools | `seo-tools` | on | `inc/seo-tools.php`, `inc/redirects*.php`, `inc/htaccess-editor.php` | Redirects and .htaccess |
| SEO Meta Fields | `seo-meta` | on | `inc/seo-meta.php` | Title, description, keywords and noindex per page |
| Cache Tools | `cache-tools` | on | `inc/cache-tools.php` | One place to clear all caches |
| Image Optimizer | `image-optimizer` | off | `inc/image-optimizer.php` | Serves big images as WebP |
| SEO Suite | `seo-suite` | off | `inc/seo-suite.php`, `seo-schema`, `seo-llms`, `seo-indexnow`, `seo-404`, `seo-analyser` | Titles, share cards, schema, sitemap, llms.txt, IndexNow, 404 monitor, analyser |
| Draft Preview Links | `public-preview` | off | `inc/public-preview.php` | 24-hour links to drafts |
| AI Bridge | `ai-bridge` | off (on if already used) | `inc/ai-bridge/` | Lets AI tools read and edit the site with revocable access |
| Google Reviews | `google-reviews` | off | `inc/google-reviews.php`, `inc/google-reviews-admin.php`, `assets/*/greviews-admin.*` | Review widgets with shortcodes, reviews by hand or from Google, overview, weekly check |
| Analytics | `analytics` | off | `inc/analytics.php` | Google Tag Manager and form success events |
| Snippets | `snippets` | off | `inc/snippets.php` | PHP, HTML, CSS and JS snippets with conditions |
| **Weavit Fields** | `fields` | off | `inc/fields-loader.php`, `inc/fields/` | Custom fields, flexible content, options pages (section 4) |
| **Classic Editor** | `classic-editor` | off | `inc/classic-editor.php` | Classic editor instead of blocks (section 6) |
| Opening Hours | `opening-hours` | on | `inc/opening-hours.php` | Weekly hours and closure periods |
| Newsletter Broadcast | `newsletter-broadcast` | off | `inc/newsletter-broadcast.php` | Emails subscribers when a post goes live |

Always there, no switch: Site Options (`inc/site-options.php`), Email Templates (`inc/email-templates.php`), Newsletter confirmation and Mailchimp (`inc/newsletter-confirm.php`, `inc/newsletter-mailchimp.php`), Starter Sites, updates.

**Rule for new modules:** anything visitors would notice starts off (`'default' => false`), so an update never changes a live site by itself. When Forms is off, `inc/module-stubs.php` supplies empty versions of its functions so themes do not crash.

## 3. Folder structure

```
weavit-engine.php        Version, constants, loads every file in inc/
inc/                     One file (or folder) per feature
  admin-menu.php         Module list, Weavit menu, Modules and Starter Sites pages
  menu-groups.php        Fly-out menus: Forms, SEO, Bookkeeping, Weavit Fields
  editor-panel.php       Weavit side panel in the block editor
  classic-editor.php     Classic Editor module, and the same fields as a box in the classic editor
  importer.php           Helpers that create content from a theme's JSON files
  github-installer.php   Installs a theme or plugin from a GitHub tag
  updates.php            Update checks against GitHub tags
  fields/                Weavit Fields code (GPL copy of ACF PRO; licence inside)
  forms/  ai-bridge/     Larger features
assets/css, assets/js    Styles and scripts
assets/data/             calculators-desk.json: calculators and toolkits
assets/calculator-files/ 25 Excel templates (19 in use), sent only after sign-up
docs/                    MODULES.md, TECHNICAL.md
lib/                     Plugin Update Checker
```

Constants: `WEAVIT_ENGINE_VERSION`, `WEAVIT_ENGINE_DIR`, `WEAVIT_ENGINE_URI`. Older functions start with `bootg_`, newer ones with `weavit_`. Both are in use by live themes, so do not rename them.

## 4. Weavit Fields

- Menu: **Weavit > Weavit Fields**, and **Weavit Fields** in the main admin menu. Screens: Field Groups, Post Types, Taxonomies, Options Pages, Tools.
- Works like ACF PRO, with the same functions (`get_field()`, `have_rows()`) and the same storage. Field types include Repeater, Flexible Content, Gallery and Clone.
- Off by default, so sites not built for it (such as ABB) load none of its files.
- Only one copy can run. If ACF, ACF PRO, Secure Custom Fields or the separate Weavit Fields plugin is active, the built-in copy stands aside. `WEAVIT_FIELDS_BUNDLED` is defined when the built-in copy is running.
- Themes keep their field groups as JSON in `acf-json/`, so they travel with the theme.

## 5. Calculators

- Code, sums, email gate and Excel files are all in the plugin.
- A theme gets the new design with `add_theme_support( 'weavit-calculators-desk' )`. Without it, the site keeps the old design. ABB is unchanged.
- Shortcodes: `[weavit_calculators]`, `[bootg_calculators_widget]`, `[bootg_calculators_index]`. Single calculators have their own `/calculators/<name>/` address.
- Download gate: `POST /wp-json/weavit/v1/calculator-download` needs a name, a valid email and newsletter consent (10 tries an hour). It saves a newsletter entry and returns a signed pass that lasts 180 days. `/?weavit_calc_file=<file>&pass=<pass>` sends the file.
- `assets/calculator-files/.htaccess` blocks direct links on Apache and LiteSpeed. Nginx ignores that file and needs its own rule. The files can also be downloaded from GitHub while the repo is public.
- Another set of files: filter `weavit_calculator_files_dir`.

## 6. Editors

- Files add tabs with the filter `weavit_editor_panel_tabs`: `array( 'label' => '', 'fields' => array( meta_key => array( 'label', 'type', 'help' ) ) )`. Types: text, textarea, url, checkbox. Register the key with `register_post_meta()` so it is cleaned on save.
- Block editor: tabs show in the Weavit side panel. Classic editor: the same fields show in a "Weavit" box under the text. Both save to the same place.
- Turn on the classic editor in Weavit > Modules > Classic Editor.

## 7. Starter Sites (Weavit > Starter Sites)

| ID | Theme folder | GitHub repo |
|---|---|---|
| `bootg` | `bookkeeping-on-the-go` | BSICTVince/bookkeeping-on-the-go |
| `botg-gsap` | `botg-gsap` | BSICTVince/botg_gsap_wp_theme |
| `abb` | `abb-rebrand` | BSICTVince/abb-rebrand |

Cards come from `weavit_starter_site_catalog()`. Import installs the theme from its newest GitHub tag (the repo needs at least one tag), switches to it, then runs the theme's steps one by one. A theme adds its steps with the filter `weavit_starter_sites` and runs them with `weavit_starter_site_run_step`. Every step must skip what already exists.

Private repos: when `WEAVIT_GITHUB_TOKEN` is defined in `wp-config.php`, it is sent with requests to `https://api.github.com/repos/BSICTVince/` and nowhere else.

## 8. What a theme provides

- `add_theme_support( 'weavit-engine' )`, and `'weavit-calculators-desk'` for the new calculators.
- Templates for the post types it shows, menus, styles, and its starting content as JSON.
- Its details through `bootg_default_options` and `weavit_seo_defaults`. Anything saved in Site Options wins.

BOTG GSAP theme: `acf-json/` (field groups), `content/` (starting content), `content/starter/` (starter import), `inc/starter.php` (import steps), `inc/importer.php` (fills fields), `template-parts/sections/` (parent blocks), `template-parts/blocks/` (child blocks), `inc/updates.php` (update notices from the theme repo's version tags, using the plugin's update checker).

Per page code in that theme: `inc/page-code.php`, fields `page_css` and `page_js` (group `group_botg_css`), and `service_css`, `service_js` and so on in Theme options for list pages. Printed inline on that page only; JavaScript runs after GSAP and the theme scripts. An empty box falls back to `content/css/{page}.css` and `content/js/{page}.js`. Once a box is filled, theme updates do not change it. Editing needs the `edit_css` permission. Use `wp_slash()` when saving code with `update_field()`, or backslashes are lost.

BOTG GSAP and Google Reviews: `botg_google_reviews()` in `inc/helpers.php` prints the `[weavit_google_reviews]` grid. The Client stories section shows typed stories first, then Google reviews, then published Testimonials. The Testimonials page shows Google reviews above the published Testimonials. With the module off or not connected, nothing from Google shows.

BOTG GSAP homepage: the Clarity Check invitation is the `clarity_teaser` section.

## 9. Reference

**Post types:** `service`, `integration`, `testimonial`, `team_member`, `guide`, `bootg_calculator`, `weavit_download`, `bootg_form`, `bootg_form_entry`, `bootg_redirect`. The 404 monitor has its own database table.

**Shortcodes:** the calculators above, `[weavit_download]`, `[weavit_google_reviews]`, `[weavit_snippet]`, `[bootg_testimonial]`, and one per form (shown in the form builder).

**REST addresses** (`/wp-json/`): `weavit/v1/calculator-download`, `weavit/v1/form-entries`, `weavit/v1/public-preview/<id>` (also `abb/v1/public-preview/<id>`), `ai-bridge/v1/mcp` and `ai-bridge/v1/oauth/*`.

**Options:** `bootg_enabled_modules`, `bootg_theme_options` (Site Options), `bootg_smtp_settings`, `bootg_smtp_error_log`, `bootg_recaptcha_settings`, `bootg_topics_github_settings`, `bootg_imported_topics`, `weavit_gtm_id`, `weavit_cache_settings`, `weavit_email_templates`, `weavit_email_layout`, `weavit_email_notify_to`, `weavit_google_reviews_settings`, `weavit_image_optimizer`, `weavit_newsletter_settings`, `weavit_mailchimp`, `weavit_opening_hours`, `weavit_seo_settings`, `weavit_seo_audit`, `weavit_indexnow_key`, `weavit_indexnow_log`, `weavit_snippets`, `weavit_snippets_types`, `weavit_snippets_paused`.

**Actions:** `bootg_form_entry_saved` (entry ID, form ID, data), `weavit_newsletter_confirmed`, `weavit_form_success_rendered`, `weavit_cache_purged`, `bootg_form_builder_after_settings`, `weavit_site_options_page`.

**Filters most used by themes:** `bootg_default_options`, `bootg_site_options_tabs`, `bootg_form_success_message`, `weavit_form_submit_class`, `weavit_render_form_fields`, `weavit_menu_groups`, `weavit_editor_panel_tabs`, `weavit_starter_sites`, `weavit_starter_site_run_step`, `weavit_calculator_files_dir`, `weavit_default_author`, `weavit_default_publisher`, `weavit_author_post_types`, `weavit_seo_defaults`, `weavit_schema_graph`, `weavit_llms_sections`, `weavit_newsletter_form_slug`, `weavit_autoreply_form_slugs`, `weavit_gtm_id`, `weavit_bookkeeping_pages`. To list every hook: search `inc/` for `apply_filters(` and `do_action(`.

## 10. Releasing

Test locally, push a branch, merge by pull request, tag `vX.Y.Z`, back up the live site, then update. Full steps are in `MODULES.md` under Releasing.
