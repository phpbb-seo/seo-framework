<?php
declare(strict_types=1);

namespace phpbbseo\framework\tests\Unit\Compliance;

use PHPUnit\Framework\TestCase;
use phpbb\auth\auth;
use phpbb\cache\service as cache_service;
use phpbb\config\config;
use phpbb\content_visibility;
use phpbb\db\driver\driver_interface;
use phpbb\request\request_interface;
use phpbb\template\template;
use phpbb\user;
use phpbbseo\framework\Canonical\CanonicalResolver;
use phpbbseo\framework\Configuration\ConfigurationProvider;
use phpbbseo\framework\Context\EntitySeoContext;
use phpbbseo\framework\Context\RequestContext;
use phpbbseo\framework\Controller\SitemapController;
use phpbbseo\framework\EventListener\MetadataListener;
use phpbbseo\framework\Metadata\MetadataPatternRenderer;
use phpbbseo\framework\Metadata\MetadataResolver;
use phpbbseo\framework\Metadata\PlainTextNormalizer;
use phpbbseo\framework\Rewrite\InboundRouteResolver;
use phpbbseo\framework\Rewrite\PermalinkConfiguration;
use phpbbseo\framework\Rewrite\PermalinkRewriteProfile;
use phpbbseo\framework\Rewrite\PublicResourceUrlResolver;
use phpbbseo\framework\Rewrite\ResourceDetector;
use phpbbseo\framework\Rewrite\SlugRepository;
use phpbbseo\framework\Rewrite\UrlPatternCompiler;
use phpbbseo\framework\Routing\DynamicRouteLoader;
use phpbbseo\framework\Sitemap\SitemapIndexBuilder;
use phpbbseo\framework\Sitemap\SitemapRepository;
use phpbbseo\framework\Sitemap\SitemapUrlGenerator;
use phpbbseo\framework\Url\DefaultSlugGenerator;
use phpbbseo\framework\Url\PaginationResolver;

class CdbFixesVerificationTest extends TestCase
{
	public function testDynamicRouteLoaderRegistersActivePreviousAndUsuRoutes(): void
	{
		$cfg = new config([
			'phpbbseo_framework_enable'   => '1',
			'seo_rewrite_enabled'         => '1',
			'seo_permalink_preset'        => 'modern',
			'phpbbseo_legacy_usu_enabled' => '1',
			'seo_prev_pattern_topic'      => '/old-topic/{slug}-{id}/',
		]);
		$provider = new ConfigurationProvider($cfg);
		$permConfig = new PermalinkConfiguration($provider);
		$loader = new DynamicRouteLoader($provider, $permConfig);

		$this->assertTrue($loader->supports('.', 'phpbbseo_framework'));
		$collection = $loader->load('.', 'phpbbseo_framework');

		$this->assertNotNull($collection->get('phpbbseo_framework_topic'));
		$this->assertNotNull($collection->get('phpbbseo_framework_topic_page'));
		$this->assertNotNull($collection->get('phpbbseo_framework_topic_page_alt'));
		$this->assertNotNull($collection->get('phpbbseo_framework_prev_topic'));
		$this->assertNotNull($collection->get('phpbbseo_usu_topic'));
	}

	public function testSlugRepositoryUsesDeletePlusInsertAndStripsFourByteUtf8(): void
	{
		$queries = [];
		$db = $this->createMock(driver_interface::class);
		$db->method('sql_build_array')->willReturnCallback(static fn ($mode, $data) => json_encode($data));
		$db->method('sql_query')->willReturnCallback(static function ($sql) use (&$queries) {
			$queries[] = $sql;
			return true;
		});

		$repo = new SlugRepository($db, new DefaultSlugGenerator(), 'phpbb_');
		$repo->saveSlug('topic', 42, "Test \u{20BB7} Kanji", 123456);

		$this->assertGreaterThanOrEqual(2, count($queries));
		$this->assertStringStartsWith('DELETE FROM phpbb_seo_slugs', $queries[0]);
		$this->assertStringStartsWith('INSERT INTO phpbb_seo_slugs', $queries[1]);
		$this->assertStringNotContainsString('REPLACE INTO', implode("\n", $queries));
		$this->assertStringNotContainsString("\u{20BB7}", $queries[1]);
		$this->assertStringContainsString('"slug":"test-kanji"', $queries[1]);
	}

