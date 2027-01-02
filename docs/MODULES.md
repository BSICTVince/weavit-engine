# Weavit Engine modules

Every feature is a card under **Weavit > Modules**. A togglable module does nothing (no shortcodes, post types,
admin screens, routes or front-end output) until it is ticked and **Save Modules** is pressed.
Forms, SMTP and SEO Tools can now be switched off too. A theme that calls a form function while Forms is off gets empty output, not an error (`inc/module-stubs.php`).

Defaults: modules that existed before a site installed an update default to **on**, so an update never switches off
something a live site uses. Modules that change what the public or outside tools can reach default to **off**.

| Module | Default | What it does |
|---|---|---|
| Services, Integrations, Testimonials, Team Members, Guides | on | Post types with archive/single pages |
| Downloads | on | Upload a file once, get a shortcode and a direct link |
| Page Designer | on | Native blocks (Section, Hero, Button) and a Component tab |
| Calculators | on | 16 business and personal calculators |
| Topics Catalog | on | Shared content-planning library (GitHub-backed) |
| Forms | on (can be turned off) | Form builder, entries, notifications; read-only entry feed for the task tracker |
| SMTP | on (can be turned off) | Outgoing mail through your own SMTP provider |
| SEO Tools | on (can be turned off) | Redirects and .htaccess editing |
| SEO Meta Fields | on | Per-page meta title/description/keywords |
| Cache Tools | on | Cache menu and purge page |
| Image Optimizer | off | Big JPG/PNG served as resized WebP |
| SEO Suite | off | Titles, share cards, schema, sitemap, 404 monitor, analyser |
| Newsletter Broadcast | off | Emails subscribers when a blog post is published |
| **Google Reviews** | off | Google rating and reviews in reusable widgets, from reviews added by hand and/or the Places API; `[weavit_google_reviews id="1"]` and `weavit_google_reviews()` (below) |
| **Analytics** | off | Google Tag Manager container (Weavit > Analytics), `weavitTrack()` helper, and a `form_submit_success` event (form_id, form_name) after every successful form. Skips local/staging sites and signed-in editors |
| **Draft Preview Links** | off | 24-hour public links for drafts (below) |
| **Snippets** | off | Add PHP snippets from Weavit > Snippets instead of a separate snippets plugin (PHP, HTML, CSS, JS and Conditions). See below |
| **Weavit Fields** | off | Custom fields with repeaters and flexible content, like ACF PRO. Menu: Weavit > Weavit Fields. Stands aside if ACF is active. See `TECHNICAL.md` |
| **Classic Editor** | off | Classic editor instead of the block editor. The Weavit fields move to a box under the text |
| **Opening Hours** | on | Weekly opening hours and closure periods, in Weavit > Opening Hours |
| **AI Bridge** | off (on if the site already had AI Bridge connections) | AI tools can read and edit the site (below) |

## Draft Preview Links (`inc/public-preview.php`, since 0.1.60)

- Lets someone read a draft without logging in, through a link that works for **24 hours**.
- Link format: `/?p=<id>&preview=1&_wvp=<expiry>.<signature>`. The signature is an HMAC built from the site's salts,
  so changing the salts in wp-config.php cancels every link at once.
- Preview pages are never cached, carry `noindex, nofollow` (header and meta), have comments closed, and are never
  redirected to the pretty permalink (that would drop the token).
- A link for a post that has since gone live sends the reader to the real page. Expired or edited links show
  "This preview link has expired" (HTTP 410).
- **Task tracker:** `POST /wp-json/weavit/v1/public-preview/<id>`, also on `/wp-json/abb/v1/public-preview/<id>` (the
  address the tracker uses for every site). Signed-in request (application password); the user must be able to edit
  the post. Returns `{ link, valid_days: 1 }`, or `{ link, published: true }` once live. The tracker asks for a fresh
  link on every "Read draft" click.
- wp-admin: **Share preview (24h)** link on drafts in the Posts and Pages lists.
- Turning the module off stops new links and makes old links stop working.

## AI Bridge (`inc/ai-bridge/`, loader `inc/ai-bridge-loader.php`, since 0.1.61)

- AI Bridge 0.9.4 built in. AI tools (Claude Code, Claude Desktop, ChatGPT, Codex) connect to
  `/wp-json/ai-bridge/v1/mcp` with revocable bearer tokens or approved apps (OAuth).
