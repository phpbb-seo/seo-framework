<?php
declare(strict_types=1);

namespace phpbbseo\framework\Controller;

use phpbb\exception\http_exception;
use phpbb\template\template;
use phpbb\user;
use phpbbseo\framework\Configuration\ConfigurationProvider;
use phpbbseo\framework\Sitemap\SitemapIndexBuilder;
use phpbbseo\framework\Sitemap\SitemapRepository;
use phpbbseo\framework\Sitemap\SitemapUrlGenerator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Controller serving dynamic XML sitemaps and XSL styling via Symfony routing.
 * Streams XML safely with bounded memory usage, strict UTF-8 escaping, and template-based XSL styling.
 */
class SitemapController
{
    public function __construct(
        private readonly SitemapRepository $repository,
        private readonly SitemapUrlGenerator $urlGenerator,
        private readonly SitemapIndexBuilder $indexBuilder,
        private readonly ConfigurationProvider $configProvider,
        private readonly ?template $template = null,
        private readonly ?user $user = null
    ) {
    }

    private function isSitemapEnabled(): bool
    {
        return $this->configProvider->isEnabled()
            && $this->configProvider->get('seo_sitemap_enable', '1') === '1';
    }

    private function throwNotFound(): never
    {
        if ($this->user !== null) {
            $this->user->add_lang_ext('phpbbseo/framework', 'seo_common');
        }
        throw new http_exception(Response::HTTP_NOT_FOUND, 'SEO_SITEMAP_NOT_FOUND');
    }

