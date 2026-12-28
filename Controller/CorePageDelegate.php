<?php
declare(strict_types=1);

namespace phpbbseo\framework\Controller;

use Symfony\Component\HttpFoundation\Response;

/**
 * Executes native phpBB core scripts (viewtopic / viewforum / memberlist) in-process
 * from Symfony controller routes so that 100% of core authorization checks,
 * polls, moderator tools, signatures, read tracking, shadow topic filtering,
 * link forums, profile/group views, and core events run unmodified.
 */
class CorePageDelegate
{
	public function __construct(
		private readonly string $rootPath,
		private readonly string $phpExt
	) {
	}

	/**
	 * @return string[]
	 */
	private function getAllowedScripts(): array
	{
		return [
			'viewtopic.' . $this->phpExt,
			'viewforum.' . $this->phpExt,
			'memberlist.' . $this->phpExt,
		];
	}

	/**
	 * Strips already-executed bootstrap lines from a core phpBB script and caches
	 * the resulting delegate inside phpBB's board cache directory (keyed by file
	 * mtime, size, and PHPBB_VERSION so core updates invalidate automatically).
	 */
	public function getDelegateFilePath(string $scriptName): string
	{
		if (!in_array($scriptName, $this->getAllowedScripts(), true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported core delegate script: %s', $scriptName));
		}

		$sourceFile = $this->rootPath . $scriptName;
		if (!is_file($sourceFile) || !is_readable($sourceFile)) {
			throw new \RuntimeException(sprintf('Core script not found or unreadable: %s', $sourceFile));
		}

		$env = defined('PHPBB_ENVIRONMENT') ? PHPBB_ENVIRONMENT : 'production';
		$cacheDir = rtrim($this->rootPath, '/\\') . '/cache/' . $env . '/phpbbseo_delegates';
		if (!is_dir($cacheDir)) {
			@mkdir($cacheDir, 0755, true);
		}

		$mtime = (int) @filemtime($sourceFile);
		$size = (int) @filesize($sourceFile);
		$version = defined('PHPBB_VERSION') ? PHPBB_VERSION : 'unknown';
		$hash = substr(hash('sha256', $version . '|' . $scriptName . '|' . $mtime . '|' . $size), 0, 16);
		$baseName = pathinfo($scriptName, PATHINFO_FILENAME);
		$targetFile = $cacheDir . '/' . $baseName . '_' . $hash . '.' . $this->phpExt;

		if (is_file($targetFile)) {
			return $targetFile;
		}

		$source = file_get_contents($sourceFile);
		if ($source === false) {
			throw new \RuntimeException(sprintf('Failed to read core script: %s', $sourceFile));
		}

		$compiled = self::stripBootstrap($source);

		$tmpFile = $cacheDir . '/.' . $baseName . '_' . $hash . '_' . uniqid('', true) . '.tmp';
		if (file_put_contents($tmpFile, $compiled, LOCK_EX) === false) {
			throw new \RuntimeException(sprintf('Failed to write delegate cache file: %s', $tmpFile));
		}
		@chmod($tmpFile, 0644);

		if (!@rename($tmpFile, $targetFile)) {
			@unlink($tmpFile);
			if (!is_file($targetFile)) {
				throw new \RuntimeException(sprintf('Failed to finalize delegate cache file: %s', $targetFile));
			}
		}

		return $targetFile;
	}

	/**
	 * Strips bootstrap statements that app.php has already executed while keeping
	 * every line of core script logic, checks, queries, and events intact.
	 */
	public static function stripBootstrap(string $source): string
	{
		$replacements = [
			'/^\s*define\s*\(\s*[\'"]IN_PHPBB[\'"]\s*,\s*true\s*\)\s*;/m' => '/* phpbbseo: IN_PHPBB already defined by app.php */',
			'/^\s*\$phpbb_root_path\s*=\s*\(\s*defined\s*\(\s*[\'"]PHPBB_ROOT_PATH[\'"]\s*\)\s*\)\s*\?\s*PHPBB_ROOT_PATH\s*:\s*[\'"]\.\/[\'"]\s*;/m' => '/* phpbbseo: $phpbb_root_path provided by app.php */',
			'/^\s*\$phpEx\s*=\s*substr\s*\(\s*strrchr\s*\(\s*__FILE__\s*,\s*[\'"]\.[\'"]\s*\)\s*,\s*1\s*\)\s*;/m' => '/* phpbbseo: $phpEx provided by app.php */',
			'/^\s*(?:include|require)(?:_once)?\s*\(\s*\$phpbb_root_path\s*\.\s*[\'"]common\.[\'"]\s*\.\s*\$phpEx\s*\)\s*;/m' => '/* phpbbseo: common.php already loaded by app.php */',
			'/^\s*\$user\s*->\s*session_begin\s*\(\s*\)\s*;/m' => '/* phpbbseo: session already started by app.php */',
			'/^\s*\$auth\s*->\s*acl\s*\(\s*\$user\s*->\s*data\s*\)\s*;/m' => '/* phpbbseo: ACL already initialized by app.php */',
		];

		$compiled = $source;
		foreach ($replacements as $pattern => $replacement) {
			$result = preg_replace($pattern, $replacement, $compiled, 1);
			if ($result !== null) {
				$compiled = $result;
			}
		}

		// Convert top-level include() of core includes/ files to include_once()
		$result = preg_replace(
			'/^\s*include\s*\(\s*(\$phpbb_root_path\s*\.\s*[\'"]includes\/[^;]+)\s*\)\s*;/m',
			'include_once($1);',
			$compiled
		);
		if ($result !== null) {
			$compiled = $result;
		}

		return $compiled;
	}

	/**
	 * Updates $user->page so session online tracking, login redirects, and canonical
	 * checks reflect the native phpBB endpoint and query string.
	 *
	 * @param \phpbb\user $user
	 * @param array<string, int|string|null> $params
	 */
	public function syncUserPage(\phpbb\user $user, string $scriptName, array $params): void
	{
		$queryParts = [];
		foreach ($params as $key => $value) {
			if ($value !== null && $value !== '' && $value !== 0) {
				$queryParts[] = $key . '=' . rawurlencode((string) $value);
			}
		}
		$queryString = implode('&', $queryParts);

		$user->page['page_name'] = $scriptName;
		$user->page['query_string'] = $queryString;
		$user->page['page'] = $scriptName . ($queryString !== '' ? '?' . $queryString : '');
	}

	/**
	 * Executes the cached core delegate in-process with all core phpBB globals bound.
	 */
	public function execute(string $scriptName): Response
	{
		$delegateFile = $this->getDelegateFilePath($scriptName);

		global $auth, $cache, $config, $db, $language, $phpbb_admin_path, $phpbb_adm_relative_path;
		global $phpbb_container, $phpbb_dispatcher, $phpbb_extension_manager, $phpbb_filesystem;
		global $phpbb_log, $phpbb_path_helper, $phpbb_root_path, $phpEx, $request, $table_prefix;
		global $template, $user, $forum_id, $topic_id, $post_id, $topic_data, $forum_data, $start, $view;

		if (empty($phpbb_root_path)) {
			$phpbb_root_path = $this->rootPath;
		}
		if (empty($phpEx)) {
			$phpEx = $this->phpExt;
		}

		require $delegateFile;

		// Core scripts call page_footer() -> exit_handler(), so this is only reached in edge cases.
		return new Response();
	}
}