- Menu: **Weavit > AI Bridge** flyout: Tokens and apps, Pending changes, Context and skills, Troubleshoot.
- Nothing is reachable until an administrator creates a token or approves an app. Each token has its own permissions.
  **Read mode** makes every token read-only at once; **Ghost mode** holds every AI change for review first.
- If the standalone AI Bridge plugin is active, the built-in copy stays off so the two never clash. Both use the same
  options (`aib_tokens`, `aib_oauth_*`, ...), so switching between them keeps every token and connection.
- Self-protection: AI tools can't edit the AI Bridge files (`plugins/ai-bridge/`, `plugins/weavit-engine/inc/ai-bridge/`)
  and can't deactivate AI Bridge or Weavit Engine through AI Bridge.
- Turning the module off removes the endpoint: every AI connection stops at once. Tokens are kept, so turning it back
  on restores them.
- Connecting Claude: Weavit > AI Bridge > Tokens and apps > make a token, then follow the steps shown there
  (save the token as a user environment variable, `claude mcp add --transport http --scope user wp-<site> ...`,
  restart the app). Never commit or paste tokens into files.
- Updating AI Bridge: copy the new release's `ai-bridge.php` and `includes/` into `inc/ai-bridge/`, then re-apply the
  three Weavit changes (marked in the code): no `Plugin Name:` header in `inc/ai-bridge/ai-bridge.php`, the
  `$parent = 'weavit'` menu in `class-aib-admin.php`, and the Weavit Engine paths in the two self-protection checks in
  `class-aib-abilities.php`.

## Google Reviews (`inc/google-reviews.php`, `inc/google-reviews-admin.php`)

- Weavit > Google Reviews has three tabs: Overview (figures), Widgets (list and live builder) and Reviews (add, edit, hide, delete). Connect Reviews opens the ways to add them.
- Two sources, used together: reviews added by hand (option `weavit_google_reviews_manual`, no Google connection) and the Places API. The same person's API review replaces the copy added by hand.
- Widgets: `[weavit_google_reviews id="1"]`. Stored in `weavit_google_reviews_widgets`; ids are never used twice. Values typed in the shortcode win over the saved ones. Tag, badge, rating template and flash can show on every page.
- `weavit_greviews_schema()` drives the builder panel, the preview and what may be saved. Add a setting there and in `weavit_greviews_defaults()`; a default must keep old shortcodes looking the same.
- Weekly check (`weavit_greviews_weekly`): asks Google again and brings in new reviews saved by the Trustindex plugin, when either is connected.
- No review stars markup (schema) on purpose: Google does not allow a business to mark up its own reviews for stars in search.
- Google API key panel: Place ID, Google API key (Places API (New) enabled, key restricted to the server IP), refresh hours, minimum stars. Saving also tests the connection.
- Google returns at most 5 reviews and asks that review text is not stored. It is held in a transient for the refresh time (1 to 24 hours, default 6), never saved in the database (so it cannot be kept for a week). A failed call is remembered for 10 minutes.
- Theme use: `weavit_google_reviews()` returns `name, rating, count, maps_url, write_url, reviews[]` or `false`. `weavit_google_reviews_list($limit, $min_rating)` returns filtered cards. Render nothing when it returns false.
- Every card must show the author name and link back to Google.
- Need all reviews, not 5? That needs the Business Profile API (access approval from Google); not built. The Create sign-in link panel says so.

Starter sites: Bookkeeping On The Go (`bootg`), BOTG GSAP (`botg-gsap`) and About Business Bookkeeping (`abb`) share this one plugin. Each is a catalog entry in `weavit_starter_site_catalog()` (admin-menu.php) plus a theme that adds its steps through `weavit_starter_sites`.

## Releasing

**SOP: test locally before anything goes to GitHub.** Lint the PHP, install the change into a local site (Docker test site or WordPress Studio), load the front end and wp-admin with WP_DEBUG on, check for PHP errors, and switch any module you changed off and on. Only then commit, tag and push, and only when told to.

Bump `Version:` and `WEAVIT_ENGINE_VERSION` in `weavit-engine.php`, commit on `main`, then `git tag vX.Y.Z` and push the
branch and tag. Sites pick the update up from GitHub (Plugin Update Checker, tag-based).

## Snippets (`inc/snippets.php`)

