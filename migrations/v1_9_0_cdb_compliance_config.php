<?php
declare(strict_types=1);

namespace phpbbseo\framework\migrations;

/**
 * Registers all runtime configuration keys formally in migrations for clean
 * Delete Data cleanup and updates stored version to 1.4.0.
 */
class v1_9_0_cdb_compliance_config extends \phpbb\db\migration\migration
{
	public static function depends_on(): array
	{
		return ['\phpbbseo\framework\migrations\v1_8_0_transliterate_slugs_config'];
	}

	public function update_data(): array
	{
		return [
			['config.add', ['phpbbseo_legacy_usu_enabled', '0']],
			['config.add', ['seo_pattern_forum_page', '/forum/{slug}-{id}/page-{page}/']],
			['config.add', ['seo_prev_pattern_forum_page', '/forum/{slug}-{id}/page-{page}/']],
			['config.add', ['seo_prev_pattern_topic_page', '/topic/{slug}-{id}/page-{page}/']],
			['config.add', ['seo_slug_rebuild_lock', '0']],
			['config.update', ['phpbbseo_safe_uninstall_prepared', '0']],
			['config.update', ['phpbbseo_framework_enable', '1']],
			['config.update', ['seo_rewrite_enabled', '1']],
			['if', [
				isset($this->config['seo_rewrite_enable']),
				['config.remove', ['seo_rewrite_enable']],
			]],
			['config.update', ['phpbbseo_framework_version', '1.4.0']],
		];
	}
}
