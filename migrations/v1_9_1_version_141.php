<?php
declare(strict_types=1);

namespace phpbbseo\framework\migrations;

/**
 * Updates stored phpBB SEO Framework version to 1.4.1.
 */
class v1_9_1_version_141 extends \phpbb\db\migration\migration
{
	public static function depends_on(): array
	{
		return ['\phpbbseo\framework\migrations\v1_9_0_cdb_compliance_config'];
	}

	public function update_data(): array
	{
		return [
			['config.update', ['phpbbseo_framework_version', '1.4.1']],
		];
	}
}
