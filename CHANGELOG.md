# Changelog

All notable changes to the **phpBB SEO Framework** project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.4.1] - 2026-12-28

### Changed
- **Direct Core Script Delegation (`CorePageDelegate`)**:
  - Refactored `TopicController`, `ForumController`, and `MemberController` to delegate directly to phpBB's own core `viewtopic`, `viewforum`, and `memberlist` scripts (cached cleanly inside phpBB's `cache/{env}/phpbbseo_delegates/` directory, keyed by `PHPBB_VERSION`, `filemtime`, and `filesize` with `sha256` and strict `0755`/`0644` permissions).
  - Restores 100% parity with core phpBB features including poll voting persistence, online markers, contact rows, edit/delete notices, guest signatures, forward-only `markread`, quick-mod tools, approve forms, soft-deleted post handling, forum permissions, subscriptions, global announcements, shadow topic filtering, link forum click tracking, and all core events.
  - Dynamically respects `$this->phpExt` across all delegated scripts and updates `$user->page` so login redirects preserve topic/forum/page context.
- **Native ACP Asset Loading (Fixes #3)**:
  - Replaced `{T_ASSETS_PATH}/../ext/...` links in `adm/style/acp_seo_header.html` and `adm/style/acp_seo_footer.html` with native phpBB `<!-- INCLUDECSS @phpbbseo_framework/css/pseo_admin.css -->` and `<!-- INCLUDEJS @phpbbseo_framework/js/pseo_admin.js -->` directives.
- **Template & Code Hygiene**:
  - Moved footer attribution link markup from PHP into `styles/all/template/event/overall_footer_copyright_append.html` and subscribed `core.update_username`.
  - Localized `BackfillController` error responses and `acp_seo_sitemap.html` JavaScript status strings; replaced `innerHTML` with safe DOM/`textContent` rendering.
  - Removed all remaining `$GLOBALS` reads in `CanonicalResolver` and unreachable `<!-- ELSE -->` branches in `adm/style/acp_seo_header.html`.
  - Normalized `config/services.yml` to LF line endings and stripped UTF-8 BOM from `adm/style/acp_seo_safe_uninstall.html`.
  - Added `migrations/v1_9_1_version_141.php` and updated `Version::VERSION` to `1.4.1`.

### Security
- **Shadow / Moved Topic Filtering (`ITEM_MOVED`)**: Excluded moved/shadow topics from `SitemapRepository` queries, `SlugRepository::filterAuthorizedIds()`, `SlugRepository::isPostRowAuthorized()`, and `LegacyRedirectController::isTopicReadable()`.
- **Pending / Unactivated Member Filtering**: Restricted `SlugRepository::filterAuthorizedIds('member', ...)` so non-admin users only receive slugs for active accounts (`USER_NORMAL`, `USER_FOUNDER`).

### Fixed
- **Clean Data Deletion Migration Guard**: Wrapped `config.remove` for `seo_rewrite_enable` in `migrations/v1_9_0_cdb_compliance_config.php` inside an `if` existence check so Delete Data never recreates an empty row.
- **Integer Overflow Route Protection**: Constrained `{id}`, `{page}`, and `{start}` route requirements in `Routing/DynamicRouteLoader.php` and `config/routing.yml` from `\d+` to `\d{1,10}` so oversized numbers return HTTP 404 instead of HTTP 500.
- **EPV & Test Suite**: Zero Fatals, Errors, Warnings, or Notices under EPV `--debug`; added `CorePageDelegateTest` (246 PHPUnit tests, 860 assertions passing).

---

## [1.4.0] - 2026-11-29

### Changed
- **Native Symfony Routing via `app.php` (Zero Core / `.htaccess` Modifications)**:
  - Replaced the standalone `rewrite.php` front controller and `store/compiled_routes.php` file-cache with native Symfony routing (`Routing/DynamicRouteLoader`) and controllers (`ForumController`, `TopicController`, `MemberController`, `LegacyRedirectController`).
  - Route compilation now stores data in phpBB's native cache service rather than writing inside `ext/phpbbseo/framework/`.
  - `SafeUninstallManager` is now strictly read-only (displays Apache/Nginx fallback rules for manual copy without editing `.htaccess` on enable/disable).
  - Removed the bundled `UpdateChecker` (`Update/`) in favor of phpBB's native `composer.json` `version-check` metadata.

### Security
- **Topic Title XSS Fix**: Escaped resolved titles via `utf8_htmlspecialchars()` in `MetadataListener` for both `PAGE_TITLE` and `page_title` event data.
- **Strict Permission & Visibility Enforcement on Slugs and Metadata**:
  - `SlugRepository::fetchSlugsBatch()` and `MemberController`/`ForumController`/`TopicController` enforce `f_read`, topic/post visibility (`m_approve`), forum password access (`FORUMS_ACCESS_TABLE`), `u_viewprofile`, and `GROUP_HIDDEN` checks before disclosing any slug or redirecting.
  - `SitemapRepository` excludes global announcements belonging to restricted forums (`OR (t.topic_type = 3 AND t.forum_id = 0)`).
  - `MetadataResolver::resolveGroup()` enforces `u_viewprofile` ACL checks before resolving group titles.
  - `MigrationRedirector` redirects to plain `viewtopic.php` / `viewforum.php` URLs on `core.common` (pre-session) without exposing private slugs.

### Fixed
- **PostgreSQL Compatibility**: Replaced MySQL/SQLite-only `REPLACE INTO` in `SlugRepository` with portable `DELETE` + `INSERT` inside a database transaction, and stripped 4-byte supplementary UTF-8 characters (`U+10000`–`U+10FFFF`) for 3-byte MySQL `utf8` columns.
- **Symfony Controller Head Metadata Injection**: Added `core.viewforum_modify_page_title` / `core.viewtopic_modify_page_title` dispatches and `core.controller_helper_render_response` handling in `MetadataListener` so SEO titles, descriptions, canonicals, and Pro Social/Schema tags render cleanly on Symfony routes.
- **Language & Template Compliance**: Moved footer attribution to `language/en/seo_common.php`, added `SEO_ERR_INVALID_CHARS`, fixed ACP mobile horizontal overflow, and updated `sitemap_xsl.xml` to a proper template under `styles/all/template/`.

---

## [1.3.2] - 2026-11-14

### Fixed
- **Infinite 301 Self-Redirect on Multi-Parameter URLs (Fixes #2)**:
  - Fixed infinite 301 loop (`ERR_TOO_MANY_REDIRECTS`) occurring on SEO URLs carrying two or more query parameters (e.g. AJAX "Mark topics read" `?hash=...&mark=topics`, sort filters `?st=0&sk=t&sd=d`).
  - **Sanitization at Boundary**: In `RequestContextFactory::sanitizeQuery()`, HTML entity-encoded ampersands (`&amp;`) introduced by phpBB core's `$request->server()` superglobal sanitization are unrolled into standard RFC 3986 `&` query parameter delimiters.
  - **Defensive Current URL Construction**: In `RedirectResolver::resolve()`, decoded `$currentQuery` entities before constructing `$currentUrl` to guarantee structural parity with canonical `$targetUrl` generated via `http_build_query()`.
  - **Loop Detection Normalization**: In `UrlSafetyValidator::normalizeUrl()`, normalized query entity encoding (`&amp;` to `&`) so loop prevention comparisons never fail due to entity formatting differences.
  - Added unit test coverage across `RequestContextFactoryTest`, `RedirectResolverTest`, and `UrlSafetyValidatorTest`.

---

## [1.3.1] - 2026-10-28

### Fixed
- **Inbound SEO Pagination 404 Resolution (Fixes #1)**:
  - Corrected ACP Dashboard master switch and manual route recompilation logic in `acp/main_module.php` to include `forum_page` and `topic_page` patterns during route cache compilation.
  - Pre-bootstrap router (`rewrite.php`) now deterministically matches pagination requests (`/topic/{slug}-{id}/page/{page}/` and `/forum/{slug}-{id}/page/{page}/`), eliminating 404 errors.
- **Subdirectory Installation Pagination URL Resolving**:
  - Removed redundant `boardPrefix` stripping in `PublicResourceUrlResolver` that previously caused installations hosted in subdirectories matching resource names (e.g. `/forum/`) to double-strip the resource prefix and fall back to `?start=X`.
  - Added unit tests covering subdirectory pagination resolution and verified full compatibility across domain roots and nested paths.

---

## [1.3.0] - 2026-10-15

### Added
- **Modern ACP SEO Dashboard**:
  - **Master Enable/Disable Switch (`phpbbseo_framework_enable`)**: Added global toggle with CSRF form token protection (`add_form_key`/`check_form_key`) allowing administrators to activate or temporarily disable all SEO features (URL rewriting, titles, meta tags, and sitemaps) without deactivating the extension.
  - **Interactive Web Server Rewrite Rules Helper**: Added a dedicated server configuration card featuring a dropdown selector for Apache, LiteSpeed, Nginx (Root), and Nginx (Subdirectory) with live syntax preview and one-click clipboard copy.
  - **Live SEO Content & Slug Coverage Statistics**: Real-time tracking of SEO slugs for Topics, Forums, and Member Profiles with success badges and dynamic Global SEO Coverage progress bar.
  - **Accurate Member Profile Statistics**: Excluded search engine bots, newly introduced AI bots (GPTBot, ClaudeBot, etc.), and anonymous guests (`user_type <> USER_IGNORE`) from member profile coverage stats, ensuring 100% accuracy for indexable user profiles.
  - **XML Sitemap Status & Quick Link**: Added live status indicator and direct link (`/sitemap.xml ↗`) for rapid inspection and verification.
  - **Quick Actions Card**: Added one-click route cache recompilation and direct navigation shortcuts.

### Fixed
- **phpBB Extension Pre-Validator (EPV) & CDB Compliance**:
  - Achieved 100% EPV pass with 0 Fatals, 0 Errors, 0 Warnings, and 0 Notices.
  - Replaced all raw `htmlspecialchars` occurrences in `SitemapController` and `MetadataListener` with phpBB standard `utf8_htmlspecialchars`.
  - Converted standalone `echo` statements in `rewrite.php` to phpBB standard stream output (`php://output`).
  - Replaced raw `exit;` statements in `rewrite.php` and listeners with clean returns and standard execution flow.
  - Fixed atomic route compilation error handling in `RouteCacheCompiler` by ensuring target file definitions and error suppression for `IN_PHPBB` constants.
  - Replaced `LICENSE` with standard `license.txt` conforming to phpBB CDB submission guidelines.

---

## [1.2.5] - 2026-09-27

### Fixed
- **Administrative Path Isolation (ACP, MCP, UCP, `adm/`)**:
  - Fixed a critical regression in ACP pagination (e.g. *Manage bots*, *Admin log*) where clicking page numbers redirected to the board index instead of the respective ACP module page.
  - Added strict isolation guards across `PublicResourceUrlResolver` and `SeoListener` (`onPaginationGeneratePageLink`, `onAppendSid`, `onPageHeader`, `onCommon`, `onUserSetup`, `onModifyUsernameString`, `onModifyGroupNameString`) to guarantee that URLs targeting ACP (`adm/`, `IN_ADMIN`, `ADMIN_START`), MCP (`mcp.php`), or UCP (`ucp.php`) are never intercepted or rewritten by the SEO framework.
  - Fixed the JS "Jump to page" box (`data-base-url`) in ACP pagination templates by preserving original administrative URLs in `BASE_URL`.
- **Malformed Query Parameter Attachment (`/&view=print` & `/&bookmark=1`)**:
  - Fixed core phpBB template variable concatenation bug where `&view=print` or `&bookmark=1` were naively appended to query-less SEO URLs without a `?` delimiter.
  - Added inbound query regex healing in `rewrite.php` and `InboundRouteResolver` supporting both slash-terminated (`/topic/slug/&view=print`) and extension-terminated (`/t1-slug.html&view=print`) URLs.
  - Updated `SeoListener::onPageHeader` to heal `U_PRINT_TOPIC` and `U_BOOKMARK_TOPIC` before rendering, and bypass legacy rewrite redirects for print view requests.
- **Duplicate Anchor Fragments in Post Links (`#p{id}#p{id}`)**:
  - Fixed duplicate `#p` anchor generation in `PublicResourceUrlResolver` where `#p{id}` was added on the `append_sid` path while phpBB core (`viewtopic.php`, `viewforum.php`, `search.php`, `posting.php`) automatically appends its own `#p{id}` to the returned URL.
  - `PublicResourceUrlResolver` now omits `#p` on `append_sid` when no anchor is present in the input, while server 301 redirects (`CanonicalResolver`) continue to emit exactly one `#p{id}` fragment.

### Added
- **Official Extension Pre Validator (EPV) & Test Suite Tooling**:
  - Full codebase refactoring for phpBB EPV compliance (`utf8_htmlspecialchars`, explicit integer casting in SQL queries, core table constants).
  - Added official `license.txt` conforming to phpBB CDB packaging standards.
  - Added comprehensive unit test coverage for ACP, MCP, and UCP pagination isolation and `/&view=print` parameter healing.

---

## [1.2.4] - 2026-09-23

### Fixed
- **MigrationRedirector Board Path Duplication on Subdirectory Installations**:
  - Fixed path resolution in `MigrationRedirector` where legacy migration redirects (XenForo, vBulletin, MyBB, SMF) generated URLs with duplicated board paths (e.g. `/phpbb/phpbb/topic/...` instead of `/phpbb/topic/...`) on subdirectory installs.
  - Re-used `CanonicalResolver::buildAbsoluteUrl()` safe path normalization logic to detect and strip duplicate board path prefixes across root (`/`), subdirectory (`/phpbb/`, `/forum/`), and nested subdirectory (`/community/forum/`) environments.
  - Affected versions: v1.2.0–v1.2.3, only when `seo_migration_redirect_enabled` was enabled; root installs were unaffected.

### Added
- **Pre-Boot Fast Path for /llms.txt (`rewrite.php`)**:
  - Added pre-boot fast path in `rewrite.php` serving `/llms.txt` directly from `ext/phpbbseo/pro/store/llms.txt.cache` when present (used by Pro; no effect without Pro); falls through to standard routing otherwise.

### Changed
- **Unified Absolute URL Building (`CanonicalResolver`)**:
  - Absolute URL building in `CanonicalResolver` was unified: board-relative permalink paths are converted to root-relative paths before building absolute URLs, using one shared method (`buildAbsoluteUrl()`) across `CanonicalResolver` and `MigrationRedirector`.
  - Canonical URLs are unchanged for root and subdirectory installs, including boards installed in `/forum/` with the Modern preset.
- **Pro Cache Invalidation on Disable (`ext.php`)**:
  - `ext.php` now removes `ext/phpbbseo/pro/store/llms.txt.cache` when Lite is disabled so that `rewrite.php` immediately bypasses the fast path.

### Tests
- **Test Suite Updates**:
  - Updated assertions in `MetadataListenerDeduplicationTest.php` from deprecated `assertContains` to `assertStringContainsString` for newer PHPUnit compatibility.
  - Added unit tests in `CanonicalResolverTest.php` and `MigrationRedirectorTest.php` covering board installations in `/forum/` subfolders with the Modern preset.

---

## [1.2.3] - 2026-09-15

### Fixed
- **Root-Cause Asset Path Normalization Across All Presets (`SeoListener`)**:
  - Implemented `core.page_header_after` event listener that normalizes template asset paths (`ROOT_PATH`, `T_ASSETS_PATH`, `T_THEME_PATH`, `T_STYLESHEET_LINK`, `T_JQUERY_LINK`, etc.) to board-rooted paths (`/boardDir/` or `/`) on all frontend pages when SEO rewriting is active.
  - Guarantees web browsers resolve static assets directly against Apache/web server native handlers (`200 OK` in < 1ms) without passing through PHP rewriting.
  - Empirically verified across Modern, Compact (`/t/{id}/{slug}/`), Classic (`/{slug}-t{id}.html`), and Custom deep permalink presets.

### Performance
- **Zero-Redirect Direct Static Asset Delivery (`rewrite.php`)**:
  - Replaced 301 redirect cycles for misplaced or legacy asset requests with direct static file streaming (`200 OK`), eliminating socket queue stalls in client browsers.
  - Full HTTP caching compliance: sends `Cache-Control: public, max-age=31536000, immutable`, `ETag`, `Last-Modified`, and handles `304 Not Modified` on conditional requests.
  - Added GZIP compression support with intelligent double-compression protection when `zlib.output_compression` is active in `php.ini`.
  - Fallback 301 redirects (for unmapped types) now strictly preserve query strings (`?assets_version=...`, `?v=...`) and send `Cache-Control` headers.

---

## [1.2.2] - 2026-09-13

### Added
- **ASCII Transliteration Option for Latin Diacritics**:
  - Added configurable toggle (`seo_transliterate_slugs`) in ACP Permalinks to transliterate Latin accented characters (diacritical marks, ligatures, German eszett, etc.) into clean ASCII equivalents in URL slugs.
  - Built on Unicode Form D canonical decomposition, specifically targeting only Latin combining diacritical marks (`[\x{0300}-\x{036f}]`) while guaranteeing 100% preservation of non-Latin scripts (Persian, Arabic, Cyrillic, Greek, Hebrew, CJK) and mixed-script titles.
  - Safe fallback when `intl` extension / `Normalizer` is unavailable.

### Performance
- **Static Asset Pre-Boot 404 Fast-Path (`rewrite.php`)**:
  - Eliminated full phpBB session, database, and extension boot cycles for missing static assets (`.png`, `.jpg`, `.js`, `.css`, `.woff2`, etc.).
  - Resolves severe visual load latency and session locking contention (3-4 second delays) caused by extensions referencing missing static assets (such as PostReactions extension missing icons).
  - Delivers an instant ~15ms lightweight HTTP 404 header (~31x speedup) before any phpBB session locking occurs.
  - Heals malformed asset query-separators (e.g. `/&v=...`) before fast-path evaluation.

---

## [1.2.1] - 2026-09-13

### Fixed (Emergency Security & Migration Engine Hardening)
- **Route Collision Protection & Fail-Closed Guard (`MigrationRedirector`)**:
  - Injected Symfony `@router` into `MigrationRedirector` and implemented `isRegisteredRoute()` check to prevent legacy platform patterns from inadvertently hijacking active routes registered by phpBB core or third-party extensions.
  - Fail-closed exception handling: any router exception (`MethodNotAllowedException` or `\Throwable`) immediately yields to the native handler.
- **Default-OFF Isolation & Master ACP Toggles**:
  - `MigrationRedirector` is now disabled by default (`seo_migration_redirect_enabled = 0`) to eliminate per-request overhead and avoid accidental route matching on non-migrated boards.
  - Added individual ACP toggles for source platforms (`XenForo`, `vBulletin`, `MyBB`, `SMF`) so boards only evaluate URL patterns for platforms they actually migrated from.
- **Safe 404 Fallback Guard (`seo_migration_preserve_ids`)**:
  - Eliminated dangerous wrong-topic redirects when mapping data is missing: `resolveTargetId()` now returns `null` (safe 404) unless `seo_migration_preserve_ids` is explicitly enabled by the administrator.
  - Added warning banner in the ACP Permalinks module when migration redirects are enabled without a mapping table or preserved IDs.
- **Strict Host Trust Validation in RequestContextFactory**:
  - Fixed a domain comparison flaw where `observedHost` was compared against itself rather than the board's configured domain, strictly closing open-redirect vectors and enforcing configured domain / subdomain boundaries.
- **Safe Fallback for Incomplete Bootstrap**:
  - Replaced direct `append_sid()` calls with a defensive helper that safely falls back to standard parameter construction if phpBB common functions are not yet loaded.
- **Pattern Tightening**:
  - Constrained XenForo and vBulletin legacy patterns to strictly enforce positive integer IDs (`id > 0`) and exact dot/delimiter separators.

---

## [1.2.0] - 2026-09-12


### Added
- **Automated Zero-Drop Migration Redirection Engine (`MigrationRedirector`)**:
  - Implemented high-performance, automated 301 permanent redirection for legacy URLs migrated from all major forum platforms into phpBB:
    - **XenForo** (v1.x & v2.x): `/threads/slug.ID/`, `/forums/slug.ID/`, `/posts/ID/`, `/members/name.ID/`, and query string patterns (`index.php?threads/...`, `index.php?forums/...`).
    - **MyBB**: Clean SEF URLs (`thread-123.html`, `forum-123.html`, `post-123.html`, `user-123.html`) and classic scripts (`showthread.php?tid=123`, `forumdisplay.php?fid=123`, `member.php?uid=123`).
    - **vBulletin** (v3, v4, v5, and vBSEO): `showthread.php?t=123`, `threads/123-title`, `forumdisplay.php?f=123`, `showpost.php?p=123`.
    - **SMF** (v1 & v2): `index.php?topic=123.0`, `index.php?topic=123.msg456`, `index.php?board=123.0`, `index.php?action=profile;u=123`.
  - Dynamic ID resolution via `phpbb_migration_id_map` table with automatic intelligent fallback to native phpBB entities for 1:1 preserved ID migrations.
  - Sub-10ms execution time ensuring instant 301 redirects to authoritative canonical SEO permalinks, guaranteeing 100% preservation of search engine rankings, backlinks, and organic traffic.

### Improved
- **Rewrite & Inbound Routing Resilience**:
  - Enhanced Apache / LiteSpeed `.htaccess` rewrite rules to streamline incoming legacy routes through `ext/phpbbseo/framework/rewrite.php` with zero overhead.
- **Framework Bridge Compatibility**:
  - Full seamless integration with phpBB SEO Framework Pro edition and background event dispatchers.

---

## [1.1.6] - 2026-09-09

### Fixed
- **Subdomain & Misconfigured Host 301 Redirect Regression**:
  - Resolved an issue where native legacy URLs (`viewtopic.php?t=X` and `viewforum.php?f=X`) silently failed to 301-redirect to their clean canonical SEO permalinks on boards hosted on subdomains (e.g. `forum.example.com` where `server_name` in ACP was set to the apex domain `example.com`), or on boards where `server_name` was unconfigured (`localhost`) or prefixed with a scheme (`https://`).
  - Centralized host extraction and strict domain trust validation in `UrlSafetyValidator::isHostTrusted()`, establishing a unified, authoritative validation engine across both `UrlSafetyValidator` and `RequestContextFactory`.
  - Added support for legitimate subdomain hierarchies (`str_ends_with($targetHost, '.' . $trustedHost)`) and matching against live request host / `generate_board_url()` while strictly rejecting arbitrary open redirect vectors (boundary collisions like `evil-domain.com`, suffix spoofs like `domain.com.evil.com`, CRLF, and unsafe schemes).
- **Double-Slash in Core Canonical Tag (`//`) & Duplicate Tag Elimination**:
  - Fixed duplicate and malformed `<link rel="canonical">` and `<meta name="description">` tags reported in Google Search Console ("More than one canonical tag").
  - phpBB core's `viewforum.php` line 463 concatenates `generate_board_url() . '/' . append_sid(...)`, which introduced a double slash (`https://domain.com//forum/...`) when combined with rewritten root-relative paths.
  - Resolved across three defensive layers:
    1. Hardened `CanonicalResolver` with single-slash normalization (`rtrim($boardUrl, '/') . '/' . ltrim($cleanSeoPath, '/')`) and automated scheme deduplication (`https://https://` cleanup).
    2. Healed template-assigned variable `U_CANONICAL` in `SeoListener::onViewForumTopics` so template references always receive the clean canonical URL.
    3. Added buffer-level deduplication in `MetadataListener` to cleanly strip any core/template-rendered canonical and description tags before outputting the single authoritative SEO metadata block.

---

## [1.1.5] - 2026-09-09

### Performance
- **Post-Position Fast Path**: Pre-calculated post positions (`prev_posts`) during `viewtopic.php` execution within `SeoListener::onViewTopicPosts` when chronological display (`post_time ASC`) and zero unapproved/soft-deleted posts are present. Eliminates redundant database lookups for on-page jump/quote permalinks, reducing page generation overhead to extension-disabled baseline levels (~0.113s).

### Fixed
- **RecentTopics Malformed Outbound URLs**: Added listeners for `avathar.recenttopics.modify_tpl_ary` and `paybas.recenttopics.modify_tpl_ary` (`onRecentTopicsModifyTplAry`) to heal naive third-party parameter concatenation (`&amp;view=unread#unread`) appended directly onto slash-terminated SEO URLs.
- **Inbound Query Parameter Fail-Safe**: Added route-level normalization in `rewrite.php` and `InboundRouteResolver` to gracefully recover and redirect malformed URLs containing trailing `/&` or `/&amp;` query separators.
- **Illegal Superglobal Access**: Fixed fatal error (`deactivated_super_global`) triggered in `SeoListener` on requests with non-print `view` query parameters (e.g., `view=unread`) by migrating legacy `$_GET['view']` checks to phpBB's `$request` service abstraction.

### Improved
- **Clean Topic Permalinks**: Excluded redundant `'f'` (forum ID) parameter from rewritten topic permalinks in `PublicResourceUrlResolver`. In phpBB, topic rows inherently store their parent `forum_id`; stripping this redundant query argument ensures clean, canonical topic URLs and prevented masking third-party concatenation bugs during testing.
- **Route Cache File Path Robustness**: Normalized `$storeDir` in `RouteCacheCompiler` to guarantee a trailing slash, preventing malformed cache file paths when initialized with directory paths lacking trailing slashes.

---

## [1.1.4] - 2026-09-08

### Fixed
- **Critical Performance Fix for `prev_posts` Range Query (FORCE INDEX & Safe Fallback)**:
  - Fixed a critical performance issue where v1.1.3's range query (`topic_id = ? AND post_visibility = 1 AND post_time < ?`) could still be misjudged by MySQL's cost-based optimizer as `index_merge (intersect: topic_id, post_visibility)` on large production databases (~0.29s per call, accumulating ~1.23s of latency on affected pages), despite testing fast on test copies.
  - Added an explicit `FORCE INDEX (tid_post_time)` hint on MySQL/MariaDB connections for Query 1, locking the query execution plan to `type: range` and completely preventing MySQL from selecting inefficient `index_merge` scans.
  - Hardened with automatic safe fallback: if `tid_post_time` is missing or modified for any reason (custom schemas, third-party alterations, legacy tables), error 1176 is caught gracefully without throwing fatal errors (`E_USER_ERROR`), immediately falling back to the plain query and caching this state in memory for the remainder of the request.
  - Non-MySQL database drivers (PostgreSQL, SQLite, Oracle, MSSQL) cleanly bypass the hint and execute standard SQL.
  - **Live Production Verification**: Confirmed fixed on an active production board by the reporting user — query execution time dropped from ~290-310ms to ~5-9ms, reducing total page generation time from ~1.33s to ~0.167s with EXPLAIN confirming `type: range, key: tid_post_time`.
  - **Upgrade Recommendation**: All users running v1.1.2 or v1.1.3 are strongly urged to upgrade to v1.1.4 immediately.

---

## [1.1.3] - 2026-09-07

### Fixed
- **Critical Performance Fix for `prev_posts` COUNT Query**:
  - Resolved a critical performance regression in v1.1.2 where the historical `prev_posts` COUNT query in `SlugRepository::countPrecedingPosts` could trigger an unpredictable and slow MySQL `index_merge (intersect: topic_id, post_visibility)` execution plan on production-scale databases (~0.28s per query, adding ~0.86s+ per page).
  - Rewrote the compound `OR` predicate `(post_time < ? OR (post_time = ? AND post_id <= ?))` by splitting it into two mutually disjoint, unambiguous indexed queries:
    1. Strictly earlier posts: `WHERE topic_id = ? AND post_visibility = 1 AND post_time < ?` (unambiguous range scan using `tid_post_time`).
    2. Shared timestamp tiebreaker: `WHERE topic_id = ? AND post_visibility = 1 AND post_time = ? AND post_id <= ?` (instant point lookup using `tid_post_time`).
  - Benchmarked across production-scale datasets (15,000+ post topics) and edge cases (shared timestamps, unapproved posts) confirming consistent sub-millisecond to low-single-digit millisecond execution times (0.1ms - 10ms maximum) in all cases with 100% mathematical accuracy.
  - **Upgrade Recommendation**: All users running v1.1.2 are strongly recommended to upgrade to v1.1.3 immediately, especially if unexpected page load slowdowns were experienced after updating to v1.1.2.

---

## [1.1.2] - 2026-09-07

### Fixed
- **Link-Rewriting Performance & N+1 Query Elimination**:
  - Resolved performance regression on board index and topic listings (`viewforum.php`) by implementing zero-query fast paths in `SlugRepository` for topic first post (`prev_posts = 0`) and last post (`topic_posts_approved - 1`).
  - Added batch post position pre-seeding across `onViewForumTopics` and `onDisplayForums`, eliminating repetitive post position queries during template rendering.
- **XML Sitemap Cache Invalidation**:
  - Injected `SitemapRepository` into `SeoListener` to automatically purge sitemap statistics and boundary caches upon new topic creation (`onSubmitPostEnd`) and topic deletion (`onDeleteTopicsAfter`).
  - Subscribed to `core.approve_topics_after` and `core.approve_posts_after` to persist topic slugs and invalidate sitemap caches when queued topics are approved via MCP.
  - Enhanced `purgeStatsCache()` to invalidate boundary maps across standard chunk sizes (500 to 50,000) and custom configured values.

---

## [1.1.1] - 2026-09-06

### Fixed
- **Canonical Pagination & Entity Encoding**:
  - Resolved an issue where entity-encoded ampersands (single `&amp;start=` or double `&amp;amp;start=`) and zero-initialized global request states shadowed the query parameter, causing native paginated URLs (e.g. `viewtopic.php?t=X&start=Y`) to lose their offset and redirect to page 1.
  - Implemented recursive entity-decoding for request query strings prior to parameter extraction.
- **Direct Post Resolution & Deep Linking**:
  - Resolved direct post requests (`viewtopic.php?p=POST_ID`) to the specific paginated canonical URL (e.g. `/topic/slug-ID/page/X/#pPOST_ID`) based on the post's actual position (`prev_posts`) within the topic and board visibility rules, ensuring the `#p...` DOM anchor is directly reachable.
  - Prevented generation of invalid phantom canonical URLs (such as `-0/`) when an unresolvable post ID is requested, correctly failing closed to 404.
- **Routing Parameter Sanitization**:
  - Stripped single- and deeply-encoded routing parameter leftovers (e.g. `?amp%3Bamp%3Bstart=20`) from redirect target URLs, avoiding stray or malformed query strings.
- **Precedence Conflict Resolution**:
  - Prioritized the verified post position over any conflicting or stale explicit `start` parameter whenever a resolvable post ID is present, ensuring visitors land on the page containing the post.
  - Hardened query exclusion regex with `preg_quote` consistency across `RedirectResolver` and `PublicResourceUrlResolver`.

### Improved
- Clean preservation of non-routing tracking query parameters (`utm_*`, `gclid`, etc.) preceding fragment anchors in canonical redirect targets.

---

## [1.1.0] - 2026-09-05

### Added
- **Persistent Slug Backfill Engine**:
  - Unified `SlugBackfillManager` service executing zero-offset keyset pagination (`topic_id > last_id`), multi-row DBAL insertion (`sql_multi_insert`), and missing-only filtering.
  - Concurrency mutex locking powered by phpBB core's `\phpbb\lock\db('seo_slug_rebuild_lock')` preventing race conditions between CLI and ACP.
  - **ACP AJAX Stepped Runner**: Interactive "Rebuild Missing Slugs" tool in the ACP Sitemap tab with real-time percentage progress bar, pause/resume capability, and automated sitemap cache invalidation upon completion.
  - **Refactored CLI Command**: `php bin/phpbbcli.php seo:rebuild-slugs` and `phpbbseo:rebuild-slugs` updated to consume `SlugBackfillManager` with `--all` and `--batch-size` options, eliminating N+1 writes and LIMIT/OFFSET pagination.
  - Dedicated ACP AJAX route `/seo/rebuild-slugs/batch` with session verification, administrator authorization (`a_`, `a_board`), and CSRF token protection.

---

## [1.0.9] - 2026-09-05


### Added
- **Legacy Ultimate SEO URL (USU) Migration & Compatibility**:
  - Full backward-compatibility resolver (`UsuMigrationResolver`) for legacy Ultimate SEO URL patterns:
    - Topics (`{slug}-t{id}.html`, `t{id}.html`, `.htm`, extensionless, underscore delimiters, nested subfolders, pagination `-s{start}`).
    - Forums (`{slug}-f{id}.html`, `f{id}.html`, `.htm`, extensionless, underscore delimiters, pagination `-s{start}`).
    - Members (`member{id}.html`, `user{id}.html`, `user_{id}.html`, extensionless, `.htm`).
    - Posts (`post{id}.html`, `post_{id}.html`, extensionless, `.htm`).
  - Seamless 301 Permanent Redirect pipeline mapping all legacy USU formats to canonical modern SEO URLs.
  - **Approach A Route Collision Avoidance**: Integrates directly with phpBB's Symfony Router to prevent legacy USU patterns from shadowing routes registered by the core or other extensions.
  - **Fail-Closed Safety**: In the event of unexpected exceptions during route matching, safely aborts legacy claim to protect native routing.
  - Configurable toggle in ACP Permalinks (`phpbbseo_legacy_usu_enabled`), defaulted to OFF (`false`) with a clear warning notice advising admins to only enable if migrating from USU.
  - Pre-bootstrap route compiler integration in `RouteCacheCompiler` matching the active configuration.

- **ACP Safe Uninstall Module**:
  - Dedicated Safe Uninstall manager (`SafeUninstallManager`) and ACP module.
  - Provides pre-flight diagnostics, `.htaccess` rewrite rules cleanup preview, route cache purging, and step-by-step guidance for clean, zero-downtime deactivation or removal.
  - Comprehensive unit test coverage for safe uninstall workflows.

### Improved
- Modernized ACP administrative styling and navigation headers.
- Route cache synchronization and lifecycle persistence.

---

## [1.0.8] - 2026-08-26

### Fixed
- Fixed compatibility with third-party extensions using phpBB path_helper for filesystem paths.
- Fixed DMZX Watermark image processing when SEO URLs are enabled.
- Removed global PHPBB_USE_BOARD_URL_PATH override that could convert expected filesystem-relative paths into board URLs.
- Improved nested SEO URL static asset resolution.

### Improved
- Preserve non-routing tracking/query parameters during canonical redirects, including UTM parameters, gclid, fbclid, and highlight.

---

## [1.0.7] - 2026-08-25

### Fixed
* **Topic & Post URL Anchor Resolution**:
  * Improved topic/post URL anchor handling and prevented malformed or duplicated post fragments (`#pXX`) across canonical and rewrite resolvers.
* **Slug Entity & Unicode Normalization**:
  * Improved nested HTML entity decoding during SEO slug generation.
  * Improved Unicode NFC normalization for cleaner and more consistent SEO slugs.
* **Server Environment & Sub-Request Emulation**:
  * Improved rewrite compatibility with phpBB/Symfony sub-requests and controllers in `rewrite.php`.

### Improved
* **SEO Metadata Head Integration Architecture**:
  * Improved SEO metadata output architecture for cleaner and extensible `<head>` integration.
* **Sitemap Filtering**:
  * Improved sitemap filtering for publicly accessible forum content.
* **Admin Interface**:
  * Improved ACP navigation tabs and visual compatibility.

---

## [1.0.6] - 2026-08-21

### Fixed
* **Real-Render SEO Titles & Meta Single Escaping Pipeline**:
  * Normalized all token-rendered strings in `MetadataPatternRenderer::render()` by decoding presentation HTML entities (`html_entity_decode`) prior to output.
  * Wrapped all resolver endpoints in `MetadataResolver` with `PlainTextNormalizer::normalize(..., 0)`.
  * Guaranteed raw plain semantic text for browser DOM (`document.title` and `textContent`) while ensuring strictly single-escaped output (`&amp;`, `&quot;`, `&#039;`, `&lt;`, `&gt;`) in raw HTML source and total absence of `&amp;amp;`.
* **Clean Semantic Slug Generation & HTML Entity Decoding**:
  * Updated `DefaultSlugGenerator::generate()` to decode HTML entities before stripping non-alphanumerics, eliminating premature entity encoding artifacts (e.g. `Installation & Configuration` converting to `-amp-` instead of `-`).
  * Added full multilingual Unicode preservation with word-boundary normalization.
* **Authoritative Slug Lifecycle & Historical 301 Redirect Normalization**:
  * Verified full slug lifecycle: Title change $\rightarrow$ New Slug $\rightarrow$ Historical Slug Recognition $\rightarrow$ Single-hop Direct 301 $\rightarrow$ Zero Redirect Chains ($A \rightarrow C$ and $B \rightarrow C$ both direct 301s).
  * Preserved `#pXXX` post anchors and query parameters seamlessly across historical 301 canonical redirects.

---

## [1.0.5] - 2026-08-16

### Added
* **Authoritative ACP Version Identity & Update Checker**:
  * Added authoritative framework runtime version source (`phpbbseo\framework\Version\Version`) preventing version duplication across ACP modules.
  * Added lightweight, cached GitHub Releases update checker service (`phpbbseo\framework\Update\UpdateChecker`) querying official releases (`phpbb-seo/seo-framework`).
  * Added ACP dashboard notification banners displaying real-time version status (`up to date`, `update available`, `development build`, `unavailable`).
  * Added manual update check and direct official release/download asset links with zero frontend overhead.
* **Branded SEO Source Organization & Head Markup**:
  * Added clean, branded HTML comment markers around SEO metadata (`<!-- Search Engine Optimization by phpBB SEO Framework - https://www.phpbbseo.com/ -->` ... `<!-- /phpBB SEO Framework -->`).
  * Unified `<title>`, `<meta name="description">`, and `<link rel="canonical">` into a single, clean block in the `<head>` section while eliminating duplicate tags.

### Fixed
* **Titles & Meta HTML Double-Escaping**:
  * Fixed double-escaping (`&amp;amp;`) in `<title>` tags by normalizing input tokens (`forum_name`, `topic_title`, `username`, `board_name`, `site_desc`) into raw plain semantic text internally, guaranteeing single HTML escaping strictly at the output boundary.
* **Automatic Meta Description BBCode & Markup Cleanup**:
  * Fixed topic auto-generated meta descriptions leaking raw BBCode tags (`[center]`, `[b]`, `[i]`, `[url]`, `[quote]`, `[code]`, etc.).
  * Implemented a comprehensive plain text cleanup pipeline with `s9e\TextFormatter` unparsing, removal of quote/code/attachment blocks, stripping of custom/UID-tagged BBCodes, and word-boundary multibyte Unicode truncation.
* **ACP Version Display**:
  * Fixed hardcoded `v1.0.1` version strings in ACP header and footer templates to dynamically reflect the authoritative framework version.
* **Operational & AJAX Endpoint Resolution from Nested SEO URLs**:
  * Established board-root URL context (`PHPBB_USE_BOARD_URL_PATH`) during framework bootstrap (`core.common`), ensuring native phpBB operational endpoints (`mcp.php`, `posting.php`, `ucp.php`, `report.php`, `download/file.php`) generate fully-rooted URLs.
  * Fixed Quick Moderation AJAX actions (`lock`, `unlock`, `make_sticky`, `make_announce`, `make_global`, `make_normal`, `delete_topic`, `restore_topic`, `move`, `fork`) failing with `404 Not Found` ("The requested page could not be found") when invoked from nested topic pages.
  * Prevented client-side relative internal phpBB URLs from incorrectly resolving below `/topic/`, `/forum/`, `/member/`, or `/group/` URL structures.

---

## [1.0.4] - 2026-08-16

### Added
* **Public Batch Preload API**:
  * Added `EntitySeoContext::preloadTopics(array $topicIds)` and `EntitySeoContext::preloadPosts(array $postIds)` allowing heavy custom extensions and widgets to batch-load metadata in a single query.

### Fixed
* **Third-Party `append_sid()` Extension Compatibility**:
  * Fixed `ResourceDetector` prioritizing `p` over `t` on combined `viewtopic.php?t=X&p=Y#pY` links, ensuring explicit `t` is authoritative with zero queries to `phpbb_posts`.
  * Added request-scoped fallback discovery and negative caching for isolated `p-only` links (`viewtopic.php?p=Y`) without N+1 query loops.
  * Preserved `#pXXX` post anchors seamlessly during outbound SEO topic URL rewriting.
  * Stripped consumed `p` query parameters from rewritten clean URLs.

---

## [1.0.3] - 2026-08-16

### Fixed
* **Multi-Page Topic & Forum Pagination**:
  * Fixed inbound pagination navigation returning page 1 or 404 on multi-page forum and topic SEO URLs by resolving the `$start` offset early inside `core.common` before phpBB controller variable initialization.
  * Added bidirectional support and routing aliases for both `/page/{page}/` and `/page-{page}/` pagination permalink patterns.
  * Subscribed to `core.pagination_generate_page_link` to cleanly rewrite all template page number links into friendly SEO URLs directly in HTML output.
  * Fixed trailing slash regex duplication in `RouteCacheCompiler` that prevented matching route patterns ending with a slash.
  * Normalized relative and board-prefixed URLs in `PublicResourceUrlResolver` during pagination link resolution.

### Changed
* **Generic Documentation**:
  * Cleaned up hardcoded version numbers in `README.md` Overview and feature comparison tables.

---

## [1.0.2] - 2026-08-15

### Added
* **Multilingual Slug Options & Fallback Generator**:
  * Added transliteration and multilingual slug normalization options supporting non-Latin scripts (Persian, Arabic, Cyrillic, Greek, CJK) with deterministic fallback generation.
* **Safe Inbound Query Parameter Preservation**:
  * Added classification and passthrough for non-SEO tracking/filtering query parameters (`utm_*`, `gclid`, `fbclid`, `highlight`, `view`, `style`, `ch`).

### Fixed
* **Canonical URL Scheme & Host Determination**:
  * Improved CanonicalResolver reliability to strictly respect configured board URL settings (`server_name`, `server_port`, `script_path`, `cookie_secure`) avoiding reverse proxy port leaks.
* **Legacy 301 Redirect Loop Prevention**:
  * Ensured native phpBB URLs (`viewtopic.php`, `viewforum.php`, `memberlist.php`) redirect to canonical permalinks only when query parameters match canonical identity, preventing infinite redirect chains.

---

## [1.0.1] - 2026-08-14

### Added
* **Titles & Meta Resolution Engine**:
  * Automated generation of SEO titles and meta descriptions for Board Index, Forums, Topics, and Member Profiles with configurable patterns.
* **Dynamic XML Sitemap Generator**:
  * Sitemaps for Index, Topics, Forums, and Users with Google-compliant formatting, automatic pagination, and custom XSL stylesheets.
* **Comprehensive ACP Control Panel**:
  * Full administrative interface under the dedicated **SEO** tab with Dashboard, Permalinks, Titles & Meta, XML Sitemap, and Health Check modules.

---

## [1.0.0] - 2026-08-13

### Added
* Initial release of **phpBB SEO Framework Lite**.
* Core High-Performance Permalink & Rewrite Engine with zero runtime SQL queries on cached paths.
* Zero-Core-Modification architecture fully utilizing phpBB 3.3 extension events and pre-bootstrap rewrite proxy.
* Strict 301 canonical redirects for legacy and stale topic/forum URLs.
* Multi-webserver configuration generators for Apache (`.htaccess`), Nginx, and LiteSpeed.
