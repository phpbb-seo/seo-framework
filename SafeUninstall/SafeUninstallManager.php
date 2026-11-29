<?php
declare(strict_types=1);

namespace phpbbseo\framework\SafeUninstall;

use phpbbseo\framework\Configuration\ConfigurationProvider;
use phpbbseo\framework\Rewrite\PermalinkConfiguration;
use phpbbseo\framework\Url\SlugGeneratorInterface;
use phpbbseo\framework\Url\DefaultSlugGenerator;
use phpbb\config\config;

/**
 * Read-only Safe Uninstall analyzer & 301 fallback rule generator.
 *
 * Never modifies root .htaccess or any files on disk. Provides copy-paste
 * Apache and Nginx HTTP 301 redirect rules if an administrator ever disables
 * SEO URLs and wants historical URLs redirected back to native phpBB endpoints.
 */
class SafeUninstallManager
{
	private readonly SlugGeneratorInterface $slugGenerator;

	public function __construct(
		private readonly string $phpbbRootPath,
		private readonly PermalinkConfiguration $permalinkConfig,
		private readonly config $config,
		private readonly ?ConfigurationProvider $configProvider = null,
		?SlugGeneratorInterface $slugGenerator = null
	) {
		$this->slugGenerator = $slugGenerator ?? new DefaultSlugGenerator(null, $this->configProvider);
	}

	/**
	 * Analyzes current permalink configuration and board state (read-only).
	 *
	 * @return array<string, mixed>
	 */
	public function analyze(): array
	{
		$forumPattern = $this->permalinkConfig->getPattern('forum');
		$topicPattern = $this->permalinkConfig->getPattern('topic');
		$memberPattern = $this->permalinkConfig->getPattern('member');
		$groupPattern = $this->permalinkConfig->getPattern('group');

		$patterns = [
			'forum'  => $forumPattern,
			'topic'  => $topicPattern,
			'member' => $memberPattern,
			'group'  => $groupPattern,
		];

		$reversibleCount = 0;
		foreach ($patterns as $pat) {
			if (str_contains($pat, '{id}')) {
				$reversibleCount++;
			}
		}

		$scriptPath = trim((string) ($this->config['script_path'] ?? ''), '/');
		$boardBasePath = $scriptPath === '' ? '/' : '/' . $scriptPath . '/';

		$htaccessPath = rtrim($this->phpbbRootPath, '/\\') . DIRECTORY_SEPARATOR . '.htaccess';
		$htaccessExists = is_file($htaccessPath);

		$isEnabled = ((string) ($this->config['seo_enable'] ?? '0') === '1');

		return [
			'active_preset'     => (string) ($this->config['seo_permalink_preset'] ?? 'modern'),
			'is_reversible'     => ($reversibleCount === count($patterns)),
			'reversible_count'  => $reversibleCount,
			'total_families'    => count($patterns),
			'board_base_path'   => $boardBasePath,
			'htaccess_exists'   => $htaccessExists,
			'htaccess_writable' => false,
			'is_prepared'       => false,
			'is_active'         => $isEnabled,
			'patterns'          => $patterns,
		];
	}

	/**
	 * Checks whether SEO routing is currently enabled in board configuration.
	 */
	public function isRewriteActiveInBoard(): bool
	{
		return ((string) ($this->config['seo_enable'] ?? '0') === '1');
	}

	/**
	 * Generates Apache 301 redirect rules for admins who disable SEO URLs.
	 */
	public function generateHtaccessRules(): string
	{
		$scriptPath = trim((string) ($this->config['script_path'] ?? ''), '/');
		$base = $scriptPath === '' ? '/' : '/' . $scriptPath . '/';

		$forumRegex = $this->patternToApacheRegex($this->permalinkConfig->getPattern('forum'));
		$topicRegex = $this->patternToApacheRegex($this->permalinkConfig->getPattern('topic'));
		$memberRegex = $this->patternToApacheRegex($this->permalinkConfig->getPattern('member'));
		$groupRegex = $this->patternToApacheRegex($this->permalinkConfig->getPattern('group'));

		$lines = [
			'# phpBB SEO Framework - Safe Uninstall 301 Redirect Rules (Apache)',
			'# Place BEFORE phpBB\'s default "RewriteRule ^(.*)$ app.php [QSA,L]" if you disable this extension.',
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteBase ' . $base,
			'',
			'RewriteRule ' . $topicRegex . ' viewtopic.php?t=$1 [R=301,L,QSA]',
			'RewriteRule ' . $forumRegex . ' viewforum.php?f=$1 [R=301,L,QSA]',
			'RewriteRule ' . $memberRegex . ' memberlist.php?mode=viewprofile&u=$1 [R=301,L,QSA]',
			'RewriteRule ' . $groupRegex . ' memberlist.php?mode=group&g=$1 [R=301,L,QSA]',
			'</IfModule>',
		];

		return implode("\n", $lines);
	}

	/**
	 * Generates Nginx 301 redirect rules for admins who disable SEO URLs.
	 */
	public function generateNginxRules(): string
	{
		$scriptPath = trim((string) ($this->config['script_path'] ?? ''), '/');
		$prefix = $scriptPath === '' ? '' : '/' . $scriptPath;

		$forumRegex = $this->patternToNginxRegex($this->permalinkConfig->getPattern('forum'));
		$topicRegex = $this->patternToNginxRegex($this->permalinkConfig->getPattern('topic'));
		$memberRegex = $this->patternToNginxRegex($this->permalinkConfig->getPattern('member'));
		$groupRegex = $this->patternToNginxRegex($this->permalinkConfig->getPattern('group'));

		$lines = [
			'# phpBB SEO Framework - Safe Uninstall 301 Redirect Rules (Nginx)',
			'# Add inside your server {} block if you disable this extension.',
			'rewrite ^' . $prefix . '/' . $topicRegex . '$ ' . $prefix . '/viewtopic.php?t=$1 permanent;',
			'rewrite ^' . $prefix . '/' . $forumRegex . '$ ' . $prefix . '/viewforum.php?f=$1 permanent;',
			'rewrite ^' . $prefix . '/' . $memberRegex . '$ ' . $prefix . '/memberlist.php?mode=viewprofile&u=$1 permanent;',
			'rewrite ^' . $prefix . '/' . $groupRegex . '$ ' . $prefix . '/memberlist.php?mode=group&g=$1 permanent;',
		];

		return implode("\n", $lines);
	}

	private function patternToApacheRegex(string $pattern): string
	{
		$clean = ltrim(trim($pattern), '/');
		$quoted = preg_quote($clean, '#');
		$quoted = str_replace('\{slug\}', '[^/]+', $quoted);
		$quoted = str_replace('\{id\}', '([0-9]+)', $quoted);
		$quoted = str_replace('\{page\}', '([0-9]+)', $quoted);
		return '^' . $quoted . '$';
	}

	private function patternToNginxRegex(string $pattern): string
	{
		$clean = ltrim(trim($pattern), '/');
		$quoted = preg_quote($clean, '#');
		$quoted = str_replace('\{slug\}', '[^/]+', $quoted);
		$quoted = str_replace('\{id\}', '([0-9]+)', $quoted);
		$quoted = str_replace('\{page\}', '([0-9]+)', $quoted);
		return $quoted;
	}
}
