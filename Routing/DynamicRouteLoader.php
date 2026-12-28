<?php
declare(strict_types=1);

namespace phpbbseo\framework\Routing;

use phpbbseo\framework\Configuration\ConfigurationProvider;
use phpbbseo\framework\Rewrite\PermalinkConfiguration;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Dynamically registers SEO permalink, previous-pattern redirect, and legacy USU
 * routes directly into phpBB's native Symfony Router (compiled via app.php).
 */
class DynamicRouteLoader extends Loader
{
	private bool $isLoaded = false;

	public function __construct(
		private readonly ConfigurationProvider $configProvider,
		private readonly PermalinkConfiguration $permalinkConfig
	) {
	}

	public function supports($resource, $type = null): bool
	{
		return $type === 'phpbbseo_framework';
	}

	public function load($resource, $type = null): RouteCollection
	{
		if ($this->isLoaded) {
			throw new \RuntimeException('Do not add the "phpbbseo_framework" route loader twice.');
		}
		$this->isLoaded = true;

		$collection = new RouteCollection();

		if (!$this->configProvider->isRewriteEnabled()) {
			return $collection;
		}

		// 1. Active permalink patterns (paginated routes registered before base routes)
		$activePatterns = [
			'forum_page' => ['pattern' => $this->permalinkConfig->getPattern('forum_page'), 'controller' => 'phpbbseo.framework.controller.forum:handle'],
			'forum'      => ['pattern' => $this->permalinkConfig->getPattern('forum'),      'controller' => 'phpbbseo.framework.controller.forum:handle'],
			'topic_page' => ['pattern' => $this->permalinkConfig->getPattern('topic_page'), 'controller' => 'phpbbseo.framework.controller.topic:handle'],
			'topic'      => ['pattern' => $this->permalinkConfig->getPattern('topic'),      'controller' => 'phpbbseo.framework.controller.topic:handle'],
			'member'     => ['pattern' => $this->permalinkConfig->getPattern('member'),     'controller' => 'phpbbseo.framework.controller.member:profile'],
			'group'      => ['pattern' => $this->permalinkConfig->getPattern('group'),      'controller' => 'phpbbseo.framework.controller.member:group'],
		];

		foreach ($activePatterns as $key => $info) {
			$pattern = $info['pattern'];
			$controller = $info['controller'];

			$this->addPatternRoute($collection, 'phpbbseo_framework_' . $key, $pattern, $controller);

			// Support both /page/{page}/ and /page-{page}/ inbound styles
			if (str_contains($pattern, 'page/{page}')) {
				$alt = str_replace('page/{page}', 'page-{page}', $pattern);
				$this->addPatternRoute($collection, 'phpbbseo_framework_' . $key . '_alt', $alt, $controller);
			} elseif (str_contains($pattern, 'page-{page}')) {
				$alt = str_replace('page-{page}', 'page/{page}', $pattern);
				$this->addPatternRoute($collection, 'phpbbseo_framework_' . $key . '_alt', $alt, $controller);
			}
		}

		// 2. Previous pattern 301 redirect routes (when administrator changed permalink structures)
		$prevMap = [
			'forum_page' => ['config' => 'seo_prev_pattern_forum_page', 'resource' => 'forum',  'is_page' => true],
			'forum'      => ['config' => 'seo_prev_pattern_forum',      'resource' => 'forum',  'is_page' => false],
			'topic_page' => ['config' => 'seo_prev_pattern_topic_page', 'resource' => 'topic',  'is_page' => true],
			'topic'      => ['config' => 'seo_prev_pattern_topic',      'resource' => 'topic',  'is_page' => false],
			'member'     => ['config' => 'seo_prev_pattern_member',     'resource' => 'member', 'is_page' => false],
			'group'      => ['config' => 'seo_prev_pattern_group',      'resource' => 'group',  'is_page' => false],
		];

		$registeredPaths = $this->collectPaths($collection);
		foreach ($prevMap as $key => $meta) {
			$prevPattern = trim((string) $this->configProvider->get($meta['config'], ''));
			if ($prevPattern === '' || !str_contains($prevPattern, '{id}')) {
				continue;
			}

			$normalized = '/' . ltrim($prevPattern, '/');
			if (isset($registeredPaths[$normalized])) {
				continue;
			}

			$defaults = [
				'_controller'   => 'phpbbseo.framework.controller.legacy:redirectPattern',
				'_seo_resource' => $meta['resource'],
			];
			$this->addPatternRoute($collection, 'phpbbseo_framework_prev_' . $key, $prevPattern, $defaults['_controller'], $defaults);
			$registeredPaths[$normalized] = true;
		}

		// 3. Legacy Ultimate SEO URLs (USU) 301 redirect routes
		if ($this->configProvider->isLegacyUsuEnabled()) {
			$this->addUsuRoutes($collection);
		}

		return $collection;
	}

