<?php
declare(strict_types=1);

namespace phpbbseo\framework\tests\Unit\SafeUninstall;

use PHPUnit\Framework\TestCase;
use phpbb\config\config;
use phpbbseo\framework\Configuration\ConfigurationProvider;
use phpbbseo\framework\Rewrite\PermalinkConfiguration;
use phpbbseo\framework\SafeUninstall\SafeUninstallManager;

class SafeUninstallManagerTest extends TestCase
{
	private string $tempDir;
	private string $htaccessPath;
	private PermalinkConfiguration $permalinkConfig;
	private config $config;

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir() . '/phpbbseo_safe_uninstall_test_' . bin2hex(random_bytes(4)) . '/';
		@mkdir($this->tempDir, 0777, true);
		$this->htaccessPath = $this->tempDir . '.htaccess';

		$this->config = new config([
			'seo_permalink_preset' => 'modern',
			'seo_enable'           => '1',
			'script_path'          => '/phpbb',
		]);
		$configProvider = new ConfigurationProvider($this->config);
		$this->permalinkConfig = new PermalinkConfiguration($configProvider);
	}

	protected function tearDown(): void
	{
		if (file_exists($this->htaccessPath)) {
			@unlink($this->htaccessPath);
		}
		@rmdir($this->tempDir);
	}

	public function testGenerateHtaccessRulesIsReadOnlyAndGeneratesFallbackRedirects(): void
	{
		file_put_contents($this->htaccessPath, "RewriteRule ^(.*)$ app.php [QSA,L]\n");
		$before = file_get_contents($this->htaccessPath);

		$manager = new SafeUninstallManager($this->tempDir, $this->permalinkConfig, $this->config);
		$rules = $manager->generateHtaccessRules();

		$this->assertStringContainsString('RewriteEngine On', $rules);
		$this->assertStringContainsString('RewriteBase /phpbb/', $rules);
		$this->assertStringContainsString('viewtopic.php?t=$1 [R=301,L,QSA]', $rules);
		$this->assertStringContainsString('viewforum.php?f=$1 [R=301,L,QSA]', $rules);
		$this->assertStringContainsString('memberlist.php?mode=viewprofile&u=$1 [R=301,L,QSA]', $rules);
		$this->assertStringContainsString('memberlist.php?mode=group&g=$1 [R=301,L,QSA]', $rules);

		// SafeUninstallManager must never mutate .htaccess on disk
		$this->assertSame($before, file_get_contents($this->htaccessPath));
	}

	public function testGenerateNginxRulesContainsAllDirectives(): void
	{
		$manager = new SafeUninstallManager($this->tempDir, $this->permalinkConfig, $this->config);
		$nginx = $manager->generateNginxRules();

		$this->assertStringContainsString('viewtopic.php?t=$1 permanent;', $nginx);
		$this->assertStringContainsString('viewforum.php?f=$1 permanent;', $nginx);
		$this->assertStringContainsString('memberlist.php?mode=viewprofile&u=$1 permanent;', $nginx);
		$this->assertStringContainsString('memberlist.php?mode=group&g=$1 permanent;', $nginx);
	}

	public function testAnalyzeReportsReadOnlyStateWithoutPrepareOrRestore(): void
	{
		file_put_contents($this->htaccessPath, "RewriteRule ^(.*)$ app.php [QSA,L]\n");
		$manager = new SafeUninstallManager($this->tempDir, $this->permalinkConfig, $this->config);

		$analysis = $manager->analyze();

		$this->assertSame('modern', $analysis['active_preset']);
		$this->assertTrue($analysis['is_reversible']);
		$this->assertSame(4, $analysis['reversible_count']);
		$this->assertSame(4, $analysis['total_families']);
		$this->assertTrue($analysis['htaccess_exists']);
		$this->assertFalse($analysis['htaccess_writable']);
		$this->assertFalse($analysis['is_prepared']);
		$this->assertTrue($analysis['is_active']);
		$this->assertTrue($manager->isRewriteActiveInBoard());
	}
}