- Weavit > Snippets. The module is **off by default**. Under **Settings**, each type (PHP, HTML, CSS, JS, Conditions) has its own
  switch, all off until ticked.
- **Every new snippet starts off.** It runs only after an administrator switches it on. Changing the code switches it off again.
- The code is syntax-checked (without running it) on save, on switch-on and before every run. A snippet with a syntax error cannot be on.
- A snippet that throws an error is switched off by itself and the error is shown on the list.
- A real fatal error (for example declaring a function twice) is caught on shutdown: if the snippet is known it is switched off,
  otherwise **all snippets are paused** and an admin notice offers **Resume**. The next page load works.
- **Conditions** (visitor signed in/out, roles, post types, addresses to include or exclude, run on public/admin) need the Conditions
  type on. With it off, a snippet that has conditions is skipped, never run everywhere by mistake. Conditions that need the visitor or
  page make the snippet run later in the page load automatically (shown as "Runs" on the list).
- Only users with `manage_options` can see or change snippets.
- Emergency off: `define( 'WEAVIT_SNIPPETS_SAFE_MODE', true );` in wp-config.php, or `?weavit-snippets=off` while signed in as an administrator.
- Data: option `weavit_snippets` (not autoloaded), settings in `weavit_snippets_types`, pause flag in `weavit_snippets_paused`.
- Known limit: the automatic pause after an unknown fatal works on web requests; a fatal that happens inside a WP-CLI command is not recorded.
- **HTML, CSS and JS (phase 2)** are printed into the page, never run as code:
  - HTML prints in the head, right after the body tag opens, in the footer, before or after the post content (single posts and pages),
    or where you put the shortcode `[weavit_snippet id="..."]` (the editor and the list show the exact shortcode). It is printed exactly as
    written, so external scripts and tracking tags belong here.
  - CSS prints in a style tag in the head. JS prints in a script tag in the footer (default) or the head. Wrapper tags pasted in are removed.
    An external script (`src=...`) belongs in an HTML snippet.
  - CSS and JS cannot close their own tag early (a `</style` or `</script` inside the code is neutralised).
  - They are judged when the page prints, so Conditions, the type switches, safe mode, `?weavit-snippets=off` and the pause all apply to them too.
  - "After the body opens" needs the theme to call `wp_body_open()`; a theme that does not will print nothing there.
  - Changing a snippet's code or type switches it off until you turn it on again. A snippet whose type is switched off in Settings is
    shown as "Not running" on the list.
  - Only PHP is syntax-checked; HTML, CSS and JS only have to be non-empty.
- **Import from Code Snippets (phase 3):** when the Code Snippets table exists, an **Import from Code Snippets** tab appears.
  - It lists every snippet with what it becomes. Scopes map as: global, admin, front-end -> PHP; head-content, footer-content -> HTML head/footer;
    content -> HTML shortcode (pages using `[code_snippet id=N]` must change to `[weavit_snippet id=...]`; the notes say which);
    admin-css, site-css -> CSS; site-head-js, site-footer-js -> JS. Trashed and single-use snippets and unknown scopes are not imported.
  - **Every imported snippet starts switched off**, even if it was on. Nothing is changed or removed in Code Snippets. Importing again skips
    what was already imported. A snippet that fails its syntax check is imported flagged, and cannot be switched on.
  - **Nothing runs twice:** while the Code Snippets plugin is running and the original is still on, the imported copy cannot be switched on
    (message: switch the original off first). Imported snippets show "Imported from Code Snippets #N" on the list.
  - Moving over: import, switch on the types you need, then for each snippet switch the original off in Code Snippets, switch the copy on here,
    and check the site. Deactivate Code Snippets last.
- Snippets run at the very start of each stage (priority 1, like Code Snippets), so a snippet that adds a hook at the default priority still fires.
- `?weavit-snippets=off` now also works for early snippets (it reads the signed-in cookie directly) and is still ignored unless the visitor is a
  signed-in administrator.

### Snippets, phase 4
- Priority (lower runs and prints first), tags, search, filters and sorting on the list, Active/Inactive/Trash views.
- Duplicate, bulk actions (switch on/off, trash, restore, delete permanently, export), trash before permanent delete.
- Import / Export tab: export to a JSON file, import from a Weavit or Code Snippets export (everything comes in switched off).
- Update priority and tags on snippets imported earlier from Code Snippets, without touching code or on/off.
- Stats tab.
