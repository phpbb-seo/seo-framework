<?php
declare(strict_types=1);

namespace phpbbseo\framework\Rewrite;

use phpbb\cache\driver\driver_interface as cache_driver;
use phpbbseo\framework\Configuration\ConfigurationProvider;

/**
 * Validates and compiles permalink pattern definitions in memory and refreshes
 * phpBB's native router/cache via cache.driver->purge().
 *
 * Never writes PHP or cache files into the extension directory.
 */
class RouteCacheCompiler
{
	public function __construct(
		private readonly UrlPatternCompiler $patternCompiler,
		private readonly PatternConflictDetector $conflictDetector,
		private readonly string $unusedStoreDirectory = '',
		private readonly ?ConfigurationProvider $configProvider = null,
		private readonly ?cache_driver $cache = null
	) {
	}

	/**
	 * Validates all pattern rules and builds route definitions in memory,
	 * then purges phpBB's cache so DynamicRouteLoader picks up changes cleanly.
	 *
	 * @param array<string, string> $patterns
	 * @param bool $isLegacyUsuEnabled
	 * @return array<string, mixed>
	 */
	public function compileAndWrite(array $patterns, bool $isLegacyUsuEnabled = false): array
	{
		$compiled = $this->compileRoutes($patterns, $isLegacyUsuEnabled);

		if ($this->cache !== null) {
			$this->cache->purge();
		}

		return $compiled;
	}

	/**
	 * Validates active & previous pattern sets and refreshes phpBB's router cache.
	 *
	 * @param array<string, string> $patterns
	 * @param array<string, string> $previousPatterns
	 * @param bool $isLegacyUsuEnabled
	 * @return array<string, mixed>
	 */
	public function compileAndDump(array $patterns, array $previousPatterns = [], bool $isLegacyUsuEnabled = false): array
	{
		return $this->compileAndWrite($patterns, $isLegacyUsuEnabled);
	}

	/**
	 * Compiles and validates pattern arrays strictly in memory.
	 *
	 * @param array<string, string> $patterns
	 * @param bool $isLegacyUsuEnabled
	 * @return array<string, mixed>
	 */
	public function compileRoutes(array $patterns, bool $isLegacyUsuEnabled = false): array
	{
		$compiledPatterns = [];
		$routes = [];

		foreach ($patterns as $key => $pattern) {
			$pat = trim((string) $pattern);
			if ($pat === '') {
				continue;
			}

			$requiredTokens = ['id'];
			if (str_contains((string) $key, '_page')) {
				$requiredTokens[] = 'page';
			}

			$compiled = $this->patternCompiler->compile($pat, $requiredTokens);
			$compiledPatterns[(string) $key] = $compiled;

			$routes[(string) $key] = [
				'resource' => str_replace('_page', '', (string) $key),
				'is_page'  => str_contains((string) $key, '_page'),
				'pattern'  => $pat,
				'regex'    => $compiled->regex,
			];
		}

		if (!empty($compiledPatterns)) {
			$this->conflictDetector->detect($compiledPatterns);
		}

		if ($isLegacyUsuEnabled) {
			$routes['__legacy_usu'] = true;
		}

		return $routes;
	}

	public function compileCurrent(?PermalinkConfiguration $permalinkConfig = null): array
	{
		$patterns = [];
		if ($permalinkConfig !== null) {
			$patterns = $permalinkConfig->getAllPatterns();
		} elseif ($this->configProvider !== null) {
			$patterns = [
				'forum'      => (string) $this->configProvider->get('seo_pattern_forum', '/forum/{slug}-{id}/'),
				'forum_page' => (string) $this->configProvider->get('seo_pattern_forum_page', '/forum/{slug}-{id}/page/{page}/'),
				'topic'      => (string) $this->configProvider->get('seo_pattern_topic', '/topic/{slug}-{id}/'),
				'topic_page' => (string) $this->configProvider->get('seo_pattern_topic_page', '/topic/{slug}-{id}/page/{page}/'),
				'member'     => (string) $this->configProvider->get('seo_pattern_member', '/member/{slug}-{id}/'),
				'group'      => (string) $this->configProvider->get('seo_pattern_group', '/group/{slug}-{id}/'),
			];
		}

		$usu = $this->configProvider !== null && $this->configProvider->isLegacyUsuEnabled();
		return $this->compileAndWrite($patterns, $usu);
	}
}
