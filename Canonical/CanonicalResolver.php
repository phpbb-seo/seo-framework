<?php
declare(strict_types=1);

namespace phpbbseo\framework\Canonical;

use phpbbseo\framework\Configuration\ConfigurationProvider;
use phpbbseo\framework\Context\RequestContext;
use phpbbseo\framework\Rewrite\InboundRouteResolver;
use phpbbseo\framework\Rewrite\PermalinkRewriteProfile;
use phpbbseo\framework\Url\PaginationResolver;

/**
 * Determines the single canonical URL for the current request.
 *
 * Canonical URL is built from:
 *  1. EntitySeoContext (via PermalinkRewriteProfile) for the correct current slug.
 *  2. ConfigurationProvider for trusted scheme/host.
 *
 * Does NOT read phpBB global variables directly.
 * Entity data must be populated into EntitySeoContext via SeoListener events
 * before CanonicalResolver is invoked.
 */
class CanonicalResolver
{
    public function __construct(
        private readonly PermalinkRewriteProfile $permalinkProfile,
        private readonly InboundRouteResolver $inboundResolver,
        private readonly ConfigurationProvider $configProvider,
        private readonly PaginationResolver $paginationResolver,
        private readonly string $phpExt = 'php'
    ) {}

    /**
     * Resolve canonical URL for this request.
     * Returns null if no canonical can be determined (e.g. non-SEO page).
     */
    public function resolve(RequestContext $context): ?string
    {
        $path = $context->path;

        // Try to match current path as a SEO URL
        $route = $this->inboundResolver->resolve($path);
        if ($route !== null) {
            $seoUrl = $this->generateCanonicalForRoute($route, $context);
            if ($seoUrl !== null) {
                return self::buildAbsoluteUrl($this->toRootRelative($seoUrl));
            }
        }

        // Try legacy phpBB URLs
        $script = basename($path);
        $seoUrl = $this->generateCanonicalForLegacy($script, $context);
        if ($seoUrl !== null) {
            return self::buildAbsoluteUrl($this->toRootRelative($seoUrl));
        }

        return null;
    }

    /**
     * @param \phpbbseo\framework\Rewrite\InboundRouteResult $route
     */
    private function generateCanonicalForRoute(object $route, RequestContext $context): ?string
    {
        $query = [];
        if ($context->query !== '') {
            $cleanQueryStr = $context->query;
            while (str_contains($cleanQueryStr, '&amp;')) {
                $cleanQueryStr = str_replace('&amp;', '&', $cleanQueryStr);
            }
            parse_str($cleanQueryStr, $query);
        }
        $startVal = $query['start'] ?? ($query['amp;start'] ?? null);
        $queryStart = ($startVal !== null && is_numeric($startVal)) ? max(0, (int) $startVal) : 0;

        switch ($route->resource) {
            case 'topic':
                $postsPerPage = (int) $this->configProvider->get('posts_per_page', '20');
                if ($route->page !== null && $route->page > 1) {
                    $start = $this->paginationResolver->pageToStart($route->page, $postsPerPage);
                    return $this->permalinkProfile->generateTopicPageUrl($route->id, $start, $postsPerPage);
                }
                if ($route->page === null && $queryStart > 0) {
                    return $this->permalinkProfile->generateTopicPageUrl($route->id, $queryStart, $postsPerPage);
                }
                return $this->permalinkProfile->generateTopicUrl($route->id);

            case 'forum':
                $topicsPerPage = (int) $this->configProvider->get('topics_per_page', '50');
                if ($route->page !== null && $route->page > 1) {
                    $start = $this->paginationResolver->pageToStart($route->page, $topicsPerPage);
                    return $this->permalinkProfile->generateForumPageUrl($route->id, $start, $topicsPerPage);
                }
                if ($route->page === null && $queryStart > 0) {
                    return $this->permalinkProfile->generateForumPageUrl($route->id, $queryStart, $topicsPerPage);
                }
                return $this->permalinkProfile->generateForumUrl($route->id);

            case 'member':
                return $this->permalinkProfile->generateMemberUrl($route->id);

            case 'group':
                $groupUrl = $this->permalinkProfile->generateGroupUrl($route->id);
                if ($groupUrl !== null && $queryStart > 0) {
                    $groupUrl .= (str_contains($groupUrl, '?') ? '&' : '?') . 'start=' . $queryStart;
                }
                return $groupUrl;

            case 'post':
                $pos = $this->permalinkProfile->getEntityContext()->getPostPosition($route->id);
                $topicId = $pos['topic_id'] ?? $this->permalinkProfile->getEntityContext()->getTopicIdForPost($route->id);
                if ($topicId !== null && $topicId > 0) {
                    $postsPerPage = (int) $this->configProvider->get('posts_per_page', '20');
                    $start = isset($pos['prev_posts']) ? (int) (floor($pos['prev_posts'] / $postsPerPage) * $postsPerPage) : 0;
                    $topicUrl = ($start > 0)
                        ? $this->permalinkProfile->generateTopicPageUrl($topicId, $start, $postsPerPage)
                        : $this->permalinkProfile->generateTopicUrl($topicId);
                    if ($topicUrl !== null) {
                        return $topicUrl . '#p' . $route->id;
                    }
                }
                return null;
        }

        return null;
    }

