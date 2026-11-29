<?php
declare(strict_types=1);

namespace phpbbseo\framework\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use phpbbseo\framework\Configuration\ConfigurationProvider;
use phpbbseo\framework\Metadata\MetadataResolver;
use phpbbseo\framework\Metadata\MetadataContext;
use phpbbseo\framework\Canonical\CanonicalResolver;
use phpbbseo\framework\Context\RequestContextFactory;
use phpbb\template\template;
use phpbb\config\config;
use phpbb\request\request_interface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Event listener that intercepts phpBB page header generation and injects
 * structured, branded SEO titles, meta descriptions, and canonical links.
 */
class MetadataListener implements EventSubscriberInterface
{
    private array $entityContextData = [];

    /**
     * Pending head metadata to inject on Symfony controller responses or legacy output buffers.
     *
     * @var array{title: string, desc: ?string, canonical: ?string}|null
     */
    private ?array $pendingHeadMetadata = null;

    public function __construct(
        private readonly ConfigurationProvider $configProvider,
        private readonly MetadataResolver $resolver,
        private readonly template $template,
        private readonly config $config,
        private readonly request_interface $request,
        private readonly ?CanonicalResolver $canonicalResolver = null,
        private readonly ?RequestContextFactory $contextFactory = null
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            'core.viewtopic_modify_page_title'                  => 'onViewtopicModifyTitle',
            'core.viewforum_modify_page_title'                  => 'onViewforumModifyTitle',
            'core.memberlist_view_profile'                      => 'onMemberlistViewProfile',
            'core.memberlist_modify_view_profile_template_vars' => 'onMemberlistViewProfileVars',
            'core.page_header'                                  => 'onPageHeader',
            'core.page_header_after'                            => 'onPageHeaderAfter',
            'core.controller_helper_render_response'            => ['onControllerRenderResponse', -100],
        ];
    }

    public function onViewtopicModifyTitle(\phpbb\event\data $event): void
    {
        $topicData = $event['topic_data'] ?? [];
        if (!empty($topicData)) {
            $this->entityContextData = [
                'type'                => 'topic',
                'id'                  => (int) ($topicData['topic_id'] ?? 0),
                'topic_title'         => (string) ($topicData['topic_title'] ?? ''),
                'topic_first_post_id' => (int) ($topicData['topic_first_post_id'] ?? 0),
                'forum_name'          => (string) ($topicData['forum_name'] ?? ''),
                'forum_id'            => (int) ($topicData['forum_id'] ?? 0),
                'post_text'           => (string) ($event['post_text'] ?? ''),
                'seo_title'           => (string) ($event['seo_title'] ?? ($topicData['seo_title'] ?? '')),
                'meta_description'    => (string) ($event['meta_description'] ?? ($topicData['meta_description'] ?? '')),
            ];
        }
    }

    public function onViewforumModifyTitle(\phpbb\event\data $event): void
    {
        $forumData = $event['forum_data'] ?? [];
        if (!empty($forumData)) {
            $this->entityContextData = [
                'type'             => 'forum',
                'id'               => (int) ($forumData['forum_id'] ?? 0),
                'forum_name'       => (string) ($forumData['forum_name'] ?? ''),
                'forum_desc'       => (string) ($forumData['forum_desc'] ?? ''),
                'seo_title'        => (string) ($event['seo_title'] ?? ($forumData['seo_title'] ?? '')),
                'meta_description' => (string) ($event['meta_description'] ?? ($forumData['meta_description'] ?? '')),
            ];
        }
    }

    public function onMemberlistViewProfile(\phpbb\event\data $event): void
    {
        $userData = $event['member'] ?? $event['data'] ?? [];
        if (!empty($userData)) {
            $this->entityContextData = [
                'type'     => 'member',
                'id'       => (int) ($userData['user_id'] ?? 0),
                'username' => (string) ($userData['username'] ?? ''),
                'user_sig' => (string) ($userData['user_sig'] ?? ''),
            ];
        }
    }

    public function onMemberlistViewProfileVars(\phpbb\event\data $event): void
    {
        $userId = (int) ($event['user_id'] ?? 0);
        if ($userId > 0 && empty($this->entityContextData['username'])) {
            $this->entityContextData = [
                'type'     => 'member',
                'id'       => $userId,
                'username' => '',
                'user_sig' => '',
            ];
        }
    }

    public function onPageHeader(\phpbb\event\data $event): void
    {
        if (defined('IN_ADMIN') || defined('ADMIN_START') || str_contains($this->request->server('SCRIPT_NAME', ''), '/adm/')) {
            return;
        }

        if (!$this->configProvider->isEnabled() || $this->configProvider->get('seo_meta_enable', '1') !== '1') {
            return;
        }

        try {
            $context = $this->buildMetadataContext();
            if ($context === null) {
                return;
            }

            $result = $this->resolver->resolve($context);

            // The resolved title is decoded plain text; core and prosilver print PAGE_TITLE as-is
            $escapedTitle = utf8_htmlspecialchars($result->title);
            $event['page_title'] = $escapedTitle;

            // Assign template variables
            $this->template->assign_vars([
                'PAGE_TITLE'             => $escapedTitle,
                'S_SEO_META_DESCRIPTION' => $result->hasDescription(),
                'SEO_META_DESCRIPTION'   => utf8_htmlspecialchars($result->description),
            ]);

            // Resolve canonical URL for branding block
            $canonicalUrl = null;
            $pageData = $event['page_data'] ?? [];
            if (!empty($pageData['U_CANONICAL'])) {
                $canonicalUrl = (string) $pageData['U_CANONICAL'];
            } elseif ($this->canonicalResolver !== null && $this->contextFactory !== null && $this->configProvider->isRewriteEnabled()) {
                $reqContext = $this->contextFactory->createFromPhpbbRequest($this->request);
                $canonicalUrl = $this->canonicalResolver->resolve($reqContext);
            }

            $finalEscapedTitle = $escapedTitle;
            $finalEscapedDesc = $result->hasDescription() ? utf8_htmlspecialchars($result->description) : null;
            $finalEscapedCanonical = ($canonicalUrl !== null && $canonicalUrl !== '')
                ? utf8_htmlspecialchars(html_entity_decode($canonicalUrl, ENT_QUOTES, 'UTF-8'))
                : null;

            $this->pendingHeadMetadata = [
                'title'     => $finalEscapedTitle,
                'desc'      => $finalEscapedDesc,
                'canonical' => $finalEscapedCanonical,
            ];

            // Fallback output buffer filter for legacy non-controller pages (e.g. index.php)
            ob_start(function (string $buffer): string {
                return $this->consumePendingHeadRewrite($buffer);
            });
        } catch (\Throwable) {
            // Fail-safe: Never break page header on metadata exception
        }
    }

    public function onPageHeaderAfter(\phpbb\event\data $event): void
    {
        // Re-affirm PAGE_TITLE if assigned
    }

    /**
     * Rewrites the HTML <head> section directly on Symfony controller responses
     * (which buffer via template::assign_display() rather than echoing to ob_start).
     */
    public function onControllerRenderResponse(\phpbb\event\data $event): void
    {
        if ($this->pendingHeadMetadata === null) {
            return;
        }

        $response = $event['response'] ?? null;
        if (!$response instanceof Response) {
            return;
        }

        $content = $response->getContent();
        if (is_string($content) && $content !== '') {
            $response->setContent($this->consumePendingHeadRewrite($content));
        }
    }

    private function consumePendingHeadRewrite(string $buffer): string
    {
        if ($this->pendingHeadMetadata === null || $buffer === '' || stripos($buffer, '<title>') === false) {
            return $buffer;
        }

        $meta = $this->pendingHeadMetadata;
        $this->pendingHeadMetadata = null;

        return $this->rewriteHeadHtml($buffer, $meta['title'], $meta['desc'], $meta['canonical']);
    }

    private function rewriteHeadHtml(
        string $buffer,
        string $finalEscapedTitle,
        ?string $finalEscapedDesc,
        ?string $finalEscapedCanonical
    ): string {
        // Extract any application/ld+json script block if present (e.g. from Pro Schema)
        $jsonLdBlock = null;
        if (preg_match('#\s*(<script\s+type=["\']application/ld\+json["\']>.*?</script>)\s*#si', $buffer, $jsonMatches)) {
            $jsonLdBlock = trim($jsonMatches[1]);
            $buffer = str_replace($jsonMatches[0], "\n", $buffer);
        }

        // Extract any Social SEO tags block if present (e.g. from Pro Social)
        $socialBlock = null;
        if (preg_match('#\s*(<!-- Social SEO by phpBB SEO Pro -->.*?<!-- /Social SEO by phpBB SEO Pro -->)\s*#si', $buffer, $socialMatches)) {
            $socialBlock = trim($socialMatches[1]);
            $buffer = str_replace($socialMatches[0], "\n", $buffer);
        }

        // Strip any existing/template-rendered canonical tags to prevent duplicate <link rel="canonical"> tags
        if ($finalEscapedCanonical !== null && $finalEscapedCanonical !== '') {
            $buffer = preg_replace('#\s*<link\b(?=[^>]*\brel=["\']canonical["\'])[^>]*>\s*#si', "\n", $buffer);
        }

        // Strip any existing/template-rendered description tags to prevent duplicate <meta name="description"> tags
        if ($finalEscapedDesc !== null && $finalEscapedDesc !== '') {
            $buffer = preg_replace('#\s*<meta\b(?=[^>]*\bname=["\']description["\'])[^>]*>\s*#si', "\n", $buffer);
        }

        return (string) preg_replace_callback('#<title>(.*?)</title>#si', function ($matches) use ($finalEscapedTitle, $finalEscapedDesc, $finalEscapedCanonical, $jsonLdBlock, $socialBlock) {
            $prefix = '';
            if (preg_match('#^(\(\d+\)\s*)#u', trim($matches[1]), $pMatch)) {
                $prefix = $pMatch[1];
            }

            $lines = [];
            $lines[] = '<!-- Search Engine Optimization by phpBB SEO Framework - https://www.phpbbseo.com/ -->';
            $lines[] = '';
            $lines[] = '<title>' . $prefix . $finalEscapedTitle . '</title>';
            if ($finalEscapedDesc !== null && $finalEscapedDesc !== '') {
                $lines[] = '<meta name="description" content="' . $finalEscapedDesc . '" />';
            }
            if ($finalEscapedCanonical !== null && $finalEscapedCanonical !== '') {
                $lines[] = '<link rel="canonical" href="' . $finalEscapedCanonical . '" />';
            }
            if ($socialBlock !== null && $socialBlock !== '') {
                $lines[] = '';
                $lines[] = $socialBlock;
            }
            if ($jsonLdBlock !== null && $jsonLdBlock !== '') {
                $lines[] = '';
                $lines[] = $jsonLdBlock;
            }
            $lines[] = '';
            $lines[] = '<!-- /phpBB SEO Framework -->';

            return implode("\n", $lines);
        }, $buffer, 1);
    }

    private function buildMetadataContext(): ?MetadataContext
    {
        $boardName = (string) ($this->config['sitename'] ?? 'phpBB');
        $siteDesc  = (string) ($this->config['site_desc'] ?? '');

        $start = $this->request->variable('start', 0);
        $limit = (int) ($this->config['posts_per_page'] ?? 10);
        $pageNumber = ($start > 0 && $limit > 0) ? (int) floor($start / $limit) + 1 : 1;

        if (!empty($this->entityContextData)) {
            $type = $this->entityContextData['type'] ?? 'other';
            $id   = (int) ($this->entityContextData['id'] ?? 0);
            return new MetadataContext($type, $id, $this->entityContextData, $pageNumber, $boardName, $siteDesc);
        }

        // Check if group page (protected inside MetadataResolver via ACL/hidden-group check)
        $mode = (string) $this->request->variable('mode', '', false, request_interface::GET);
        if ($mode === 'group') {
            $groupId = (int) $this->request->variable('g', 0, false, request_interface::GET);
            if ($groupId > 0) {
                return new MetadataContext('group', $groupId, ['group_id' => $groupId], $pageNumber, $boardName, $siteDesc);
            }
        }

        // Determine if Board Index / Home
        $scriptName = basename($this->request->server('SCRIPT_NAME', ''));
        if ($scriptName === 'index.php' || $this->request->is_set('index')) {
            return new MetadataContext('home', 0, [], 1, $boardName, $siteDesc);
        }

        return null;
    }
}