	/**
	 * Registers a pattern route plus an optional trailing-slash-free alias if needed.
	 *
	 * @param array<string, mixed> $extraDefaults
	 */
	private function addPatternRoute(
		RouteCollection $collection,
		string $name,
		string $pattern,
		string $controller,
		array $extraDefaults = []
	): void {
		$path = '/' . ltrim(trim($pattern), '/');
		if ($path === '/') {
			return;
		}

		$requirements = [];
		if (str_contains($path, '{slug}')) {
			$requirements['slug'] = '[^/]+';
		}
		if (str_contains($path, '{id}')) {
			$requirements['id'] = '\d{1,10}';
		}
		if (str_contains($path, '{page}')) {
			$requirements['page'] = '\d{1,10}';
		}
		if (str_contains($path, '{start}')) {
			$requirements['start'] = '\d{1,10}';
		}

		$defaults = array_merge(['_controller' => $controller], $extraDefaults);
		$options = ['utf8' => true];

		$collection->add($name, new Route($path, $defaults, $requirements, $options, '', [], ['GET', 'HEAD', 'POST']));

		// Because phpbb\routing\router uses UrlMatcher (not RedirectableUrlMatcher),
		// register a trailing-slash-less alias when the pattern ends with '/' so /forum/slug-4 redirects cleanly to /forum/slug-4/
		if (str_ends_with($path, '/') && strlen($path) > 1) {
			$noSlashPath = rtrim($path, '/');
			$collection->add($name . '_noslash', new Route($noSlashPath, $defaults, $requirements, $options, '', [], ['GET', 'HEAD', 'POST']));
		}
	}