    /**
     * Root Sitemap Index: /sitemap.xml
     */
    public function indexAction(): Response
    {
        if (!$this->isSitemapEnabled()) {
            $this->throwNotFound();
        }

        $sitemaps = $this->indexBuilder->buildIndex();
        $xslUrl = $this->urlGenerator->getXslUrl();

        $response = new StreamedResponse(function () use ($sitemaps, $xslUrl) {
            $fp = fopen('php://output', 'wb');
            if ($fp === false) {
                return;
            }
            fwrite($fp, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n");
            fwrite($fp, "<?xml-stylesheet type=\"text/xsl\" href=\"" . utf8_htmlspecialchars($xslUrl) . "\"?>\n");
            fwrite($fp, "<sitemapindex xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n");

            foreach ($sitemaps as $sitemap) {
                fwrite($fp, "\t<sitemap>\n");
                fwrite($fp, "\t\t<loc>" . utf8_htmlspecialchars($sitemap['loc']) . "</loc>\n");
                if (!empty($sitemap['lastmod'])) {
                    fwrite($fp, "\t\t<lastmod>" . utf8_htmlspecialchars($sitemap['lastmod']) . "</lastmod>\n");
                }
                fwrite($fp, "\t</sitemap>\n");
            }

            fwrite($fp, "</sitemapindex>\n");
            fclose($fp);
        });

        $response->headers->set('Content-Type', 'application/xml; charset=UTF-8');
        $response->headers->set('X-Robots-Tag', 'noindex, follow');

        return $response;
    }

    /**
     * Static Pages Sitemap: /sitemap-pages.xml
     */
    public function pagesAction(): Response
    {
        if (!$this->isSitemapEnabled()) {
            $this->throwNotFound();
        }

        $boardUrl = $this->urlGenerator->getBoardUrl();
        $xslUrl = $this->urlGenerator->getXslUrl();

        $response = new StreamedResponse(function () use ($boardUrl, $xslUrl) {
            $fp = fopen('php://output', 'wb');
            if ($fp === false) {
                return;
            }
            fwrite($fp, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n");
            fwrite($fp, "<?xml-stylesheet type=\"text/xsl\" href=\"" . utf8_htmlspecialchars($xslUrl) . "\"?>\n");
            fwrite($fp, "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n");
            fwrite($fp, "\t<url>\n");
            fwrite($fp, "\t\t<loc>" . utf8_htmlspecialchars($boardUrl) . "</loc>\n");
            fwrite($fp, "\t\t<changefreq>daily</changefreq>\n");
            fwrite($fp, "\t\t<priority>1.0</priority>\n");
            fwrite($fp, "\t</url>\n");
            fwrite($fp, "</urlset>\n");
            fclose($fp);
        });

        $response->headers->set('Content-Type', 'application/xml; charset=UTF-8');
        $response->headers->set('X-Robots-Tag', 'noindex, follow');

        return $response;
    }

    /**
     * Public Forums Sitemap: /sitemap-forums.xml
     */
    public function forumsAction(): Response
    {
        if (!$this->isSitemapEnabled()) {
            $this->throwNotFound();
        }

        $forums = $this->repository->getPublicForums();
        $xslUrl = $this->urlGenerator->getXslUrl();

        $response = new StreamedResponse(function () use ($forums, $xslUrl) {
            $fp = fopen('php://output', 'wb');
            if ($fp === false) {
                return;
            }
            fwrite($fp, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n");
            fwrite($fp, "<?xml-stylesheet type=\"text/xsl\" href=\"" . utf8_htmlspecialchars($xslUrl) . "\"?>\n");
            fwrite($fp, "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n");

            foreach ($forums as $forum) {
                $loc = $this->urlGenerator->generateForumUrl($forum['forum_id'], $forum['slug']);
                fwrite($fp, "\t<url>\n");
                fwrite($fp, "\t\t<loc>" . utf8_htmlspecialchars($loc) . "</loc>\n");
                if ($forum['lastmod'] > 0) {
                    fwrite($fp, "\t\t<lastmod>" . gmdate('c', $forum['lastmod']) . "</lastmod>\n");
                }
                fwrite($fp, "\t\t<changefreq>daily</changefreq>\n");
                fwrite($fp, "\t\t<priority>0.8</priority>\n");
                fwrite($fp, "\t</url>\n");
            }

            fwrite($fp, "</urlset>\n");
            fclose($fp);
        });

        $response->headers->set('Content-Type', 'application/xml; charset=UTF-8');
        $response->headers->set('X-Robots-Tag', 'noindex, follow');

        return $response;
    }

    /**
     * Chunked Topics Sitemap: /sitemap-topics-{page}.xml
     */
    public function topicsAction(int $page): Response
    {
        if (!$this->isSitemapEnabled() || $page < 1) {
            $this->throwNotFound();
        }

        $chunkSize = (int) $this->configProvider->get('seo_sitemap_urls_per_file', '50000');
        if ($chunkSize < 100) {
            $chunkSize = 50000;
        }

        $boundaries = $this->repository->getTopicBoundaries($chunkSize);
        if (!isset($boundaries[$page]) && $page > 1) {
            $this->throwNotFound();
        }

        $xslUrl = $this->urlGenerator->getXslUrl();

        $response = new StreamedResponse(function () use ($page, $chunkSize, $xslUrl) {
            $fp = fopen('php://output', 'wb');
            if ($fp === false) {
                return;
            }
            fwrite($fp, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n");
            fwrite($fp, "<?xml-stylesheet type=\"text/xsl\" href=\"" . utf8_htmlspecialchars($xslUrl) . "\"?>\n");
            fwrite($fp, "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n");

            $this->repository->streamTopics($page, $chunkSize, function (int $topicId, string $slug, int $lastmod) use ($fp) {
                $loc = $this->urlGenerator->generateTopicUrl($topicId, $slug);
                fwrite($fp, "\t<url>\n");
                fwrite($fp, "\t\t<loc>" . utf8_htmlspecialchars($loc) . "</loc>\n");
                if ($lastmod > 0) {
                    fwrite($fp, "\t\t<lastmod>" . gmdate('c', $lastmod) . "</lastmod>\n");
                }
                fwrite($fp, "\t\t<changefreq>weekly</changefreq>\n");
                fwrite($fp, "\t\t<priority>0.6</priority>\n");
                fwrite($fp, "\t</url>\n");
            });

            fwrite($fp, "</urlset>\n");
            fclose($fp);
        });

        $response->headers->set('Content-Type', 'application/xml; charset=UTF-8');
        $response->headers->set('X-Robots-Tag', 'noindex, follow');

        return $response;
    }

    /**
     * Stylesheet for XML Sitemaps rendered from Twig template: /sitemap.xsl
     */
    public function xslAction(): Response
    {
        if (!$this->isSitemapEnabled()) {
            $this->throwNotFound();
        }

        if ($this->user !== null) {
            $this->user->add_lang_ext('phpbbseo/framework', 'seo_common');
        }

        if ($this->template !== null) {
            $this->template->assign_vars([
                'U_SITEMAP_INDEX' => $this->urlGenerator->getBoardUrl() . $this->urlGenerator->getFrontPrefix() . 'sitemap.xml',
            ]);
            $this->template->set_filenames([
                'sitemap_xsl' => '@phpbbseo_framework/sitemap_xsl.xml',
            ]);
            $xsl = (string) $this->template->assign_display('sitemap_xsl', '', true);
        } else {
            $xsl = '<?xml version="1.0" encoding="UTF-8"?><xsl:stylesheet version="2.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform"></xsl:stylesheet>';
        }

        return new Response($xsl, Response::HTTP_OK, [
            'Content-Type' => 'text/xsl; charset=UTF-8',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
