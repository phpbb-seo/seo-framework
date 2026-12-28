<?php
declare(strict_types=1);

namespace phpbbseo\framework\Tests\Unit\Controller;

use PHPUnit\Framework\TestCase;
use phpbbseo\framework\Controller\CorePageDelegate;

class CorePageDelegateTest extends TestCase
{
	public function testStripBootstrapRemovesAppPhpDuplicates(): void
	{
		$source = <<<'PHP'
<?php
define('IN_PHPBB', true);
$phpbb_root_path = (defined('PHPBB_ROOT_PATH')) ? PHPBB_ROOT_PATH : './';
$phpEx = substr(strrchr(__FILE__, '.'), 1);
include($phpbb_root_path . 'common.' . $phpEx);
include($phpbb_root_path . 'includes/functions_display.' . $phpEx);
include($phpbb_root_path . 'includes/bbcode.' . $phpEx);

$user->session_begin();
$auth->acl($user->data);

$forum_id = $request->variable('f', 0);
PHP;

		$stripped = CorePageDelegate::stripBootstrap($source);

		$this->assertStringNotContainsString("define('IN_PHPBB', true);", $stripped);
		$this->assertStringNotContainsString("include(\$phpbb_root_path . 'common.' . \$phpEx);", $stripped);
		$this->assertStringNotContainsString('$user->session_begin();', $stripped);
		$this->assertStringNotContainsString('$auth->acl($user->data);', $stripped);
		$this->assertStringContainsString("include_once(\$phpbb_root_path . 'includes/functions_display.' . \$phpEx);", $stripped);
		$this->assertStringContainsString("include_once(\$phpbb_root_path . 'includes/bbcode.' . \$phpEx);", $stripped);
		$this->assertStringContainsString("\$forum_id = \$request->variable('f', 0);", $stripped);
	}

	public function testRejectsDisallowedScriptName(): void
	{
		$delegate = new CorePageDelegate(__DIR__ . '/', 'php');
		$this->expectException(\InvalidArgumentException::class);
		$delegate->getDelegateFilePath('config.php');
	}
}
