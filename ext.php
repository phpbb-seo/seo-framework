<?php
declare(strict_types=1);

namespace phpbbseo\framework;

/**
 * Extension base class for phpBB SEO Framework.
 *
 * Purges phpBB's router and cache cleanly on enable/disable/purge without
 * modifying core files (.htaccess) or writing into the extension directory.
 */
class ext extends \phpbb\extension\base
{
	/**
	 * Checks whether this extension can be enabled.
	 *
	 * @return bool|array<string>
	 */
	public function is_enableable()
	{
		return version_compare(PHP_VERSION, '8.1.0', '>=');
	}

	/**
	 * Ensures phpBB's router cache is refreshed when enabling the extension.
	 *
	 * @param mixed $old_state
	 * @return mixed
	 */
	public function enable_step($old_state)
	{
		$result = parent::enable_step($old_state);

		// Purge container/routing cache on completion so DynamicRouteLoader registers routes via app.php
		if ($result === false && $this->container->has('cache.driver')) {
			/** @var \phpbb\cache\driver\driver_interface $cache */
			$cache = $this->container->get('cache.driver');
			$cache->purge();
		}

		return $result;
	}

	/**
	 * Refreshes phpBB's router cache when disabling the extension.
	 * Core .htaccess and existing files remain untouched.
	 *
	 * @param mixed $old_state
	 * @return mixed
	 */
	public function disable_step($old_state)
	{
		$result = parent::disable_step($old_state);

		if ($result === false && $this->container->has('cache.driver')) {
			/** @var \phpbb\cache\driver\driver_interface $cache */
			$cache = $this->container->get('cache.driver');
			$cache->purge();
		}

		return $result;
	}

	/**
	 * Cleans cache when deleting extension data.
	 *
	 * @param mixed $old_state
	 * @return mixed
	 */
	public function purge_step($old_state)
	{
		$result = parent::purge_step($old_state);

		if ($result === false && $this->container->has('cache.driver')) {
			/** @var \phpbb\cache\driver\driver_interface $cache */
			$cache = $this->container->get('cache.driver');
			$cache->purge();
		}

		return $result;
	}
}