	/**
	 * Registers Ultimate SEO URLs (USU) legacy routes for 301 permanent redirection.
	 */
	private function addUsuRoutes(RouteCollection $collection): void
	{
		$ctrl = 'phpbbseo.framework.controller.legacy:redirectUsu';
		$opts = ['utf8' => true];

		$usuRoutes = [
			'phpbbseo_usu_topic_paged_sub' => ['/{prefix}/{slug}-t{id}-{start}.html', 'topic', ['prefix' => '.+', 'slug' => '[^/]+', 'id' => '\d{1,10}', 'start' => '\d{1,10}']],
			'phpbbseo_usu_topic_paged_sp_sub' => ['/{prefix}/{slug}-t{id}-s{start}.html', 'topic', ['prefix' => '.+', 'slug' => '[^/]+', 'id' => '\d{1,10}', 'start' => '\d{1,10}']],
			'phpbbseo_usu_topic_paged' => ['/{slug}-t{id}-{start}.html', 'topic', ['slug' => '[^/]+', 'id' => '\d{1,10}', 'start' => '\d{1,10}']],
			'phpbbseo_usu_topic_paged_sp' => ['/{slug}-t{id}-s{start}.html', 'topic', ['slug' => '[^/]+', 'id' => '\d{1,10}', 'start' => '\d{1,10}']],
			'phpbbseo_usu_topic_sub' => ['/{prefix}/{slug}-t{id}.html', 'topic', ['prefix' => '.+', 'slug' => '[^/]+', 'id' => '\d{1,10}']],
			'phpbbseo_usu_topic' => ['/{slug}-t{id}.html', 'topic', ['slug' => '[^/]+', 'id' => '\d{1,10}']],
			'phpbbseo_usu_topic_id_paged' => ['/topic{id}-{start}.html', 'topic', ['id' => '\d{1,10}', 'start' => '\d{1,10}']],
			'phpbbseo_usu_topic_id' => ['/topic{id}.html', 'topic', ['id' => '\d{1,10}']],
			'phpbbseo_usu_t_id' => ['/t{id}.html', 'topic', ['id' => '\d{1,10}']],

			'phpbbseo_usu_forum_paged_sub' => ['/{prefix}/{slug}-f{id}-{start}.html', 'forum', ['prefix' => '.+', 'slug' => '[^/]+', 'id' => '\d{1,10}', 'start' => '\d{1,10}']],
			'phpbbseo_usu_forum_paged_sp_sub' => ['/{prefix}/{slug}-f{id}-s{start}.html', 'forum', ['prefix' => '.+', 'slug' => '[^/]+', 'id' => '\d{1,10}', 'start' => '\d{1,10}']],
			'phpbbseo_usu_forum_paged' => ['/{slug}-f{id}-{start}.html', 'forum', ['slug' => '[^/]+', 'id' => '\d{1,10}', 'start' => '\d{1,10}']],
			'phpbbseo_usu_forum_paged_sp' => ['/{slug}-f{id}-s{start}.html', 'forum', ['slug' => '[^/]+', 'id' => '\d{1,10}', 'start' => '\d{1,10}']],
			'phpbbseo_usu_forum_sub' => ['/{prefix}/{slug}-f{id}.html', 'forum', ['prefix' => '.+', 'slug' => '[^/]+', 'id' => '\d{1,10}']],
			'phpbbseo_usu_forum' => ['/{slug}-f{id}.html', 'forum', ['slug' => '[^/]+', 'id' => '\d{1,10}']],
			'phpbbseo_usu_forum_id_paged' => ['/forum{id}-{start}.html', 'forum', ['id' => '\d{1,10}', 'start' => '\d{1,10}']],
			'phpbbseo_usu_forum_id' => ['/forum{id}.html', 'forum', ['id' => '\d{1,10}']],
			'phpbbseo_usu_f_id' => ['/f{id}.html', 'forum', ['id' => '\d{1,10}']],

			'phpbbseo_usu_member_u_sub' => ['/{prefix}/{slug}-u{id}.html', 'member', ['prefix' => '.+', 'slug' => '[^/]+', 'id' => '\d{1,10}']],
			'phpbbseo_usu_member_u' => ['/{slug}-u{id}.html', 'member', ['slug' => '[^/]+', 'id' => '\d{1,10}']],
			'phpbbseo_usu_member_id' => ['/member{id}.html', 'member', ['id' => '\d{1,10}']],
			'phpbbseo_usu_user_id' => ['/user{id}.html', 'member', ['id' => '\d{1,10}']],
			'phpbbseo_usu_u_id' => ['/u{id}.html', 'member', ['id' => '\d{1,10}']],

			'phpbbseo_usu_post_id' => ['/post{id}.html', 'post', ['id' => '\d{1,10}']],
			'phpbbseo_usu_p_id' => ['/p{id}.html', 'post', ['id' => '\d{1,10}']],
		];

		foreach ($usuRoutes as $name => [$path, $res, $reqs]) {
			$collection->add(
				$name,
				new Route($path, ['_controller' => $ctrl, '_seo_resource' => $res], $reqs, $opts, '', [], ['GET', 'HEAD'])
			);
		}
	}

	/**
	 * @return array<string, bool>
	 */
	private function collectPaths(RouteCollection $collection): array
	{
		$paths = [];
		foreach ($collection as $route) {
			$paths[$route->getPath()] = true;
		}
		return $paths;
	}
}
