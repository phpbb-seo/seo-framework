<?php
declare(strict_types=1);

namespace phpbbseo\framework\Sitemap;

use phpbbseo\framework\Configuration\ConfigurationProvider;
use phpbbseo\framework\Rewrite\PermalinkRewriteProfile;
use phpbb\config\config;

/**
 * Single authoritative absolute URL generator for sitemap resources.
 * Consumes the frozen Shared Core PermalinkRewriteProfile and respects phpBB's enable_mod_rewrite.
 */
class SitemapUrlGenerator
{
    private string $boardUrl;

    public function __construct(
        private readonly PermalinkRewriteProfile $rewriteProfile,
        private readonly config $config,
        private readonly string $phpbbRootPath,
        private readonly ?ConfigurationProvider $configProvider = null,
        private readonly string $phpExt = 'php'
    ) {
        $this->boardUrl = rtrim(generate_board_url(), '/');
    }

    public function getBoardUrl(): string
    {
        return $this->boardUrl . '/';
    }

    public function getFrontPrefix(): string
    {
        $modRewrite = $this->configProvider !== null
            ? $this->configProvider->isModRewriteEnabled()
            : (!isset($this->config['enable_mod_rewrite']) || (bool) $this->config['enable_mod_rewrite']);

        return $modRewrite ? '' : 'app.' . $this->phpExt . '/';
    }

    public function generateForumUrl(int $forumId, string $slug): string
    {
        $path = $this->rewriteProfile->generateForumUrlWithSlug($forumId, $slug);
        return $this->boardUrl . '/' . $this->getFrontPrefix() . ltrim($path, '/');
    }

    public function generateTopicUrl(int $topicId, string $slug): string
    {
        $path = $this->rewriteProfile->generateTopicUrlWithSlug($topicId, $slug);
        return $this->boardUrl . '/' . $this->getFrontPrefix() . ltrim($path, '/');
    }

    public function getXslUrl(): string
    {
        return $this->boardUrl . '/' . $this->getFrontPrefix() . 'sitemap.xsl';
    }
}