    private function generateCanonicalForLegacy(string $script, RequestContext $context): ?string
    {
        // Parse query from context (robust against single and recursive entity encoding)
        $query = [];
        if ($context->query !== '') {
            $cleanQueryStr = $context->query;
            while (str_contains($cleanQueryStr, '&amp;')) {
                $cleanQueryStr = str_replace('&amp;', '&', $cleanQueryStr);
            }
            parse_str($cleanQueryStr, $query);
        }

        switch ($script) {
            case 'viewtopic.php':
                $pVal = $query['p'] ?? ($query['amp;p'] ?? null);
                $postId = null;
                if ($pVal !== null && is_numeric($pVal) && (int) $pVal > 0) {
                    $postId = (int) $pVal;
                } elseif (!empty($GLOBALS['post_id']) && (int) $GLOBALS['post_id'] > 0) {
                    $postId = (int) $GLOBALS['post_id'];
                }

                $pos = ($postId !== null)
                    ? $this->permalinkProfile->getEntityContext()->getPostPosition($postId)
                    : null;

                $tVal = $query['t'] ?? ($query['amp;t'] ?? null);
                $topicId = null;
                if ($tVal !== null && is_numeric($tVal) && (int) $tVal > 0) {
                    $topicId = (int) $tVal;
                } elseif (!empty($GLOBALS['topic_id']) && (int) $GLOBALS['topic_id'] > 0) {
                    $topicId = (int) $GLOBALS['topic_id'];
                } elseif ($pos !== null) {
                    $topicId = $pos['topic_id'];
                } elseif ($postId !== null) {
                    $topicId = $this->permalinkProfile->getEntityContext()->getTopicIdForPost($postId);
                }

                if ($topicId === null || $topicId <= 0) {
                    return null;
                }

                $postsPerPage = (int) $this->configProvider->get('posts_per_page', '20');

                // Determine start offset with strict precedence:
                // 1. Post position offset within topic if a resolvable post ID is present
                //    (the page containing the post must be loaded so the #p{id} anchor is reachable)
                // 2. Explicit query parameter 'start' (authoritative for pure topic pagination)
                // 3. Global $start if positive
                // 4. Default to 0
                if ($pos !== null && isset($pos['prev_posts'])) {
                    $start = (int) (floor($pos['prev_posts'] / $postsPerPage) * $postsPerPage);
                } elseif (($startVal = $query['start'] ?? ($query['amp;start'] ?? null)) !== null && is_numeric($startVal)) {
                    $start = max(0, (int) $startVal);
                } elseif (!empty($GLOBALS['start']) && (int) $GLOBALS['start'] > 0) {
                    $start = (int) $GLOBALS['start'];
                } else {
                    $start = 0;
                }

                if ($start > 0) {
                    $seoUrl = $this->permalinkProfile->generateTopicPageUrl($topicId, $start, $postsPerPage);
                } else {
                    $seoUrl = $this->permalinkProfile->generateTopicUrl($topicId);
                }

                if ($seoUrl === null) {
                    return null;
                }

                if ($postId !== null) {
                    $seoUrl .= '#p' . $postId;
                }

                return $seoUrl;

            case 'viewforum.php':
                $fVal = $query['f'] ?? ($query['amp;f'] ?? null);
                $forumId = ($fVal !== null && is_numeric($fVal)) ? (int) $fVal : null;
                if ($forumId === null || $forumId <= 0) {
                    return null;
                }
                $startVal = $query['start'] ?? ($query['amp;start'] ?? null);
                $start = ($startVal !== null && is_numeric($startVal)) ? max(0, (int) $startVal) : 0;
                $topicsPerPage = (int) $this->configProvider->get('topics_per_page', '50');
                if ($start > 0) {
                    return $this->permalinkProfile->generateForumPageUrl($forumId, $start, $topicsPerPage);
                }
                return $this->permalinkProfile->generateForumUrl($forumId);

            case 'memberlist.php':
                $uVal = $query['u'] ?? ($query['amp;u'] ?? null);
                $userId = ($uVal !== null && is_numeric($uVal)) ? (int) $uVal : null;
                $mode   = $query['mode'] ?? ($query['amp;mode'] ?? '');
                if ($userId !== null && $userId > 0 && $mode === 'viewprofile') {
                    return $this->permalinkProfile->generateMemberUrl($userId);
                }

                $gVal = $query['g'] ?? ($query['amp;g'] ?? null);
                $groupId = ($gVal !== null && is_numeric($gVal)) ? (int) $gVal : null;
                if ($groupId !== null && $groupId > 0 && $mode === 'group') {
                    $groupUrl = $this->permalinkProfile->generateGroupUrl($groupId);
                    $startVal = $query['start'] ?? ($query['amp;start'] ?? null);
                    $queryStart = ($startVal !== null && is_numeric($startVal)) ? max(0, (int) $startVal) : 0;
                    if ($groupUrl !== null && $queryStart > 0) {
                        $groupUrl .= (str_contains($groupUrl, '?') ? '&' : '?') . 'start=' . $queryStart;
                    }
                    return $groupUrl;
                }
                return null;
        }

        return null;
    }