	public function testSlugRepositoryEnforcesAclVisibilityAndGuestProfileDeny(): void
	{
		$db = $this->createMock(driver_interface::class);
		$db->method('sql_in_set')->willReturnCallback(static fn ($col, $vals) => $col . ' IN (' . implode(',', array_map('intval', $vals)) . ')');
		$db->method('sql_escape')->willReturnCallback(static fn ($v) => addslashes((string) $v));
		$db->method('sql_query')->willReturnCallback(static function ($sql) {
			if (str_contains($sql, TOPICS_TABLE)) {
				return new \ArrayIterator([
					// Topic 10: staff forum 5 (no f_read)
					['topic_id' => 10, 'forum_id' => 5, 'topic_visibility' => 1, 'topic_poster' => 2, 'topic_type' => 0, 'forum_password' => ''],
					// Topic 11: unapproved in forum 2
					['topic_id' => 11, 'forum_id' => 2, 'topic_visibility' => 0, 'topic_poster' => 2, 'topic_type' => 0, 'forum_password' => ''],
					// Topic 12: readable approved topic in forum 2
					['topic_id' => 12, 'forum_id' => 2, 'topic_visibility' => 1, 'topic_poster' => 2, 'topic_type' => 0, 'forum_password' => ''],
				]);
			}
			if (str_contains($sql, 'phpbb_seo_slugs')) {
				return new \ArrayIterator([
					['resource_id' => 12, 'slug' => 'public-topic'],
				]);
			}
			return new \ArrayIterator([]);
		});
		$db->method('sql_fetchrow')->willReturnCallback(static function ($res) {
			if ($res instanceof \ArrayIterator) {
				$cur = $res->current();
				$res->next();
				return $cur ?: false;
			}
			return false;
		});

		$auth = $this->createMock(auth::class);
		$auth->method('acl_get')->willReturnCallback(static fn ($opt, $f = 0) => $opt === 'f_read' && (int) $f === 2);
		$auth->method('acl_gets')->willReturn(false); // Guest cannot u_viewprofile

		$user = $this->createMock(user::class);
		$user->data = ['user_id' => ANONYMOUS];
		$user->session_id = 'sess123';

		$repo = new SlugRepository($db, new DefaultSlugGenerator(), 'phpbb_', $auth, $user, null);

		$topicSlugs = $repo->fetchSlugsBatch('topic', [10, 11, 12]);
		$this->assertSame([12 => 'public-topic'], $topicSlugs);

		$memberSlugs = $repo->fetchSlugsBatch('member', [88]);
		$this->assertSame([], $memberSlugs);
	}

	public function testSitemapRepositoryNeverIncludesGlobalAnnouncementFromPrivateForum(): void
	{
		$capturedSql = [];
		$db = $this->createMock(driver_interface::class);
		$db->method('sql_in_set')->willReturnCallback(static fn ($col, $vals) => $col . ' IN (' . implode(',', array_map('intval', $vals)) . ')');
		$db->method('sql_query')->willReturnCallback(static function ($sql) use (&$capturedSql) {
			$capturedSql[] = $sql;
			return new \ArrayIterator([['forum_id' => 2, 'total_topics' => 5]]);
		});
		$db->method('sql_fetchrow')->willReturnCallback(static function ($res) {
			$cur = $res->current();
			$res->next();
			return $cur ?: false;
		});
		$db->method('sql_fetchfield')->willReturn(5);

		$auth = $this->createMock(auth::class);
		$auth->method('obtain_user_data')->willReturn(['user_id' => 1]);
		$auth->method('acl_getf')->willReturn([2 => ['f_read' => true]]);

		$cache = $this->createMock(cache_service::class);

		$repo = new SitemapRepository($db, $auth, $cache, 'phpbb_');
		$repo->getTotalPublicTopicsCount();

		$topicsSql = implode("\n", $capturedSql);
		$this->assertStringContainsString('t.topic_type = 3 AND t.forum_id = 0', $topicsSql);
		$this->assertDoesNotMatchRegularExpression('/OR\s+t\.topic_type\s*=\s*3\s*\)/i', $topicsSql);
	}

