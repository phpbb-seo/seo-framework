# phpBB SEO Framework

Modern, enterprise-grade Search Engine Optimization infrastructure for phpBB.

[![phpBB Version](https://img.shields.io/badge/phpBB-3.3.0--3.3.20+-blue.svg)](https://www.phpbb.com/)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%20%7C%208.2%20%7C%208.3%20%7C%208.4-777bb4.svg)](https://php.net/)
[![License: GPL-2.0](https://img.shields.io/badge/License-GPL--2.0--only-green.svg)](LICENSE)
[![GitHub Release](https://img.shields.io/github/v/release/phpbb-seo/seo-framework.svg)](https://github.com/phpbb-seo/seo-framework/releases/tag/v1.4.1)

---

## Overview

**phpBB SEO Framework (Lite Edition)** is the official search engine optimization extension for phpBB 3.3.x communities. Architected for speed, clean software design, and strict phpBB CDB & Extension Pre-Validator (EPV) compliance, it delivers a zero-SQL hot-path URL rewrite engine routed natively through phpBB's Symfony front controller (`app.php`) with full core script delegation (`viewtopic`, `viewforum`, `memberlist`), automated metadata generation, keyset-streamed XML sitemaps with constant memory footprint, built-in multi-platform 301 migration, and a high-performance bulk slug backfill engine.

* **Official Website**: [https://www.phpbbseo.com/](https://www.phpbbseo.com/)
* **GitHub Repository**: [https://github.com/phpbb-seo/seo-framework](https://github.com/phpbb-seo/seo-framework)
* **Latest Release**: [v1.4.1](https://github.com/phpbb-seo/seo-framework/releases/tag/v1.4.1)

---

## Core Features (Lite Edition)

### 🔗 Zero-SQL SEO URL Engine & Native Symfony Routing
* **Native `app.php` Integration & Full Core Parity (Zero Core Modifications)**: Inbound SEO URLs for Forums, Topics, Member Profiles, Groups, and Legacy patterns are registered via Symfony `DynamicRouteLoader` and delegated directly through `CorePageDelegate` to phpBB's own core `viewforum`, `viewtopic`, and `memberlist` scripts—guaranteeing 100% parity for ACL checks, polls, signatures, quick-mod tools, read tracking, shadow topic filtering, link forums, and every core event without modifying `.htaccess` or core phpBB files.
* **Zero Database Queries on Hot Path**: Runtime outbound link rewriting through `append_sid()` operates entirely in-memory with **0 SQL queries**, backed by phpBB's native cache service.
* **Configurable Permalinks**: Flexible URL pattern templates for Forums, Topics, Member Profiles, and Usergroups (Modern, Compact, Classic, and fully customizable structures), with full support for both URL rewriting (`mod_rewrite` enabled) and fallback `app.php` mode (`enable_mod_rewrite = 0`).
* **Persistent Slug Read-Model**: Authoritative slug index ensuring stable, deterministic URL resolution without altering phpBB core database tables.
* **Strict ACL & Visibility Isolation**: Topic, forum, member, and group slugs are permission-checked (`f_read`, `m_approve`, forum passwords, `u_viewprofile`, `GROUP_HIDDEN`) before any canonical redirect or slug disclosure.
* **Automatic 301 Canonical Redirects**: Seamlessly redirects legacy native URLs (`viewtopic.php?t=123`, `viewforum.php?f=4`), altered slugs, and outdated URL structures to current canonical locations.
* **Administrative Path Isolation**: Strict isolation guards guaranteeing that URLs and requests targeting ACP (`adm/`, `IN_ADMIN`), MCP (`mcp.php`), or UCP (`ucp.php`) are never rewritten, preserving native administrative pagination and actions.
* **Query Parameter Healing**: Automatic normalization and healing of malformed query attachments (e.g. `/&view=print` or `/&bookmark=1`), ensuring seamless compatibility across phpBB templates.

### 🔄 Multi-Platform 301 Migration & Compatibility
* **Third-Party Platform Migration Redirects**: Built-in 301 redirection for communities migrating to phpBB from **XenForo**, **vBulletin**, **MyBB**, and **SMF**, featuring safe ID preservation and fail-closed route collision guards.
* **Legacy Ultimate SEO URL (USU) Support**: Full backward compatibility resolving and 301-redirecting historical `.html`, `.htm`, extensionless, underscore-based, and nested directory USU patterns.
* **Symfony Route Collision Guard**: Candidate legacy URLs are validated against phpBB's Symfony route collection to prevent shadowing core routes or third-party extensions.
* **Configurable Admin Toggles**: Independent ACP switches for each legacy platform to eliminate runtime overhead for unneeded patterns.

### 🗺️ Keyset-Streamed XML Sitemap Suite
* **Sitemaps Protocol 0.9 Compliant**: Fully compatible with Google Search Console, Bing Webmaster Tools, and Yandex.
* **Scalable Keyset Streaming**: Employs Symfony `StreamedResponse` and database cursor batching with a constant `< 2 MB` memory footprint, effortlessly handling massive forums with 100k+ topics without PHP memory exhaustion.
* **Strict Anonymous ACL Guard**: Strictly restricts sitemaps to public guest-accessible forums; private, hidden, or staff forums are never exposed.
* **Human-Readable XSL Stylesheet**: Interactive browser presentation (`/sitemap.xsl`) transforming raw XML feeds into styled dashboards.

### 📝 Dynamic Titles & Meta Engine
* **Pattern-Based Templates**: Define custom meta titles and descriptions for Home, Forum, Topic, and Profile pages.
* **Intelligent Text Normalization**: Automatically strips BBCode, smilies, nested quotes, and HTML entities to produce clean plain-text Unicode snippets.
* **Authoritative Canonical Links**: Injects `<link rel="canonical">` elements across all endpoints, eliminating duplicate content across pagination and print views.

### 🌐 Universal Multilingual & Unicode Support
* **Native UTF-8 Slugs**: Full native Unicode slug generation across Persian, Arabic, Cyrillic, Latin, Greek, Hebrew, and CJK scripts.
* **Configurable Latin Diacritics Transliteration**: Optional ACP toggle utilizing Unicode Form D decomposition to convert accented Latin characters (`é`, `ö`, `ñ`) into clean ASCII while strictly preserving non-Latin scripts.

### 🛡️ ACP Safe Uninstall Suite
* **Pre-Flight Diagnostics**: Inspects server rewrite capabilities, active slug counts, and reversibility of URL patterns before deactivation.
* **Read-Only Fallback Rules Preview**: Generates clean Apache, LiteSpeed, and Nginx HTTP 301 fallback redirect rules for manual copy without modifying `.htaccess` or core phpBB files.
* **Clean Deactivation**: Automatically unlinks temporary cache entries in phpBB's cache service upon deactivation.

---

## Lite vs Pro Edition

phpBB SEO Framework is designed with a unified, extensible architecture. The Lite Edition delivers the complete foundational SEO infrastructure, while the Pro Edition unlocks advanced search engine automation, real-time analytics, and rich data integrations.

| Feature / Capability | Lite Edition | Pro Edition |
| :--- | :---: | :---: |
| **Zero-SQL SEO URL Hot Path** | ✅ Included | ✅ Included |
| **Native Symfony `app.php` Routing (Zero `.htaccess` Edits)** | ✅ Included | ✅ Included |
| **Persistent Slug Read-Model** | ✅ Included | ✅ Included |
| **Canonical 301 Redirections** | ✅ Included | ✅ Included |
| **Configurable Permalinks (Modern, Compact, Classic, Custom)** | ✅ Included | ✅ Included |
| **Multi-Platform 301 Migration (XenForo, vB, MyBB, SMF, USU)** | ✅ Included | ✅ Included |
| **Administrative Path Isolation (ACP, MCP, UCP)** | ✅ Included | ✅ Included |
| **Keyset-Streamed XML Sitemaps (Symfony StreamedResponse)** | ✅ Included | ✅ Included |
| **Dynamic Titles & Meta Engine** | ✅ Included | ✅ Included |
| **Unicode UTF-8 & Diacritics Transliteration** | ✅ Included | ✅ Included |
| **Safe Uninstall Suite & Pre-Flight Diagnostics** | ✅ Included | ✅ Included |
| **Persistent Slug Backfill Engine (CLI & ACP)** | ✅ Included | ✅ Included |
| **AI Agent `/llms.txt` Generator & Endpoint** | ❌ | ✅ Included |
| **On-Page SEO Analyzer (Real-time scoring & audits)** | ❌ | ✅ Included |
| **Titles & Meta Pro (Advanced Rules & Per-Forum Overrides)** | ❌ | ✅ Included |
| **OpenGraph & Twitter Card Social Metadata** | ❌ | ✅ Included |
| **JSON-LD Schema & Rich Data Generator** | ❌ | ✅ Included |
| **Google Search Console (GSC) Integration** | ❌ | ✅ Included |
| **Automated 404 Error Monitor & Dead Link Tracking** | ❌ | ✅ Included |
| **Dynamic 301/302 Redirect Manager** | ❌ | ✅ Included |
| **Robots.txt & Advanced Indexing Directives** | ❌ | ✅ Included |
| **IndexNow Instant Search Engine Submission** | ❌ | ✅ Included |
| **Forum Social & OpenGraph Fallbacks** | ❌ | ✅ Included |

Learn more about the Pro Edition at [https://www.phpbbseo.com/](https://www.phpbbseo.com/).

---

## Requirements

* **phpBB**: `3.3.0` – `3.3.20+` (fully compatible across all phpBB 3.3.x releases)
* **PHP**: `8.1`, `8.2`, `8.3`, or `8.4+` (verified with Extension Pre Validator standards)
* **Web Servers**:
  * Apache 2.4+ (with `mod_rewrite` enabled)
  * LiteSpeed / OpenLiteSpeed
  * Nginx

---

## Installation & Upgrade

### Fresh Installation (3 Simple Steps)

1. Download `phpbbseo_framework_1.4.1.zip` from the [Releases](https://github.com/phpbb-seo/seo-framework/releases) page and extract it into:
   ```text
   ext/phpbbseo/framework/
   ```
2. In your **Administration Control Panel (ACP)**, go to **Customise &raquo; Manage Extensions**, find **phpBB SEO Framework**, and click **Enable**.
3. Configure URL Rewriting in **ACP &raquo; General &raquo; Server settings &raquo; Enable URL Rewriting**:

   * **`Yes` (Recommended for clean URLs)**: Removes `app.php` from all SEO URLs.
     * Forum example: `https://example.com/forum/general-discussion-2/`
     * Topic example: `https://example.com/topic/welcome-to-our-community-15/`
     * **Apache / LiteSpeed**: Works automatically out of the box using phpBB's stock `.htaccess` (no edits required).
     * **Nginx**: Ensure your `server {}` block includes phpBB's standard front-controller rule:
       ```nginx
       location / {
           try_files $uri $uri/ /app.php?$query_string;
       }
       ```
       *(For a subdirectory install such as `/forum/`, use `try_files $uri $uri/ /forum/app.php?$query_string;`.)*

   * **`No` (Zero server configuration)**: Works on any web server even without `.htaccess` or `mod_rewrite` support by routing through `app.php`:
     * Forum example: `https://example.com/app.php/forum/general-discussion-2/`
     * Topic example: `https://example.com/app.php/topic/welcome-to-our-community-15/`

4. Visit **ACP &raquo; Extensions &raquo; SEO Framework** to customize permalinks, titles & meta templates, and XML sitemaps.

### Upgrading from v1.4.0 or v1.3.x

1. In **ACP &raquo; Customise &raquo; Manage Extensions**, click **Disable** on **phpBB SEO Framework** (do *not* click *Delete data*).
2. Delete the old `ext/phpbbseo/framework/` folder (to remove obsolete `1.3.x` files such as `rewrite.php`, `Update/`, and `store/`) and upload the `1.4.1` files to `ext/phpbbseo/framework/`.
3. *(Upgrading from `1.3.x` only)* If your root `.htaccess` (or Nginx config) previously pointed to `ext/phpbbseo/framework/rewrite.php` or contained a `# BEGIN phpBB SEO Framework Lite - Safe Uninstall Fallback` block, restore phpBB's stock `RewriteRule ^(.*)$ app.php [QSA,L]` rule.
4. Click **Enable** on **phpBB SEO Framework**, then run **ACP &raquo; General &raquo; Purge the cache**.

---

## CLI Command Reference

The framework includes a powerful Symfony CLI command suite for server administrators:

```bash
# Rebuild missing topic slugs (default safe mode, processes unindexed topics)
php bin/phpbbcli.php seo:rebuild-slugs

# Rebuild all topic slugs from scratch
php bin/phpbbcli.php seo:rebuild-slugs --all

# Rebuild with a custom batch size (1 to 1000)
php bin/phpbbcli.php seo:rebuild-slugs --batch-size=500

# Using the alternative namespace alias
php bin/phpbbcli.php phpbbseo:rebuild-slugs --all
```

---

## Documentation & Community

* **Official Website & Docs**: [https://www.phpbbseo.com/](https://www.phpbbseo.com/)
* **Knowledge Base**: [https://www.phpbbseo.com/knowledge](https://www.phpbbseo.com/knowledge)
* **Community Forum**: [https://www.phpbbseo.com/forum/](https://www.phpbbseo.com/forum/)
* **GitHub Repository**: [https://github.com/phpbb-seo/seo-framework](https://github.com/phpbb-seo/seo-framework)
* **Issue Tracker**: [https://github.com/phpbb-seo/seo-framework/issues](https://github.com/phpbb-seo/seo-framework/issues)

---

## License

phpBB SEO Framework is open-source software licensed under the **GNU General Public License v2 (GPL-2.0-only)**.

---

## Credits

Developed and maintained by the **[phpBB SEO](https://www.phpbbseo.com/)** Team.  
Copyright &copy; 2026 phpBB SEO. All rights reserved.