    /**
     * Converts a board-relative SEO path into a root-relative path by prefixing the board path
     * and app.php when phpBB's enable_mod_rewrite is disabled.
     */
    private function toRootRelative(string $seoPath): string
    {
        $cleanSeoPath = ltrim($seoPath, '/');
        if ($cleanSeoPath !== '' && !$this->configProvider->isModRewriteEnabled()) {
            $cleanSeoPath = 'app.' . $this->phpExt . '/' . $cleanSeoPath;
        }

        $boardUrl = function_exists('generate_board_url') ? generate_board_url() : '';
        $scriptPath = (string) parse_url($boardUrl, PHP_URL_PATH);
        $boardPath = '/' . trim($scriptPath, '/');
        if ($boardPath !== '/' && $boardPath !== '') {
            return $boardPath . '/' . $cleanSeoPath;
        }

        return '/' . $cleanSeoPath;
    }

    /**
     * Builds a single authoritative absolute URL, ensuring the board URL path prefix
     * is not duplicated even when the given SEO path already includes the board path.
     *
     * Input Contract:
     * - If $seoPath is already an absolute URL (http:// or https://), it is returned unchanged.
     * - $seoPath should be a root-relative path (starting with '/') representing the web server URI.
     *   When phpBB is installed in a subdirectory (e.g. "/phpbb/" or "/forum/"), callers must provide
     *   a consistent root-relative path containing the board prefix (e.g. "/phpbb/topic/..." or
     *   "/forum/forum/...").
     * - The de-duplication guard inspects the leading board prefix "/{boardPath}/". If present,
     *   it ensures the absolute URL prepends the origin without duplicating the subdirectory segment.
     */
    public static function buildAbsoluteUrl(string $seoPath, ?string $boardUrl = null): string
    {
        if (preg_match('#^https?://#i', $seoPath)) {
            return $seoPath;
        }

        if ($boardUrl === null || $boardUrl === '') {
            if (function_exists('generate_board_url')) {
                $boardUrl = generate_board_url();
            }
        }

        if (empty($boardUrl)) {
            $boardUrl = 'http://localhost';
        }

        $boardUrl = rtrim($boardUrl, '/');
        if (preg_match('#^https?://#i', $boardUrl, $schemeMatch)) {
            $boardUrl = $schemeMatch[0] . preg_replace('#^(?:https?://)+#i', '', $boardUrl);
        }

        $parsed = parse_url($boardUrl);
        $scheme = $parsed['scheme'] ?? 'http';
        $host = $parsed['host'] ?? 'localhost';
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';
        $origin = $scheme . '://' . $host . $port;

        $scriptPath = (string) ($parsed['path'] ?? '');
        $boardPath = '/' . trim($scriptPath, '/');
        if ($boardPath === '/') {
            $boardPath = '';
        }

        $cleanSeoPath = '/' . ltrim($seoPath, '/');
        if (str_starts_with($cleanSeoPath, '/./')) {
            $cleanSeoPath = '/' . substr($cleanSeoPath, 3);
        }

        if ($boardPath !== '') {
            $boardPrefix = $boardPath . '/';
            // De-duplication: only apply when input includes the board prefix (matching leading "/{boardPath}/" or exact "/{boardPath}")
            if (str_starts_with($cleanSeoPath, $boardPrefix) || $cleanSeoPath === $boardPath) {
                return $origin . $cleanSeoPath;
            }

            // Fallback: if input was board-relative (missing board prefix), prepend boardPath
            return $origin . $boardPath . $cleanSeoPath;
        }

        return $origin . $cleanSeoPath;
    }
}