	public function testMetadataListenerEscapesPageTitleAgainstXss(): void
	{
		$cfg = new config([
			'phpbbseo_framework_enable' => '1',
			'seo_meta_enable'           => '1',
			'seo_meta_topic_title'      => '{topic_title} - {board_name}',
			'sitename'                  => 'Board',
		]);
		$provider = new ConfigurationProvider($cfg);
		$user = $this->createMock(user::class);
		$user->lang = [];
		$resolver = new MetadataResolver($provider, new MetadataPatternRenderer(), new PlainTextNormalizer(), $user);

		$assigned = [];
		$template = $this->createMock(template::class);
		$template->method('assign_vars')->willReturnCallback(static function ($vars) use (&$assigned) {
			$assigned = array_merge($assigned, $vars);
		});

		$request = $this->createMock(request_interface::class);
		$request->method('server')->willReturn('/viewtopic.php');
		$request->method('variable')->willReturn(0);

		$listener = new MetadataListener($provider, $resolver, $template, $cfg, $request);

		$eventTopic = new \phpbb\event\data([
			'topic_data' => [
				'topic_id'    => 1,
				'topic_title' => '&amp;amp;lt;/title&amp;amp;gt;&amp;amp;lt;script&amp;amp;gt;document.documentElement.dataset.xss=1&amp;amp;lt;/script&amp;amp;gt;',
				'forum_id'    => 2,
				'forum_name'  => 'General',
			],
		]);
		$listener->onViewtopicModifyTitle($eventTopic);

		$pageEvent = new \phpbb\event\data(['page_title' => '']);
		$listener->onPageHeader($pageEvent);
		while (ob_get_level() > 1) {
			ob_end_clean();
		}

		$this->assertStringNotContainsString('<script>', (string) $pageEvent['page_title']);
		$this->assertStringNotContainsString('</title>', (string) $pageEvent['page_title']);
		$this->assertStringContainsString('&lt;script&gt;', (string) $pageEvent['page_title']);
		$this->assertSame($pageEvent['page_title'], $assigned['PAGE_TITLE']);
	}

	public function testModRewriteZeroPrefixesAppPhpOnPublicAndCanonicalUrls(): void
	{
		$cfg = new config([
			'phpbbseo_framework_enable' => '1',
			'seo_rewrite_enabled'       => '1',
			'enable_mod_rewrite'        => '0',
			'seo_permalink_preset'      => 'modern',
			'posts_per_page'            => '10',
			'topics_per_page'           => '25',
			'server_name'               => 'example.com',
			'server_protocol'           => 'http://',
			'script_path'               => '/',
		]);
		$provider = new ConfigurationProvider($cfg);
		$permConfig = new PermalinkConfiguration($provider);
		$ctx = new EntitySeoContext();
		$ctx->setTopics([5 => 'Hello World']);
		$ctx->setGroups([4 => 'Moderators']);

		$profile = new PermalinkRewriteProfile(
			$permConfig,
			new UrlPatternCompiler(),
			$ctx,
			new DefaultSlugGenerator(),
			new PaginationResolver(),
			$provider
		);
		$detector = new ResourceDetector($provider);
		$urlResolver = new PublicResourceUrlResolver($detector, $profile, $provider);
		$urlResolver->setBoardPath('/');

		$resolved = $urlResolver->resolve('viewtopic.php', ['t' => 5]);
		$this->assertSame('/app.php/topic/hello-world-5/', $resolved);

		$inbound = new InboundRouteResolver($profile);
		$canonical = new CanonicalResolver($profile, $inbound, $provider, new PaginationResolver());

		$GLOBALS['test_board_url'] = 'http://example.com';
		// /app.php/topic/wrong-5/?start=10 -> must canonicalize to /app.php/topic/hello-world-5/page/2/
		$reqCtx = new RequestContext('http', 'example.com', '/app.php/topic/wrong-5/', 'start=10', 'index', null, null);
		$this->assertSame('http://example.com/app.php/topic/hello-world-5/page/2/', $canonical->resolve($reqCtx));

		// /app.php/group/wrong-4/?start=25 -> must preserve start=25
		$grpCtx = new RequestContext('http', 'example.com', '/app.php/group/wrong-4/', 'start=25', 'index', null, null);
		$this->assertSame('http://example.com/app.php/group/moderators-4/?start=25', $canonical->resolve($grpCtx));
		unset($GLOBALS['test_board_url']);
	}

	public function testDisabledSitemapThrowsHttpException404(): void
	{
		$cfg = new config(['phpbbseo_framework_enable' => '1', 'seo_sitemap_enable' => '0']);
		$provider = new ConfigurationProvider($cfg);

		$controller = new SitemapController(
			$this->createMock(SitemapRepository::class),
			$this->createMock(SitemapUrlGenerator::class),
			$this->createMock(SitemapIndexBuilder::class),
			$provider
		);

		$this->expectException(\phpbb\exception\http_exception::class);
		$controller->indexAction();
	}
}
